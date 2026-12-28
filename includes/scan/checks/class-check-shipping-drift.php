<?php
/**
 * Stored shipping against today's cost for the same method instance.
 *
 * The money is the shipping cost alone (ex tax). Tax on it, like every other
 * tax movement, is the tax-drift check's, so the two add up to the total
 * delta and never count the same cent twice.
 *
 * @see https://www.allanninal.dev/woocommerce/renewals-charge-sign-up-shipping/
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Check_Shipping_Drift implements Recalcproof_Check {

	public function id(): string {
		return 'shipping-drift';
	}

	public function title(): string {
		return 'Shipping has changed since sign-up';
	}

	public function severity(): string {
		return Recalcproof_Finding::S3;
	}

	public function applies( Recalcproof_Scan_Context $context ): bool {
		return true;
	}

	public function run( Recalcproof_Scan_Context $context ): array {
		$out = array();

		foreach ( $context->calculated() as $plan ) {
			$a     = $plan->to_array();
			$delta = $a['new_shipping'] - $a['old_shipping'];

			if ( ! in_array( Recalcproof_Drift::kind( $delta ), array( Recalcproof_Drift::UP, Recalcproof_Drift::DOWN ), true ) ) {
				continue;
			}

			$out[] = new Recalcproof_Finding(
				check_id: $this->id(),
				severity: $this->severity(),
				summary: sprintf(
					'The renewal on %1$s would charge %2$s shipping instead of %3$s (%4$s).',
					substr( $a['next_payment'], 0, 10 ),
					Recalcproof_Money::to_decimal( $a['new_shipping'], $a['decimals'] ),
					Recalcproof_Money::to_decimal( $a['old_shipping'], $a['decimals'] ),
					$a['method']
				),
				subscription_id: $a['subscription_id'],
				money_minor: $delta,
				annual_minor: Recalcproof_Drift::annualise( $delta, $a['period'], $a['interval'] ),
				currency: $a['currency'],
				evidence: array(
					'next_payment' => $a['next_payment'],
					'method'       => $a['method'],
					'old_shipping' => $a['old_shipping'],
					'new_shipping' => $a['new_shipping'],
					'status'       => $a['status'],
					'reason'       => $a['reason'],
				)
			);
		}

		return $out;
	}
}
