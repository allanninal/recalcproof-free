<?php
/**
 * May this renewal be recalculated at all? Every gate in plan sections 4.1 to
 * 4.3 that can be answered from the snapshot and the environment.
 *
 * Returns the FIRST refusal, in a fixed order, so the same renewal always
 * gets the same reason: store-wide state first (a staging copy or an untested
 * Subscriptions version stops everything), then the subscription's own
 * shape, then store tax configuration, then the gateway. A gateway that is
 * merely untested does not refuse; it caps the outcome at Preview, which the
 * engine applies after the calculation so the merchant still sees the number.
 *
 * The renewal-time states (not a pending renewal, already applied, zero
 * total, the doing_action guard) belong to the apply step, which has the
 * order in hand; they are not here.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Eligibility {

	/**
	 * Subscriptions minors with a passing integration run (Gate B, 2026-11-18;
	 * 9.6.0 on 2026-12-29). Patch releases inside a tested minor pass; anything
	 * else is fenced. A list, not a range: 9.5 has had no run, so it stays
	 * fenced although 9.6 is inside.
	 */
	public const TESTED_MINORS = array( '9.3', '9.4', '9.6' );

	/**
	 * @return array{0:?Recalcproof_Decision,1:string} The refusal or null, and the gateway tier.
	 */
	public static function check( Recalcproof_Renewal_Snapshot $snapshot, Recalcproof_Environment $env ): array {
		[ $tier, $gateway_decision ] = Recalcproof_Gateway_Policy::classify( $snapshot );

		$refusal = self::store_state( $env )
			?? self::subscription( $snapshot, $env )
			?? self::store_tax( $env )
			?? ( Recalcproof_Gateway_Policy::REFUSED === $tier ? $gateway_decision : null );

		return array( $refusal, $tier );
	}

	/** True when this exact Subscriptions version sits inside a tested minor. */
	public static function version_is_tested( string $version ): bool {
		if ( ! preg_match( '/^(\d+)\.(\d+)(?:\.\d+)?$/', $version, $m ) ) {
			return false;
		}

		return in_array( $m[1] . '.' . $m[2], self::TESTED_MINORS, true );
	}

	private static function store_state( Recalcproof_Environment $env ): ?Recalcproof_Decision {
		if ( $env->is_staging() ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::STAGING_SITE );
		}

		if ( ! $env->has_paid_subscriptions() || ! self::version_is_tested( $env->subscriptions_version() ) ) {
			return Recalcproof_Decision::for_reason(
				Recalcproof_Reason::VERSION_FENCE,
				array(
					'version' => $env->subscriptions_version(),
					'paid'    => $env->has_paid_subscriptions(),
				)
			);
		}

		return null;
	}

	private static function subscription( Recalcproof_Renewal_Snapshot $s, Recalcproof_Environment $env ): ?Recalcproof_Decision {
		if ( $s->flag( 'manual' ) ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::MANUAL );
		}

		if ( $s->flag( 'unknown_schedule' ) ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::PREPAID_SCHEDULE );
		}

		if ( $s->flag( 'switched' ) ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::SWITCHED );
		}

		if ( count( $s->shipping() ) > 1 ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::MULTI_SHIPPING, array( 'lines' => count( $s->shipping() ) ) );
		}

		if ( '' !== $env->multi_currency() && $s->currency() !== $env->base_currency() ) {
			return Recalcproof_Decision::for_reason(
				Recalcproof_Reason::CURRENCY,
				array(
					'plugin'   => $env->multi_currency(),
					'currency' => $s->currency(),
					'base'     => $env->base_currency(),
				)
			);
		}

		return null;
	}

	private static function store_tax( Recalcproof_Environment $env ): ?Recalcproof_Decision {
		// S Test 8a: with prices including tax, a GST change moved the gross
		// the customer pays (60.00 to 61.08). Refused store-wide in v1.
		if ( $env->prices_include_tax() ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::TAX_INCLUSIVE );
		}

		if ( '' !== $env->tax_plugin() ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::TAX_PLUGIN, array( 'plugin' => $env->tax_plugin() ) );
		}

		return null;
	}
}
