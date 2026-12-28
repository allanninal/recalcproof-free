<?php
/**
 * Runs every applicable check over one scan context.
 *
 * Thin on purpose: the judgement is in the checks and the engine. It catches a
 * Throwable per check, so one broken check leaves the other four standing and
 * is named, and it records which checks did not run.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Scanner {

	public function __construct(
		private Recalcproof_Check_Registry $registry
	) {}

	/**
	 * @return array{
	 *   window_days:int, checked_at:int, renewals:int, calculated:int,
	 *   findings:array<int,Recalcproof_Finding>, ran:array<int,string>, skipped:array<int,string>,
	 *   failed:array<string,string>, statuses:array<string,int>, headline:array
	 * }
	 */
	public function run( Recalcproof_Scan_Context $context ): array {
		$findings = array();
		$ran      = array();
		$failed   = array();

		foreach ( $this->registry->applicable( $context ) as $id => $check ) {
			try {
				foreach ( $check->run( $context ) as $finding ) {
					$findings[ $finding->fingerprint() ] ??= $finding;
				}

				$ran[] = (string) $id;
			} catch ( Throwable $e ) {
				$failed[ (string) $id ] = $e->getMessage();

				if ( function_exists( 'do_action' ) ) {
					do_action( 'recalcproof_check_failed', (string) $id, $e->getMessage() );
				}
			}
		}

		$statuses = array();

		foreach ( $context->plans as $plan ) {
			$statuses[ $plan->status() ] = ( $statuses[ $plan->status() ] ?? 0 ) + 1;
		}

		ksort( $statuses );

		return array(
			'window_days' => $context->window_days,
			'checked_at'  => $context->checked_at,
			'renewals'    => count( $context->plans ),
			'calculated'  => count( $context->calculated() ),
			'findings'    => $this->sort( array_values( $findings ) ),
			'ran'         => $ran,
			'skipped'     => $this->registry->skipped( $context ),
			'failed'      => $failed,
			'statuses'    => $statuses,
			'headline'    => $context->headline(),
		);
	}

	/**
	 * Worst first, then the largest amount either way (over-collection is a
	 * liability, not a smaller problem), then by subscription.
	 *
	 * @param array<int,Recalcproof_Finding> $findings
	 * @return array<int,Recalcproof_Finding>
	 */
	private function sort( array $findings ): array {
		usort(
			$findings,
			static fn( Recalcproof_Finding $a, Recalcproof_Finding $b ): int =>
				array( $a->severity, -abs( $a->money_minor ), $a->subscription_id, $a->check_id )
				<=> array( $b->severity, -abs( $b->money_minor ), $b->subscription_id, $b->check_id )
		);

		return $findings;
	}
}
