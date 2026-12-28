<?php
/**
 * Signed up with free shipping, and today's free-shipping rule would not give it.
 *
 * Recalcproof never substitutes a paid method (which one, at what price, is
 * the merchant's call), so these renewals keep charging no shipping. No money
 * figure: the paid price was never chosen.
 *
 * Covers the free-to-paid direction only. A subscription on a paid method whose
 * order would qualify for free shipping today is not reported in v1.
 *
 * @see https://www.allanninal.dev/woocommerce/free-shipping-kept-after-it-no-longer-qualifies/
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Check_Free_Shipping_Flip implements Recalcproof_Check {

	public function id(): string {
		return 'free-shipping-flip';
	}

	public function title(): string {
		return 'Free shipping no longer qualifies';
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

			if ( Recalcproof_Reason::NO_MATCH !== $d->reason() || Recalcproof_Engine::RULE_FREE_NOT_MET !== ( $d->detail()['rule'] ?? '' ) ) {
				continue;
			}

			$out[] = new Recalcproof_Finding(
				check_id: $this->id(),
				severity: $this->severity(),
				summary: sprintf(
					'Signed up with free shipping, which today\'s rule would not give. The renewal on %s still ships free.',
					substr( $plan->next_payment(), 0, 10 )
				),
				subscription_id: $plan->subscription_id(),
				currency: $plan->currency(),
				evidence: array(
					'next_payment' => $plan->next_payment(),
					'method'       => $plan->method(),
					'reason'       => $d->reason(),
				)
			);
		}

		return $out;
	}
}
