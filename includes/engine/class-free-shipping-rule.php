<?php
/**
 * Would core Free Shipping apply to this renewal today? ("E1" in the spike.)
 *
 * Evaluated from the renewal's stored lines, without a cart. S Test 4 ran it
 * against real checkout on 15 scenarios and it matched all 15, given two
 * rules from that run:
 *
 * - The minimum is checked against the DISPLAYED subtotal: tax included when
 *   the store displays cart prices including tax (`woocommerce_tax_display_cart`),
 *   less the discount (and its tax, when displayed inclusive) unless the method
 *   ignores discounts.
 * - A stored coupon is TRUSTED, never re-validated. A free-shipping coupon that
 *   was used up or expired after sign-up still gave this customer free
 *   shipping; re-validating it, as checkout would today, charges shipping they
 *   were promised. When the coupon row cannot be read at all, the answer is
 *   unknown, and unknown is a skip (calc.coupon_unreadable), not a guess.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Free_Shipping_Rule {

	private const REQUIRES = array( '', 'min_amount', 'coupon', 'either', 'both' );

	/**
	 * @param array{requires:string, min_amount:int, ignore_discounts:bool} $settings The free-shipping instance,
	 *        with min_amount in the snapshot's minor units.
	 * @param bool $display_incl Store displays cart prices including tax.
	 * @return bool|Recalcproof_Decision True when free shipping applies; a refusal when it cannot be known.
	 */
	public static function applies( Recalcproof_Renewal_Snapshot $snapshot, array $settings, bool $display_incl ) {
		$requires = (string) ( $settings['requires'] ?? '' );

		if ( ! in_array( $requires, self::REQUIRES, true ) ) {
			return Recalcproof_Decision::for_reason(
				Recalcproof_Reason::METHOD_UNSUPPORTED,
				array(
					'method'   => 'free_shipping',
					'requires' => $requires,
				)
			);
		}

		$has_coupon = false;

		if ( in_array( $requires, array( 'coupon', 'either', 'both' ), true ) ) {
			$unreadable = false;

			foreach ( $snapshot->coupons() as $coupon ) {
				if ( ! $coupon['readable'] ) {
					$unreadable = true;
					continue;
				}

				if ( $coupon['free_shipping'] ) {
					$has_coupon = true;
				}
			}

			// A readable free-shipping coupon settles it; an unreadable one might
			// have been the free-shipping coupon, so the answer is unknown.
			if ( $unreadable && ! $has_coupon ) {
				return Recalcproof_Decision::for_reason( Recalcproof_Reason::COUPON_UNREADABLE );
			}
		}

		$met = false;

		if ( in_array( $requires, array( 'min_amount', 'either', 'both' ), true ) ) {
			$subtotal = 0;

			foreach ( $snapshot->lines() as $line ) {
				$subtotal += $line['subtotal'] + ( $display_incl ? $line['subtotal_tax'] : 0 );
			}

			if ( empty( $settings['ignore_discounts'] ) ) {
				$subtotal -= $snapshot->total( 'discount' ) + ( $display_incl ? $snapshot->total( 'discount_tax' ) : 0 );
			}

			$met = $subtotal >= (int) ( $settings['min_amount'] ?? 0 );
		}

		switch ( $requires ) {
			case 'min_amount':
				return $met;
			case 'coupon':
				return $has_coupon;
			case 'both':
				return $met && $has_coupon;
			case 'either':
				return $met || $has_coupon;
			default:
				return true;
		}
	}
}
