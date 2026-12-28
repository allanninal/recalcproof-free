<?php
/**
 * May Recalcproof change what this subscription's gateway charges? (plan 1.2)
 *
 * Two layers. The platform's: the gateway must support
 * `subscription_amount_changes`, or the amount lives at the payment provider
 * and a changed renewal total does nothing (or puts the renewal on hold).
 * Ours: an allowlist of gateways that have actually charged a recalculated
 * renewal in a test. Only Stripe has (S Tests 1 and 10, Gate B on 9.4.1);
 * every other gateway that passes the platform gate gets Preview until its
 * own sandbox run passes, and moves to Live in a 1.x release.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Gateway_Policy {

	public const LIVE    = 'live';
	public const PREVIEW = 'preview';
	public const REFUSED = 'refused';

	/** Gateways proven to charge the changed renewal total. */
	public const LIVE_ALLOWLIST = array( 'stripe' );

	/**
	 * @return array{0:string,1:?Recalcproof_Decision} The tier, and the decision to record when it is not Live.
	 */
	public static function classify( Recalcproof_Renewal_Snapshot $snapshot ): array {
		$g = $snapshot->gateway();

		// Provider-billed first: WooPayments' bundled Stripe Billing and PayPal's
		// Subscriptions API both report no amount-change support as well, but
		// the honest sentence for them is different (a changed total puts the
		// renewal on hold), so they get their own code.
		if ( $g['provider_billed'] ) {
			return array( self::REFUSED, Recalcproof_Decision::for_reason( Recalcproof_Reason::GATEWAY_BUNDLED_BILLING, array( 'gateway' => $g['id'] ) ) );
		}

		if ( ! $g['supports_amount_changes'] ) {
			return array( self::REFUSED, Recalcproof_Decision::for_reason( Recalcproof_Reason::GATEWAY_FIXED_AMOUNT, array( 'gateway' => $g['id'] ) ) );
		}

		if ( ! in_array( $g['id'], self::LIVE_ALLOWLIST, true ) ) {
			return array( self::PREVIEW, Recalcproof_Decision::for_reason( Recalcproof_Reason::GATEWAY_UNTESTED, array( 'gateway' => $g['id'] ) ) );
		}

		return array( self::LIVE, null );
	}
}
