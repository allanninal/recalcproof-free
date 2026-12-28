<?php
/**
 * Coverage: every renewal in the window that Recalcproof did not price, with
 * the reason.
 *
 * "Did not run" must never read as "no drift" (plan 4.7). A store with forty
 * renewals on PayPal Standard and none with drift is not a clean store; it is
 * a store Recalcproof could not look at, and this check says so, one row per
 * renewal. The no-match refusals are left to method-gone and
 * free-shipping-flip, which say more about them.
 *
 * @see https://www.allanninal.dev/woocommerce/why-renewal-recalculation-should-refuse/
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Check_Cannot_Calculate implements Recalcproof_Check {

	public function id(): string {
		return 'cannot-calculate';
	}

	public function title(): string {
		return 'Renewals Recalcproof could not price';
	}

	public function severity(): string {
		return Recalcproof_Finding::S4;
	}

	public function applies( Recalcproof_Scan_Context $context ): bool {
		return true;
	}

	public function run( Recalcproof_Scan_Context $context ): array {
		$out = array();

		foreach ( $context->plans as $plan ) {
			$d = $plan->decision();

			if ( $plan->calculated() || Recalcproof_Reason::NO_MATCH === $d->reason() ) {
				continue;
			}

			$out[] = new Recalcproof_Finding(
				check_id: $this->id(),
				severity: $this->severity(),
				summary: sprintf( 'The renewal on %1$s was not priced: %2$s.', substr( $plan->next_payment(), 0, 10 ), $d->reason() ),
				subscription_id: $plan->subscription_id(),
				currency: $plan->currency(),
				evidence: array(
					'next_payment' => $plan->next_payment(),
					'status'       => $plan->status(),
					'reason'       => $d->reason(),
				) + $d->detail()
			);
		}

		return $out;
	}
}
