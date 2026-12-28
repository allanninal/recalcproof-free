<?php
/**
 * One subscription, end to end: read it, ask the engine, fetch what the
 * engine asks for, and return the engine's Plan. Writes nothing.
 *
 * The scan, the preview and (Phase 4) the renewal hook all come through here,
 * so the number a merchant previews is worked out by the same code that will
 * charge it.
 *
 * Every failure after the snapshot is read becomes a Plan with a reason, never
 * an exception to the caller: a runtime refusal (memory, no cart) with its own
 * code, anything else as error.exception with the message and no trace, since
 * a trace can carry customer data in its arguments.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Recalculator {

	private const CTX = array(
		'quote'                 => null,
		'daily_increase_so_far' => 0,
		'approved'              => false,
	);

	/**
	 * @param array $ctx       See Recalcproof_Policy::after(); scan defaults when empty. Also
	 *                         approval_hash: the plan hash a merchant approved, if any.
	 * @param bool  $price_held Price a renewal held by policy (pinned, retained,
	 *                          excluded) anyway. The preview does; the renewal hook will not.
	 * @return Recalcproof_Plan|null Null when the subscription has no next payment.
	 */
	public static function plan( WC_Subscription $sub, Recalcproof_Environment $env, Recalcproof_Settings $settings, array $ctx = array(), bool $price_held = true ): ?Recalcproof_Plan {
		$snapshot = Recalcproof_Snapshot_Reader::read( $sub );

		if ( null === $snapshot ) {
			return null;
		}

		$gate = Recalcproof_Engine::gate( $snapshot, $env, $settings, Recalcproof_Environment_Reader::subscription( $sub ) );

		if ( $gate['refusal'] ) {
			return Recalcproof_Engine::refused( $snapshot, $gate['refusal'], $gate['tier'] );
		}

		if ( $gate['hold'] && ! $price_held ) {
			return Recalcproof_Engine::refused( $snapshot, $gate['hold'], $gate['tier'] );
		}

		// A method this store's own check found pricing differently from
		// checkout is not priced at all (plan 4.4). Only when shipping is
		// recalculated: tax-only plans never look its rate up.
		$ship = $snapshot->shipping();

		if ( $settings->get( 'recalc_shipping' ) && 1 === count( $ship ) && Recalcproof_Conformance::failed( $ship[0]['method_id'] . ':' . $ship[0]['instance_id'] ) ) {
			return Recalcproof_Engine::refused( $snapshot, Recalcproof_Decision::for_reason( Recalcproof_Reason::MISMATCH_REFERENCE, array( 'method' => $ship[0]['method_id'] . ':' . $ship[0]['instance_id'] ) ), $gate['tier'] );
		}

		// WordPress pushes each running filter's name onto $wp_current_filter and
		// pops it on the way out, but not when a callback throws. Caught here,
		// that leaves the name behind, the enclosing hook's pop removes the wrong
		// one, and doing_action() answers wrongly for the rest of the request
		// (t-apply, 2026-11-18). So the stack is put back on every catch.
		$stack = $GLOBALS['wp_current_filter'] ?? array();

		try {
			$needs  = Recalcproof_Engine::needs( $snapshot, $settings );
			$offers = array();

			if ( $needs['rates'] ) {
				$package = Recalcproof_Package_Builder::build( $snapshot );

				if ( $package instanceof Recalcproof_Decision ) {
					return Recalcproof_Engine::refused( $snapshot, $package, $gate['tier'] );
				}

				$offers = Recalcproof_Rate_Source::offers( $package, (int) $sub->get_customer_id() );
			}

			$free = null === $needs['free_shipping_instance'] ? null : Recalcproof_Rate_Source::free_shipping_settings( $needs['free_shipping_instance'], $snapshot->decimals() );
			$incl = 'incl' === get_option( 'woocommerce_tax_display_cart' );
			$cost = Recalcproof_Engine::shipping( $snapshot, $settings, $offers, $free, $incl );

			if ( $cost instanceof Recalcproof_Decision ) {
				return Recalcproof_Engine::refused( $snapshot, $cost, $gate['tier'] );
			}

			$totals = Recalcproof_Tax_Calculator::totals( $sub, $cost );
			$ctx   += self::CTX;
			$plan   = Recalcproof_Engine::decide( $snapshot, $gate, $totals, $env, $settings, $ctx );

			// An approval binds to the numbers (plan 3.5). The hash is only known
			// once today's totals are, so decide again, at no cost (decide() is
			// pure), when it matches: different numbers stay parked.
			$approval = (string) ( $ctx['approval_hash'] ?? '' );

			if ( '' !== $approval && ! $ctx['approved'] && Recalcproof_Decision::PARK === $plan->decision()->kind() && hash_equals( $approval, $plan->hash() ) ) {
				$plan = Recalcproof_Engine::decide( $snapshot, $gate, $totals, $env, $settings, array( 'approved' => true ) + $ctx );
			}

			return $plan;
		} catch ( Recalcproof_Runtime_Exception $e ) {
			$GLOBALS['wp_current_filter'] = $stack; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- putting back what a throwing filter left behind.

			return Recalcproof_Engine::refused( $snapshot, Recalcproof_Decision::for_reason( $e->reason() ), $gate['tier'] );
		} catch ( Throwable $e ) {
			$GLOBALS['wp_current_filter'] = $stack; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- putting back what a throwing filter left behind.

			return Recalcproof_Engine::refused(
				$snapshot,
				Recalcproof_Decision::for_reason( Recalcproof_Reason::EXCEPTION, array( 'message' => substr( $e->getMessage(), 0, 200 ) ) ),
				$gate['tier']
			);
		}
	}
}
