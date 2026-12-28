<?php
/**
 * The engine's answer for one renewal: what it would charge, and what happens.
 *
 * One shape for every outcome, so the preview, the scan, the log and (Phase 4)
 * the apply hook all read the same object. A refused renewal has a decision and
 * no numbers; a calculated one has both. A renewal held by policy (pinned,
 * retained, excluded) is calculated anyway when the caller asks, because
 * "your next 30 days would collect $X more" is the point of the preview even
 * while the store keeps the sign-up amounts; its decision still says it will
 * not change.
 *
 * hash() is what an approval binds to (plan 3.5): the subscription, the date,
 * and the numbers. Different numbers on the day mean a different hash, so an
 * approval can never apply an amount the merchant did not see.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Plan {

	/** Status chips on the Upcoming tab (plan 3.8), one per plan. */
	public const WILL_CHANGE     = 'will_change';
	public const SAME            = 'same';
	public const CANNOT          = 'cannot_calculate';
	public const SKIPPED_GATEWAY = 'skipped_gateway';
	public const PINNED          = 'pinned';
	public const KEPT            = 'kept';
	public const OVER_CAP        = 'over_cap';
	public const NEEDS_NOTICE    = 'needs_notice';
	public const ERROR           = 'error';

	/** Reasons that mean "the numbers could not be worked out", as opposed to "chose not to". */
	private const CANNOT_REASONS = array(
		Recalcproof_Reason::VERSION_FENCE,
		Recalcproof_Reason::STAGING_SITE,
		Recalcproof_Reason::PREPAID_SCHEDULE,
		Recalcproof_Reason::SWITCHED,
		Recalcproof_Reason::MULTI_SHIPPING,
		Recalcproof_Reason::CURRENCY,
		Recalcproof_Reason::TAX_INCLUSIVE,
		Recalcproof_Reason::TAX_PLUGIN,
		Recalcproof_Reason::METHOD_UNSUPPORTED,
		Recalcproof_Reason::NO_MATCH,
		Recalcproof_Reason::MISMATCH_REFERENCE,
		Recalcproof_Reason::EXEMPT_LOST,
		Recalcproof_Reason::COUPON_UNREADABLE,
		Recalcproof_Reason::LINE_MISSING,
	);

	private const GATEWAY_REASONS = array(
		Recalcproof_Reason::MANUAL,
		Recalcproof_Reason::GATEWAY_FIXED_AMOUNT,
		Recalcproof_Reason::GATEWAY_BUNDLED_BILLING,
	);

	/** @var int */
	private $subscription_id;

	/** @var string */
	private $next_payment;

	/** @var string */
	private $currency;

	/** @var int */
	private $decimals;

	/** @var string */
	private $billing_period;

	/** @var int */
	private $billing_interval;

	/** @var Recalcproof_Decision */
	private $decision;

	/** @var string */
	private $tier;

	/** @var array|null Recalcproof_Drift::compare() output, or null when nothing was calculated. */
	private $drift;

	/** @var string method_id:instance_id of the stored shipping line, or ''. */
	private $method;

	/**
	 * @param array|null $drift Recalcproof_Drift::compare() output.
	 */
	public function __construct( Recalcproof_Renewal_Snapshot $snapshot, Recalcproof_Decision $decision, string $tier, ?array $drift = null ) {
		$ship = $snapshot->shipping();

		$this->subscription_id  = $snapshot->subscription_id();
		$this->next_payment     = $snapshot->next_payment();
		$this->currency         = $snapshot->currency();
		$this->decimals         = $snapshot->decimals();
		$this->billing_period   = $snapshot->billing_period();
		$this->billing_interval = $snapshot->billing_interval();
		$this->decision         = $decision;
		$this->tier             = $tier;
		$this->drift            = $drift;
		$this->method           = 1 === count( $ship ) ? $ship[0]['method_id'] . ':' . $ship[0]['instance_id'] : '';
	}

	public function subscription_id(): int {
		return $this->subscription_id;
	}

	public function next_payment(): string {
		return $this->next_payment;
	}

	public function currency(): string {
		return $this->currency;
	}

	public function decision(): Recalcproof_Decision {
		return $this->decision;
	}

	public function tier(): string {
		return $this->tier;
	}

	public function method(): string {
		return $this->method;
	}

	/** Were today's amounts worked out? */
	public function calculated(): bool {
		return null !== $this->drift;
	}

	/** @return array|null Recalcproof_Drift::compare() output. */
	public function drift(): ?array {
		return $this->drift;
	}

	/** New minus stored total, in minor units; 0 when not calculated. */
	public function delta(): int {
		return null === $this->drift ? 0 : (int) $this->drift['delta'];
	}

	public function annual_delta(): int {
		return null === $this->drift ? 0 : Recalcproof_Drift::annualise( $this->delta(), $this->billing_period, $this->billing_interval );
	}

	/** One chip, from the decision: what a merchant scanning the Upcoming tab needs first. */
	public function status(): string {
		$reason = $this->decision->reason();
		$kind   = $this->decision->kind();

		if ( Recalcproof_Decision::ERROR === $kind ) {
			return self::ERROR;
		}

		if ( in_array( $reason, self::CANNOT_REASONS, true ) ) {
			return self::CANNOT;
		}

		if ( in_array( $reason, self::GATEWAY_REASONS, true ) ) {
			return self::SKIPPED_GATEWAY;
		}

		if ( Recalcproof_Reason::PINNED === $reason ) {
			return self::PINNED;
		}

		if ( in_array( $reason, array( Recalcproof_Reason::RETAIN, Recalcproof_Reason::EXCLUDED ), true ) ) {
			return self::KEPT;
		}

		if ( Recalcproof_Decision::PARK === $kind ) {
			return self::OVER_CAP;
		}

		if ( Recalcproof_Reason::NOTICE_REQUIRED === $reason ) {
			return self::NEEDS_NOTICE;
		}

		if ( Recalcproof_Reason::NO_CHANGE === $reason ) {
			return self::SAME;
		}

		// Applied, or a preview of an apply ("would"): the total will move.
		return self::WILL_CHANGE;
	}

	/**
	 * What an approval binds to. The amounts are in it on purpose: a rate that
	 * moves again before the renewal makes a new plan that needs a new approval.
	 */
	public function hash(): string {
		$d = $this->drift;

		return substr(
			hash(
				'sha256',
				implode(
					'|',
					array(
						$this->subscription_id,
						$this->next_payment,
						$this->currency,
						$this->method,
						null === $d ? '' : $d['old']['total'],
						null === $d ? '' : $d['new']['total'],
						null === $d ? '' : $d['new']['shipping'],
						null === $d ? '' : $d['new']['shipping_tax'] + $d['new']['cart_tax'],
					)
				)
			),
			0,
			32
		);
	}

	/** Flat, for the log, the CLI and the preview cache. */
	public function to_array(): array {
		$d = $this->drift;

		return array(
			'subscription_id' => $this->subscription_id,
			'next_payment'    => $this->next_payment,
			'currency'        => $this->currency,
			'decimals'        => $this->decimals,
			'period'          => $this->billing_period,
			'interval'        => $this->billing_interval,
			'method'          => $this->method,
			'status'          => $this->status(),
			'decision'        => $this->decision->kind(),
			'reason'          => $this->decision->reason(),
			'detail'          => $this->decision->detail(),
			'tier'            => $this->tier,
			'calculated'      => null !== $d,
			'old_total'       => null === $d ? null : $d['old']['total'],
			'new_total'       => null === $d ? null : $d['new']['total'],
			'old_shipping'    => null === $d ? null : $d['old']['shipping'],
			'new_shipping'    => null === $d ? null : $d['new']['shipping'],
			'old_tax'         => null === $d ? null : $d['old']['shipping_tax'] + $d['old']['cart_tax'],
			'new_tax'         => null === $d ? null : $d['new']['shipping_tax'] + $d['new']['cart_tax'],
			'delta'           => $this->delta(),
			'annual_delta'    => $this->annual_delta(),
			'drift_kind'      => null === $d ? null : $d['kind'],
			'plan_hash'       => $this->hash(),
		);
	}
}
