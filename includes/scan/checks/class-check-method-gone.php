<?php
/**
 * The shipping method this subscription signed up with is no longer offered to
 * its address: the instance was disabled or deleted, or the address now falls
 * in another zone (S Test 7). The renewal charges the stored amount; nothing
 * is substituted.
 *
 * @see https://www.allanninal.dev/woocommerce/subscription-shipping-method-no-longer-offered/
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Check_Method_Gone implements Recalcproof_Check {

	public function id(): string {
		return 'method-gone';
	}

	public function title(): string {
		return 'Shipping method no longer offered';
	}

	public function severity(): string {
		return Recalcproof_Finding::S3;
	}

	public function applies( Recalcproof_Scan_Context $context ): bool {
		return true;
	}

	public function run( Recalcproof_Scan_Context $context ): array {
		$out = array();

		foreach ( $context->plans as $plan ) {
			$d = $plan->decision();

			if ( Recalcproof_Reason::NO_MATCH !== $d->reason() || Recalcproof_Engine::RULE_FREE_NOT_MET === ( $d->detail()['rule'] ?? '' ) ) {
				continue;
			}

			$out[] = new Recalcproof_Finding(
				check_id: $this->id(),
				severity: $this->severity(),
				summary: sprintf(
					'%1$s is no longer offered to this subscription\'s address. The renewal on %2$s charges the stored amount.',
					(string) ( $d->detail()['title'] ?? $plan->method() ),
					substr( $plan->next_payment(), 0, 10 )
				),
				subscription_id: $plan->subscription_id(),
				currency: $plan->currency(),
				evidence: array(
					'next_payment' => $plan->next_payment(),
					'method'       => (string) ( $d->detail()['method'] ?? $plan->method() ),
					'reason'       => $d->reason(),
				)
			);
		}

		return $out;
	}
}
