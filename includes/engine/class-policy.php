<?php
/**
 * Plan section 3.5, as two pure functions around the calculation.
 *
 * before(): may this renewal be recalculated at all? Licence is settled before
 * the engine runs (no licence, no hook), so this starts at the gates, then the
 * pin, the subscription's own policy, exclusions and the store policy, in
 * that order. A pin outranks everything the merchant set store-wide, because
 * a pin is a promise to one customer.
 *
 * after(): given what today's amounts would be, what happens? No change and
 * rounding are skips. Increases meet the caps, then the notice rule; a
 * decrease is never capped unless the merchant asked, and never waits for a
 * notice. Last, Preview (store mode, or an untested gateway) turns any
 * "would apply" into a preview that still carries the numbers.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Policy {

	/**
	 * @param array{policy:string, pin:?array{user:string,date:string,reason:string}} $sub
	 *        The subscription's override (inherit | retain | recalculate) and its pin, if any.
	 */
	public static function before( Recalcproof_Renewal_Snapshot $snapshot, Recalcproof_Environment $env, Recalcproof_Settings $settings, array $sub ): ?Recalcproof_Decision {
		[ $refusal ] = Recalcproof_Eligibility::check( $snapshot, $env );

		if ( $refusal ) {
			return $refusal;
		}

		if ( ! empty( $sub['pin'] ) ) {
			return Recalcproof_Decision::for_reason(
				Recalcproof_Reason::PINNED,
				array(
					'user' => (string) $sub['pin']['user'],
					'date' => (string) $sub['pin']['date'],
					'why'  => (string) $sub['pin']['reason'],
				)
			);
		}

		$policy = (string) ( $sub['policy'] ?? 'inherit' );

		if ( ! in_array( $policy, array( 'inherit', 'retain', 'recalculate' ), true ) ) {
			throw new InvalidArgumentException( "Unknown subscription policy: {$policy}" );
		}

		if ( 'retain' === $policy ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::RETAIN, array( 'level' => 'subscription' ) );
		}

		foreach ( $snapshot->lines() as $line ) {
			if ( in_array( $line['product_id'], $settings->get( 'excluded_products' ), true ) ) {
				return Recalcproof_Decision::for_reason( Recalcproof_Reason::EXCLUDED, array( 'product' => $line['product_id'] ) );
			}
		}

		foreach ( $snapshot->shipping() as $ship ) {
			$key = $ship['method_id'] . ':' . $ship['instance_id'];

			if ( in_array( $key, $settings->get( 'excluded_methods' ), true ) ) {
				return Recalcproof_Decision::for_reason( Recalcproof_Reason::EXCLUDED, array( 'method' => $key ) );
			}
		}

		// A subscription set to recalculate overrides a store that retains.
		if ( 'inherit' === $policy && 'retain' === $settings->get( 'store_policy' ) ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::RETAIN, array( 'level' => 'store' ) );
		}

		return null;
	}

	/**
	 * @param array $drift  Recalcproof_Drift::compare() output.
	 * @param string $tier  Recalcproof_Gateway_Policy tier: live or preview.
	 * @param array{quote:?int, daily_increase_so_far:int, approved:bool} $ctx
	 *        quote: the new total the customer was told (null: no notice sent);
	 *        approved: an approval bound to this plan's hash and next_payment.
	 */
	public static function after( array $drift, string $tier, Recalcproof_Environment $env, Recalcproof_Settings $settings, array $ctx ): Recalcproof_Decision {
		$delta  = (int) $drift['delta'];
		$old    = (int) $drift['old']['total'];
		$new    = (int) $drift['new']['total'];
		$detail = array(
			'old'      => $old,
			'new'      => $new,
			'delta'    => $delta,
			'currency' => (string) $drift['currency'],
		);

		if ( in_array( $drift['kind'], array( Recalcproof_Drift::NONE, Recalcproof_Drift::ROUNDING ), true ) ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::NO_CHANGE, $detail + array( 'kind' => $drift['kind'] ) );
		}

		$up       = Recalcproof_Drift::UP === $drift['kind'];
		$approved = ! empty( $ctx['approved'] );

		if ( ! $approved && ( $up || $settings->get( 'cap_decreases' ) ) ) {
			$change = abs( $delta );
			$abs    = $settings->get( 'cap_abs' );
			$bp     = $settings->get( 'cap_pct_bp' );

			if ( null !== $abs && $change > $abs ) {
				return Recalcproof_Decision::for_reason( Recalcproof_Reason::CAP_ABS, $detail + array( 'cap' => $abs ) );
			}

			// change / old > bp / 10000, in integers.
			if ( null !== $bp && $change * 10000 > $old * $bp ) {
				return Recalcproof_Decision::for_reason( Recalcproof_Reason::CAP_PCT, $detail + array( 'cap_bp' => $bp ) );
			}

			$daily = $settings->get( 'daily_cap' );

			if ( $up && null !== $daily && (int) ( $ctx['daily_increase_so_far'] ?? 0 ) + $delta > $daily ) {
				return Recalcproof_Decision::for_reason( Recalcproof_Reason::CAP_DAILY, $detail + array( 'cap' => $daily ) );
			}
		}

		$decision = Recalcproof_Decision::for_reason( Recalcproof_Reason::OK, $detail );

		// The notice rule applies to increases only: never charge more than the
		// customer was told, and never raise without telling them when notices are on.
		if ( $up && $settings->get( 'notices' ) ) {
			$quote = $ctx['quote'] ?? null;

			if ( null === $quote ) {
				return Recalcproof_Decision::for_reason( Recalcproof_Reason::NOTICE_REQUIRED, $detail );
			}

			if ( $new > (int) $quote + Recalcproof_Drift::NOISE_FLOOR_MINOR ) {
				$decision = Recalcproof_Decision::for_reason(
					Recalcproof_Reason::CAPPED_TO_QUOTE,
					array(
						'new'   => (int) $quote,
						'live'  => $new,
						'delta' => (int) $quote - $old,
					) + $detail
				);
			}
		}

		if ( ! $env->is_live() ) {
			return new Recalcproof_Decision( Recalcproof_Decision::PREVIEW, Recalcproof_Reason::PREVIEW_MODE, $decision->detail() + array( 'would' => $decision->reason() ) );
		}

		if ( Recalcproof_Gateway_Policy::PREVIEW === $tier ) {
			return new Recalcproof_Decision( Recalcproof_Decision::PREVIEW, Recalcproof_Reason::GATEWAY_UNTESTED, $decision->detail() + array( 'would' => $decision->reason() ) );
		}

		return $decision;
	}
}
