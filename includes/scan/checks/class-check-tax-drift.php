<?php
/**
 * Stored tax against today's tax at the renewal's own address: cart tax and
 * shipping tax together.
 *
 * Tax on a changed shipping cost is counted here, not in shipping-drift, so
 * the two checks add up to the total delta.
 *
 * @see https://www.allanninal.dev/woocommerce/tax-rate-change-never-reaches-renewals/
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Check_Tax_Drift implements Recalcproof_Check {

	public function id(): string {
		return 'tax-drift';
	}

	public function title(): string {
		return 'Tax has changed since sign-up';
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
			$delta = $a['new_tax'] - $a['old_tax'];

			if ( ! in_array( Recalcproof_Drift::kind( $delta ), array( Recalcproof_Drift::UP, Recalcproof_Drift::DOWN ), true ) ) {
				continue;
			}

			$out[] = new Recalcproof_Finding(
				check_id: $this->id(),
				severity: $this->severity(),
				summary: sprintf(
					'The renewal on %1$s would charge %2$s tax instead of %3$s.',
					substr( $a['next_payment'], 0, 10 ),
					Recalcproof_Money::to_decimal( $a['new_tax'], $a['decimals'] ),
					Recalcproof_Money::to_decimal( $a['old_tax'], $a['decimals'] )
				),
				subscription_id: $a['subscription_id'],
				money_minor: $delta,
				annual_minor: Recalcproof_Drift::annualise( $delta, $a['period'], $a['interval'] ),
				currency: $a['currency'],
				evidence: array(
					'next_payment' => $a['next_payment'],
					'old_tax'      => $a['old_tax'],
					'new_tax'      => $a['new_tax'],
					'status'       => $a['status'],
					'reason'       => $a['reason'],
				)
			);
		}

		return $out;
	}
}
