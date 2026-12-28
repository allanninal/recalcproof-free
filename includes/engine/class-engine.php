<?php
/**
 * Plan section 3.3: the pure core, as four steps around the two adapter calls.
 *
 *   gate()     may this renewal be calculated, and is it held by policy?
 *   needs()    what the adapters must fetch: today's rates, a free-shipping instance
 *   shipping() today's shipping cost from what they fetched
 *   decide()   given the totals the tax adapter worked out, the Plan
 *
 * The rate and tax NUMBERS are core WooCommerce's (the adapters call it); the
 * decisions about them are made here, so every decision can be proved from
 * fixtures. The adapters never decide anything, and this never fetches
 * anything.
 *
 * Held is not refused. A pinned or retained subscription can still be priced
 * at today's rates, and the preview prices it, because what the store absorbs
 * by keeping sign-up amounts is the number a merchant installs this to see.
 * The decision stays the hold, so nothing that reads the Plan can apply it.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Engine {

	/** Detail value on calc.no_match when the subscription had free shipping and today's rule says it would pay. */
	public const RULE_FREE_NOT_MET = 'free_shipping_not_met';

	/** Detail value on calc.no_match when the free-shipping instance is disabled or deleted. */
	public const RULE_GONE = 'instance_gone';

	/**
	 * @param array{policy:string, pin:?array} $sub See Recalcproof_Policy::before().
	 * @return array{refusal:?Recalcproof_Decision, hold:?Recalcproof_Decision, tier:string}
	 */
	public static function gate( Recalcproof_Renewal_Snapshot $snapshot, Recalcproof_Environment $env, Recalcproof_Settings $settings, array $sub ): array {
		[ $refusal, $tier ] = Recalcproof_Eligibility::check( $snapshot, $env );

		if ( $refusal ) {
			return array(
				'refusal' => $refusal,
				'hold'    => null,
				'tier'    => $tier,
			);
		}

		$hold = Recalcproof_Policy::before( $snapshot, $env, $settings, $sub );

		// Both halves switched off is the store keeping its sign-up amounts,
		// whatever the store policy says.
		if ( null === $hold && ! $settings->get( 'recalc_shipping' ) && ! $settings->get( 'recalc_tax' ) ) {
			$hold = Recalcproof_Decision::for_reason( Recalcproof_Reason::RETAIN, array( 'level' => 'toggles' ) );
		}

		return array(
			'refusal' => null,
			'hold'    => $hold,
			'tier'    => $tier,
		);
	}

	/**
	 * What the adapters must fetch before shipping() can answer. Nothing is
	 * fetched for a renewal that needs nothing: an unsupported method is
	 * refused without booting a cart.
	 *
	 * @return array{rates:bool, free_shipping_instance:?int}
	 */
	public static function needs( Recalcproof_Renewal_Snapshot $snapshot, Recalcproof_Settings $settings ): array {
		$ship = $snapshot->shipping();
		$none = array(
			'rates'                  => false,
			'free_shipping_instance' => null,
		);

		if ( ! $settings->get( 'recalc_shipping' ) || 1 !== count( $ship ) ) {
			return $none;
		}

		$method = $ship[0]['method_id'];

		if ( 'free_shipping' === $method ) {
			return array(
				'rates'                  => false,
				'free_shipping_instance' => $ship[0]['instance_id'],
			);
		}

		return array(
			'rates'                  => in_array( $method, Recalcproof_Method_Matcher::SUPPORTED, true ),
			'free_shipping_instance' => null,
		);
	}

	/**
	 * Today's shipping cost, ex tax, in minor units.
	 *
	 * @param Recalcproof_Rate_Offer[] $offers        What WooCommerce offers the package (paid methods).
	 * @param array|null               $free_settings The subscription's free-shipping instance, or null when gone.
	 * @return int|null|Recalcproof_Decision The cost; null to keep the stored shipping (no line,
	 *         or shipping not recalculated); or a refusal.
	 */
	public static function shipping( Recalcproof_Renewal_Snapshot $snapshot, Recalcproof_Settings $settings, array $offers, ?array $free_settings, bool $display_incl ) {
		// A deleted product refuses the renewal whether or not shipping is
		// recalculated: its shipping class and tax treatment are unknown.
		$package = Recalcproof_Package_Builder::build( $snapshot );

		if ( $package instanceof Recalcproof_Decision ) {
			return $package;
		}

		$ship = $snapshot->shipping();

		if ( ! $settings->get( 'recalc_shipping' ) || array() === $ship ) {
			return null;
		}

		if ( 1 === count( $ship ) && 'free_shipping' === $ship[0]['method_id'] ) {
			$line = $ship[0];
			$gone = array(
				'method' => 'free_shipping:' . $line['instance_id'],
				'title'  => $line['title'],
			);

			if ( null === $free_settings ) {
				return Recalcproof_Decision::for_reason( Recalcproof_Reason::NO_MATCH, $gone + array( 'rule' => self::RULE_GONE ) );
			}

			$free = Recalcproof_Free_Shipping_Rule::applies( $snapshot, $free_settings, $display_incl );

			if ( $free instanceof Recalcproof_Decision ) {
				return $free;
			}

			// Never substitute a paid method for the free one the customer
			// signed up with: which one, and at what price, is the merchant's call.
			return $free ? 0 : Recalcproof_Decision::for_reason( Recalcproof_Reason::NO_MATCH, $gone + array( 'rule' => self::RULE_FREE_NOT_MET ) );
		}

		$match = Recalcproof_Method_Matcher::match( $snapshot, $offers );

		return $match instanceof Recalcproof_Rate_Offer ? $match->cost_minor() : $match;
	}

	/**
	 * @param array{refusal:?Recalcproof_Decision, hold:?Recalcproof_Decision, tier:string} $gate
	 * @param array{total:int, shipping:int, shipping_tax:int, cart_tax:int, vat_exempt:bool} $totals From the tax adapter.
	 * @param array{quote:?int, daily_increase_so_far:int, approved:bool} $ctx See Recalcproof_Policy::after().
	 */
	public static function decide( Recalcproof_Renewal_Snapshot $snapshot, array $gate, array $totals, Recalcproof_Environment $env, Recalcproof_Settings $settings, array $ctx ): Recalcproof_Plan {
		if ( $gate['refusal'] ) {
			return new Recalcproof_Plan( $snapshot, $gate['refusal'], $gate['tier'] );
		}

		// S Test 8f: an exempt customer whose exemption did not carry over is
		// silently charged tax. Refuse rather than price them.
		if ( (bool) ( $totals['vat_exempt'] ?? false ) !== $snapshot->flag( 'vat_exempt' ) ) {
			return new Recalcproof_Plan( $snapshot, Recalcproof_Decision::for_reason( Recalcproof_Reason::EXEMPT_LOST ), $gate['tier'] );
		}

		$drift = Recalcproof_Drift::compare( $snapshot, $totals );

		if ( $gate['hold'] ) {
			$hold = $gate['hold'];

			return new Recalcproof_Plan(
				$snapshot,
				new Recalcproof_Decision(
					$hold->kind(),
					$hold->reason(),
					$hold->detail() + array(
						'old'      => $drift['old']['total'],
						'new'      => $drift['new']['total'],
						'delta'    => $drift['delta'],
						'currency' => $drift['currency'],
					)
				),
				$gate['tier'],
				$drift
			);
		}

		return new Recalcproof_Plan( $snapshot, Recalcproof_Policy::after( $drift, $gate['tier'], $env, $settings, $ctx ), $gate['tier'], $drift );
	}

	/** A Plan for a renewal stopped before its totals were worked out. */
	public static function refused( Recalcproof_Renewal_Snapshot $snapshot, Recalcproof_Decision $decision, string $tier ): Recalcproof_Plan {
		return new Recalcproof_Plan( $snapshot, $decision, $tier );
	}
}
