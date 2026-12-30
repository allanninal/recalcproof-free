<?php
/**
 * What a subscriber last paid for items and shipping, what the next renewal
 * will copy, and which state's notice rule a rise falls under.
 *
 * Reads only: nothing here writes, in either edition. The free edition uses it
 * to say that a rise is coming and by when a state expects the customer to be
 * told; the paid edition builds its baselines, notices and hold on the same
 * reading, so the two cannot disagree about what counts as a rise.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Price_Reader {

	/** The meta key the paid edition stores a subscription's baseline under. */
	public const BASELINE_META = '_recalcproof_price_baseline';

	/** What the next renewal will copy: the subscription's lines and shipping as they stand, minor units, before tax. */
	public static function now( WC_Subscription $sub ): array {
		return self::read( $sub, (string) $sub->get_shipping_total() );
	}

	/**
	 * A paid order as a baseline, or null when it has no line to compare or is a
	 * first order that did not charge the recurring price.
	 */
	public static function from_order( WC_Order $order, WC_Subscription $sub ): ?Recalcproof_Price_Baseline {
		if ( ! self::is_earlier_price( $order, $sub ) ) {
			return null;
		}

		// Shipping on a recalculated renewal is read from the subscription: that
		// rise was Recalcproof's own, and is not the merchant's price.
		$shipping = Recalcproof_Environment_Reader::is_marked( $order->get_meta( Recalcproof_Environment_Reader::APPLIED_META ) ) ? $sub->get_shipping_total() : $order->get_shipping_total();
		$paid     = $order->get_date_paid();

		return self::make(
			self::read( $order, (string) $shipping ) + array(
				'source_order' => $order->get_id(),
				'paid_at'      => $paid ? $paid->getTimestamp() : 0,
			)
		);
	}

	public static function from_subscription( WC_Subscription $sub, int $source_order ): ?Recalcproof_Price_Baseline {
		return self::make(
			self::now( $sub ) + array(
				'source_order' => $source_order,
				'paid_at'      => 0,
			)
		);
	}

	/**
	 * False for a first order that is not what renewals cost: a free trial
	 * (with or without a sign-up fee), a free first period, a sign-up only
	 * discount or coupon, or a prorated synchronised sign-up. Comparing with one
	 * would call the ordinary renewal price a rise, and hold the renewal at the
	 * smaller amount.
	 */
	public static function is_earlier_price( WC_Order $order, WC_Subscription $sub ): bool {
		if ( (int) $order->get_id() !== (int) $sub->get_parent_id() ) {
			return true;
		}

		if ( $sub->get_time( 'trial_end' ) > 0 ) {
			return false;
		}

		if ( class_exists( 'WC_Subscriptions_Synchroniser' ) && method_exists( 'WC_Subscriptions_Synchroniser', 'subscription_contains_synced_product' ) && WC_Subscriptions_Synchroniser::subscription_contains_synced_product( $sub ) ) {
			return false;
		}

		// A recurring coupon is on the subscription too, and discounts both alike.
		if ( array() !== $sub->get_items( 'coupon' ) ) {
			return true;
		}

		if ( array() !== $order->get_items( 'coupon' ) ) {
			return false;
		}

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			/** @var WC_Order_Item_Product $item */
			if ( (float) $item->get_total() < (float) $item->get_subtotal() ) {
				return false;
			}

			if ( 0.0 === (float) $item->get_total() && self::charges_for( $sub, (int) $item->get_product_id(), (int) $item->get_variation_id() ) ) {
				return false;
			}
		}

		return true;
	}

	/** The stored baseline, unless it is unreadable or was taken from such a first order (1.1.0 did). */
	public static function stored( WC_Subscription $sub ): ?Recalcproof_Price_Baseline {
		$stored = $sub->get_meta( self::BASELINE_META );

		if ( ! is_array( $stored ) ) {
			return null;
		}

		try {
			$base = Recalcproof_Price_Baseline::from_array( $stored );
		} catch ( InvalidArgumentException $e ) {
			return null;
		}

		$parent = $base->source_order() && $base->source_order() === (int) $sub->get_parent_id() ? wc_get_order( $base->source_order() ) : null;

		return $parent instanceof WC_Order && ! self::is_earlier_price( $parent, $sub ) ? null : $base;
	}

	/**
	 * What the next renewal is compared with, or null when there is nothing. It
	 * is worked out from the last paid order every time, because a stored one is
	 * only kept up to date while the paid edition runs; that is the fallback.
	 */
	public static function baseline( WC_Subscription $sub ): ?Recalcproof_Price_Baseline {
		$paid = self::last_paid( $sub );

		return ( $paid ? self::from_order( $paid, $sub ) : null ) ?? self::stored( $sub );
	}

	private static function charges_for( WC_Subscription $sub, int $product_id, int $variation_id ): bool {
		foreach ( $sub->get_items( 'line_item' ) as $item ) {
			/** @var WC_Order_Item_Product $item */
			if ( (int) $item->get_product_id() === $product_id && (int) $item->get_variation_id() === $variation_id ) {
				return (float) $item->get_total() > 0;
			}
		}

		return false;
	}

	/** The newest paid parent or renewal order. */
	public static function last_paid( WC_Subscription $sub ): ?WC_Order {
		$orders = $sub->get_related_orders( 'all', array( 'parent', 'renewal' ) );

		krsort( $orders );

		foreach ( $orders as $order ) {
			if ( $order instanceof WC_Order && $order->is_paid() ) {
				return $order;
			}
		}

		return null;
	}

	/**
	 * The state rules the customer's addresses fall under.
	 *
	 * @return list<string>
	 */
	public static function rules_for( WC_Subscription $sub ): array {
		return Recalcproof_Notice_Window::rules(
			array(
				array( (string) $sub->get_billing_country(), (string) $sub->get_billing_state() ),
				array( (string) $sub->get_shipping_country(), (string) $sub->get_shipping_state() ),
			)
		);
	}

	/** What a grandfathering choice is matched against. */
	public static function describe( WC_Subscription $sub ): array {
		$products = array();

		foreach ( $sub->get_items( 'line_item' ) as $item ) {
			/** @var WC_Order_Item_Product $item */
			$products[] = (int) $item->get_product_id();
			$products[] = (int) $item->get_variation_id();
		}

		return array(
			'id'          => $sub->get_id(),
			'product_ids' => array_values( array_filter( array_unique( $products ) ) ),
			'start'       => (int) $sub->get_time( 'start' ),
		);
	}

	/**
	 * A rise in what the renewal at $renewal will charge for items and shipping,
	 * compared with what was last paid, or null when nothing rose or there is
	 * nothing to compare with (baseline()).
	 *
	 * @return array{subscription_id:int, currency:string, was:int, now:int, renewal:int, rules:list<string>,
	 *               earliest:?int, latest:?int, switched:bool, grandfathered_until:?int}|null
	 */
	public static function rise( WC_Subscription $sub, int $renewal ): ?array {
		$paid = self::last_paid( $sub );
		$base = self::baseline( $sub );

		if ( ! $base ) {
			return null;
		}

		try {
			$change = Recalcproof_Price_Change::compare( $base, self::now( $sub ) );
		} catch ( InvalidArgumentException $e ) {
			return null;
		}

		if ( Recalcproof_Price_Change::UP !== $change['kind'] ) {
			return null;
		}

		$rules   = self::rules_for( $sub );
		$choices = get_option( 'recalcproof_grandfather', array() );
		$until   = is_array( $choices ) && $choices ? Recalcproof_Price_Gate::grandfathered_until( array_values( array_filter( $choices, 'is_array' ) ), self::describe( $sub ) ) : null;
		// A switch is the customer's own choice. It is still shown, with that
		// said, rather than hidden: the merchant may have raised the price too.
		$switched = $paid && array() !== array_filter( $sub->get_related_orders( 'all', array( 'switch' ) ), static fn( $o ) => $o instanceof WC_Order && $o->is_paid() && $o->get_id() > $paid->get_id() );

		return array(
			'subscription_id'     => $sub->get_id(),
			'currency'            => (string) $sub->get_currency(),
			'was'                 => (int) $change['was'],
			'now'                 => (int) $change['now'],
			'renewal'             => $renewal,
			'rules'               => $rules,
			'earliest'            => Recalcproof_Notice_Window::earliest( $rules, $renewal ),
			'latest'              => Recalcproof_Notice_Window::latest( $rules, $renewal ),
			'switched'            => $switched,
			'grandfathered_until' => null !== $until && $renewal < $until ? $until : null,
		);
	}

	/** @return list<array> Every rise among the renewals due in the notice horizon, soonest first. */
	public static function rises( int $now ): array {
		return self::survey( $now )['rises'];
	}

	/**
	 * The renewals due in the notice horizon: the rises, and the subscriptions
	 * where a rise cannot be seen because there is no earlier price. No shipping
	 * rate is looked up, so this is cheap enough for every visit.
	 *
	 * @return array{rises:list<array>, unknown:list<int>}
	 */
	public static function survey( int $now ): array {
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 300 );
		}

		$out     = array();
		$unknown = array();

		foreach ( Recalcproof_Scan_Runner::due( Recalcproof_Notice_Window::HORIZON_DAYS, $now ) as $id => $at ) {
			try {
				$sub  = wcs_get_subscription( (int) $id );
				$next = $sub instanceof WC_Subscription ? $sub->get_date( 'next_payment' ) : '';
				$row  = $next ? self::rise( $sub, (int) strtotime( $next . ' UTC' ) ) : null;

				if ( $next && ! $row && ! self::baseline( $sub ) ) {
					$unknown[] = (int) $id;
				}
			} catch ( Throwable $e ) {
				$unknown[] = (int) $id; // One unreadable subscription does not hide the others.
				continue;
			}

			if ( $row ) {
				$out[] = $row;
			}
		}

		return array(
			'rises'   => $out,
			'unknown' => $unknown,
		);
	}

	/** @param WC_Order $order An order or a subscription. */
	private static function read( WC_Order $order, string $shipping ): array {
		$dec   = wc_get_price_decimals();
		$minor = static fn( $v ): int => Recalcproof_Money::to_minor( (string) wc_format_decimal( (string) $v ), $dec );
		$lines = array();

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			/** @var WC_Order_Item_Product $item */
			$lines[] = array(
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'qty'          => (int) $item->get_quantity(),
				'subtotal'     => $minor( $item->get_subtotal() ),
				'total'        => $minor( $item->get_total() ),
			);
		}

		return array(
			'lines'    => $lines,
			'shipping' => $minor( $shipping ),
			'currency' => (string) $order->get_currency(),
		);
	}

	private static function make( array $a ): ?Recalcproof_Price_Baseline {
		try {
			return Recalcproof_Price_Baseline::from_array( $a );
		} catch ( InvalidArgumentException $e ) {
			return null;
		}
	}
}
