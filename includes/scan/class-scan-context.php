<?php
/**
 * What a scan looked at: the engine's Plan for every renewal due in the window.
 *
 * Built by the scan runner (which talks to WooCommerce) and read by the checks
 * (which do not). `checked_at` is passed in, never read from the clock here, so
 * a fixture context is the same context every time.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Scan_Context {

	/**
	 * @param array<int,Recalcproof_Plan> $plans One per renewal in the window.
	 */
	public function __construct(
		public readonly array $plans,
		public readonly int $window_days,
		public readonly int $checked_at
	) {
		foreach ( $plans as $plan ) {
			if ( ! $plan instanceof Recalcproof_Plan ) {
				throw new InvalidArgumentException( 'A scan context holds Recalcproof_Plan objects only' );
			}
		}
	}

	/** @return array<int,Recalcproof_Plan> The plans whose totals were worked out. */
	public function calculated(): array {
		return array_values( array_filter( $this->plans, static fn( Recalcproof_Plan $p ) => $p->calculated() ) );
	}

	/** Headline per currency (Recalcproof_Drift::headline) over the calculated plans. */
	public function headline(): array {
		return Recalcproof_Drift::headline(
			array_map(
				static function ( Recalcproof_Plan $p ): array {
					$a = $p->to_array();

					return array(
						'currency' => $a['currency'],
						'delta'    => $a['delta'],
						'period'   => $a['period'],
						'interval' => $a['interval'],
					);
				},
				$this->calculated()
			)
		);
	}
}
