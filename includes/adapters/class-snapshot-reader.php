<?php
/**
 * WC_Subscription -> Recalcproof_Renewal_Snapshot, through CRUD only.
 *
 * No SQL and no post meta reads by table, so it reads the same on HPOS and on
 * posts storage. Amounts go through wc_format_decimal() and then
 * Recalcproof_Money::to_minor() as strings, never as floats.
 *
 * This is one of the two places that touch WooCommerce for a decision (the
 * other is the environment reader); everything it reads is a stored value on
 * the subscription, which is what the renewal will copy.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Snapshot_Reader {

	/**
	 * @return Recalcproof_Renewal_Snapshot|null Null when the subscription has no next payment to recalculate.
	 */
	public static function read( WC_Subscription $sub ): ?Recalcproof_Renewal_Snapshot {
		$next = $sub->get_date( 'next_payment' );

		if ( ! $next ) {
			return null;
		}

		$dec   = wc_get_price_decimals();
		$minor = static fn( $v ): int => Recalcproof_Money::to_minor( (string) wc_format_decimal( (string) $v ), $dec );

		$lines = array();
		foreach ( $sub->get_items( 'line_item' ) as $item ) {
			/** @var WC_Order_Item_Product $item */
			$product = $item->get_product();
			$lines[] = array(
				'id'             => (int) $item->get_id(),
				'product_id'     => (int) ( $item->get_variation_id() ?: $item->get_product_id() ),
				'quantity'       => max( 0, (int) $item->get_quantity() ),
				'subtotal'       => $minor( $item->get_subtotal() ),
				'subtotal_tax'   => $minor( $item->get_subtotal_tax() ),
				'total'          => $minor( $item->get_total() ),
				'tax_class'      => (string) $item->get_tax_class(),
				'shipping_class' => $product ? (string) $product->get_shipping_class() : '',
				'needs_shipping' => $product ? (bool) $product->needs_shipping() : false,
				'product_exists' => (bool) $product,
			);
		}

		$shipping = array();
		foreach ( $sub->get_items( 'shipping' ) as $item ) {
			/** @var WC_Order_Item_Shipping $item */
			$shipping[] = array(
				'id'          => (int) $item->get_id(),
				'method_id'   => (string) $item->get_method_id(),
				'instance_id' => (int) $item->get_instance_id(),
				'title'       => (string) $item->get_method_title(),
				'total'       => $minor( $item->get_total() ),
				'taxes'       => $minor( $item->get_total_tax() ),
			);
		}

		$coupons = array();
		foreach ( $sub->get_items( 'coupon' ) as $item ) {
			/** @var WC_Order_Item_Coupon $item */
			[ $readable, $free ] = self::coupon_free_shipping( $item );
			$coupons[]           = array(
				'code'          => (string) $item->get_code(),
				'discount'      => $minor( $item->get_discount() ),
				'free_shipping' => $free,
				'readable'      => $readable,
			);
		}

		$use_ship = '' !== (string) $sub->get_shipping_country();
		$addr     = static function ( string $field ) use ( $sub, $use_ship ): string {
			$m = 'get_' . ( $use_ship ? 'shipping_' : 'billing_' ) . $field;
			return (string) $sub->$m();
		};

		return Recalcproof_Renewal_Snapshot::from_array(
			array(
				'subscription_id'  => (int) $sub->get_id(),
				'currency'         => (string) $sub->get_currency(),
				'decimals'         => $dec,
				'next_payment'     => (string) $next,
				'billing_period'   => (string) $sub->get_billing_period(),
				'billing_interval' => max( 1, (int) $sub->get_billing_interval() ),
				'lines'            => $lines,
				'shipping'         => $shipping,
				'coupons'          => $coupons,
				'destination'      => array(
					'country'  => $addr( 'country' ),
					'state'    => $addr( 'state' ),
					'postcode' => $addr( 'postcode' ),
					'city'     => $addr( 'city' ),
				),
				'flags'            => array(
					'vat_exempt'         => 'yes' === $sub->get_meta( 'is_vat_exempt' ),
					'prices_include_tax' => (bool) $sub->get_prices_include_tax(),
					'manual'             => (bool) $sub->is_manual(),
					'switched'           => self::has_switch_history( $sub ),
					/**
					 * Filter whether this subscription uses a payment schedule Recalcproof does not
					 * understand (prepaid, pay-annual-ship-monthly). Those add-ons are recognised here as
					 * they are found; true refuses with gate.prepaid_schedule.
					 *
					 * @param bool            $unknown
					 * @param WC_Subscription $sub
					 */
					'unknown_schedule'   => (bool) apply_filters( 'recalcproof_unknown_schedule', false, $sub ),
				),
				'gateway'          => array(
					'id'                      => (string) $sub->get_payment_method(),
					'supports_amount_changes' => (bool) $sub->payment_method_supports( 'subscription_amount_changes' ),
					// The amount lives at the provider: WooPayments' bundled Stripe Billing, PayPal's Subscriptions API (plan 1.2).
					'provider_billed'         => '' !== (string) $sub->get_meta( '_wcpay_subscription_id' ) || '' !== (string) $sub->get_meta( 'ppcp_subscription' ),
				),
				'totals'           => array(
					'total'        => $minor( $sub->get_total() ),
					'shipping'     => $minor( $sub->get_shipping_total() ),
					'shipping_tax' => $minor( $sub->get_shipping_tax() ),
					'cart_tax'     => $minor( $sub->get_cart_tax() ),
					'discount'     => $minor( $sub->get_discount_total() ),
					'discount_tax' => $minor( $sub->get_discount_tax() ),
				),
			)
		);
	}

	/**
	 * Did the coupon give free shipping when it was applied? Read from the
	 * coupon line's own stored copy, never from the live coupon (S Test 4: a
	 * used-up or expired free-shipping coupon still gave this customer free
	 * shipping). WooCommerce 8.7+ stores a compact `coupon_info` JSON
	 * [id, code, type, amount, free_shipping]; older lines keep the full
	 * `coupon_data` array.
	 *
	 * @return array{0:bool,1:bool} [readable, free_shipping]
	 */
	public static function coupon_free_shipping( WC_Order_Item_Coupon $item ): array {
		$info = $item->get_meta( 'coupon_info' );

		if ( is_string( $info ) && '' !== $info ) {
			$decoded = json_decode( $info, true );

			if ( is_array( $decoded ) ) {
				return array( true, ! empty( $decoded[4] ) );
			}
		}

		$data = $item->get_meta( 'coupon_data' );

		if ( is_array( $data ) && array_key_exists( 'free_shipping', $data ) ) {
			return array( true, (bool) $data['free_shipping'] );
		}

		return array( false, false );
	}

	private static function has_switch_history( WC_Subscription $sub ): bool {
		if ( function_exists( 'wcs_get_switch_orders_for_subscription' ) ) {
			return array() !== wcs_get_switch_orders_for_subscription( $sub->get_id() );
		}

		return array() !== $sub->get_related_orders( 'ids', 'switch' );
	}
}
