<?php
/**
 * What a renewal would total with a new shipping cost, without creating it.
 *
 * A scratch order is built from the subscription's stored items and priced by
 * WooCommerce's own calculate_totals( true ): S Test 8 showed that call matches
 * a real cart, and "never hand-edit tax lines" (feasibility 5.3). It is never
 * saved. WooCommerce's calculate_totals() and calculate_taxes() both call
 * save(), so the scratch is a subclass whose save() writes nothing (spike S-2:
 * a plain WC_Order wrote an order on every preview; this one matched a saved
 * renewal in 7 of 7 cases with zero rows changed).
 *
 * calculate_totals() also fires woocommerce_order_before_calculate_totals and
 * woocommerce_order_after_calculate_totals. Another plugin listening there
 * would be acting on an order that does not exist, so both are silenced for
 * the duration and restored exactly (the open question S-2 left).
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Tax_Calculator {

	private const QUIET = array( 'woocommerce_order_before_calculate_totals', 'woocommerce_order_after_calculate_totals' );

	/**
	 * @param int|null $shipping_minor The new shipping cost (ex tax), or null to keep the stored one (tax-only).
	 * @return array{total:int, shipping:int, shipping_tax:int, cart_tax:int, vat_exempt:bool} Minor units.
	 */
	public static function totals( WC_Subscription $sub, ?int $shipping_minor ): array {
		$dec     = wc_get_price_decimals();
		$scratch = self::scratch_from( $sub );

		if ( null !== $shipping_minor ) {
			foreach ( $scratch->get_items( 'shipping' ) as $item ) {
				$item->set_total( Recalcproof_Money::to_decimal( $shipping_minor, $dec ) );
			}
		}

		$parked = self::silence();

		try {
			Recalcproof_Runtime::contain( static fn() => $scratch->calculate_totals( true ) );
		} finally {
			self::restore( $parked );
		}

		$minor = static fn( $v ): int => Recalcproof_Money::to_minor( (string) wc_format_decimal( (string) $v ), $dec );

		return array(
			'total'        => $minor( $scratch->get_total() ),
			'shipping'     => $minor( $scratch->get_shipping_total() ),
			'shipping_tax' => $minor( $scratch->get_shipping_tax() ),
			'cart_tax'     => $minor( $scratch->get_cart_tax() ),
			'vat_exempt'   => 'yes' === $scratch->get_meta( 'is_vat_exempt' ),
		);
	}

	/** The subscription's stored items on an order that is never written. */
	public static function scratch_from( WC_Subscription $sub ): Recalcproof_Scratch_Order {
		$o = new Recalcproof_Scratch_Order();
		$o->set_currency( $sub->get_currency() );
		$o->set_prices_include_tax( $sub->get_prices_include_tax() );
		$o->set_customer_id( $sub->get_customer_id() );
		$o->set_address( $sub->get_address( 'billing' ), 'billing' );
		$o->set_address( $sub->get_address( 'shipping' ), 'shipping' );
		// Carried, not recomputed: losing it silently adds tax (S Test 8f).
		$o->update_meta_data( 'is_vat_exempt', $sub->get_meta( 'is_vat_exempt' ) );

		// Tax lines are left out on purpose: calculate_taxes() creates them in memory.
		foreach ( $sub->get_items( array( 'line_item', 'shipping', 'fee', 'coupon' ) ) as $item ) {
			$class = get_class( $item );
			$copy  = new $class();
			wcs_copy_order_item( $item, $copy );
			$o->add_item( $copy );
		}

		return $o;
	}

	/** @return array<string,WP_Hook|null> */
	private static function silence(): array {
		global $wp_filter;
		$parked = array();

		foreach ( self::QUIET as $hook ) {
			$parked[ $hook ] = $wp_filter[ $hook ] ?? null;
			unset( $wp_filter[ $hook ] );
		}

		return $parked;
	}

	private static function restore( array $parked ): void {
		global $wp_filter;

		foreach ( $parked as $hook => $was ) {
			if ( null === $was ) {
				unset( $wp_filter[ $hook ] );
			} else {
				$wp_filter[ $hook ] = $was; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring exactly what was parked.
			}
		}
	}
}

/**
 * A WC_Order that cannot be written. calculate_totals() and calculate_taxes()
 * call save(); here that does nothing, so the order never reaches the database.
 */
final class Recalcproof_Scratch_Order extends WC_Order {

	public function save() {
		return 0;
	}
}
