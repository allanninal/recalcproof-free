<?php
/**
 * What a renewal does about a price change (1.1, price-change plan sections
 * 3.3 to 3.5, approved 2026-11-22).
 *
 * - raise: the change goes through, because the customer was told in time,
 *   or no rule and no store setting asks for a notice.
 * - hold: the renewal is charged the baseline once, because the customer was
 *   not told in time, or is grandfathered until a later date. Only where
 *   Recalcproof can write the renewal (Live, on a gateway it allows).
 * - warn: the same cases where it cannot: the renewal goes through as
 *   Subscriptions made it and the merchant is told (owner: hold where Live,
 *   warn elsewhere).
 * - none: nothing rose.
 * - notice: only in a projection (project()): no notice yet, but one can
 *   still go out in time, so the daily job will send it.
 *
 * A hold changes the renewal order only; the subscription keeps its new
 * price for the next renewal (Phase 0, spike B: that is what Stripe charges,
 * a retry included).
 *
 * New York's consent link does not open the gate: 527-a(1)(g) asks for the
 * notice in its window whatever the consent, and (b-1) is about what happens
 * after the charge (the refund-due list). So consent is not an input here.
 *
 * Codes are stored in the log; a code is never renamed once shipped.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Price_Gate {

	public const RAISE = 'raise';
	public const HOLD  = 'hold';
	public const WARN  = 'warn';
	public const NONE  = 'none';
	/** Projections only: the notice is still to be sent, in time. */
	public const NOTICE = 'notice';

	public const NO_CHANGE     = 'price.no_change';
	public const DECREASE      = 'price.decrease';
	public const CURRENCY      = 'price.currency';
	public const NOTICED       = 'price.noticed';
	public const NO_RULE       = 'price.no_rule';
	public const NOT_NOTICED   = 'price.not_noticed';
	public const LATE_NOTICE   = 'price.late_notice';
	public const GRANDFATHERED = 'price.grandfathered';
	public const NOTICE_DUE    = 'price.notice_due';

	/** @return array<string,string> Every code. */
	public static function codes(): array {
		return array( self::NO_CHANGE, self::DECREASE, self::CURRENCY, self::NOTICED, self::NO_RULE, self::NOT_NOTICED, self::LATE_NOTICE, self::GRANDFATHERED, self::NOTICE_DUE );
	}

	/**
	 * @param array      $change            Recalcproof_Price_Change::compare().
	 * @param list<string> $rules           Recalcproof_Notice_Window::rules() for the customer.
	 * @param bool       $store_notices     The store's "email the customer first" setting.
	 * @param int|null   $notice_sent       When the notice for this change hash went out, or null.
	 * @param int        $renewal           When the renewal is charged.
	 * @param int|null   $grandfather_until Keep the baseline for renewals before this moment, or null.
	 * @param bool       $can_write         Live, on a gateway Recalcproof is allowed to change.
	 * @return array{action:string, reason:string}
	 */
	public static function decide( array $change, array $rules, bool $store_notices, ?int $notice_sent, int $renewal, ?int $grandfather_until, bool $can_write ): array {
		$hold = static fn( string $reason ) => array(
			'action' => $can_write ? self::HOLD : self::WARN,
			'reason' => $reason,
		);

		if ( Recalcproof_Price_Change::CURRENCY === $change['kind'] ) {
			return array(
				'action' => self::NONE,
				'reason' => self::CURRENCY,
			);
		}

		if ( Recalcproof_Price_Change::UP !== $change['kind'] ) {
			return array(
				'action' => self::NONE,
				'reason' => Recalcproof_Price_Change::DOWN === $change['kind'] ? self::DECREASE : self::NO_CHANGE,
			);
		}

		// Grandfathered first: a notice does not end a promise made to the customer.
		if ( null !== $grandfather_until && $renewal < $grandfather_until ) {
			return $hold( self::GRANDFATHERED );
		}

		if ( array() === $rules && ! $store_notices ) {
			return array(
				'action' => self::RAISE,
				'reason' => self::NO_RULE,
			);
		}

		if ( null === $notice_sent || $notice_sent > $renewal ) {
			return $hold( self::NOT_NOTICED );
		}

		if ( ! Recalcproof_Notice_Window::is_timely( $rules, $notice_sent, $renewal ) ) {
			return $hold( self::LATE_NOTICE );
		}

		return array(
			'action' => self::RAISE,
			'reason' => self::NOTICED,
		);
	}

	/**
	 * What a renewal still to come will meet, seen today (the Upcoming tab):
	 * decide() at the renewal, except that a notice not sent yet but still in
	 * time is "notice" (the daily job sends it), not a hold.
	 *
	 * @param int $now Today. The other parameters are decide()'s.
	 * @return array{action:string, reason:string}
	 */
	public static function project( array $change, array $rules, bool $store_notices, ?int $notice_sent, int $renewal, int $now, ?int $grandfather_until, bool $can_write ): array {
		$d = self::decide( $change, $rules, $store_notices, $notice_sent, $renewal, $grandfather_until, $can_write );

		if ( self::NOT_NOTICED === $d['reason'] && Recalcproof_Notice_Window::is_timely( $rules, $now, $renewal ) ) {
			return array(
				'action' => self::NOTICE,
				'reason' => self::NOTICE_DUE,
			);
		}

		return $d;
	}

	/**
	 * Can a renewal be held at the baseline by setting its line prices back?
	 * Only when every line is the same product in the same quantity: setting a
	 * quantity back changes what is sent, and a line added or removed has no
	 * old price to charge. Those are warned about instead.
	 */
	public static function holdable( array $change ): bool {
		foreach ( $change['lines'] as $line ) {
			if ( $line['was_qty'] !== $line['now_qty'] || 0 === $line['was_qty'] ) {
				return false;
			}
		}

		return true;
	}

	/** New York GBL 527-a(1)(b-1): days after a raised charge in which a cancel earns a pro-rata refund. */
	public const NY_CANCEL_DAYS = 14;

	/**
	 * The pro-rata refund New York owes a customer charged a raised price
	 * without consenting who cancels within 14 days of the charge (plan 3.6):
	 * the charge times the share of its period left at the cancel. Null when
	 * the cancel is outside the 14 days or after the period.
	 *
	 * @return array{amount:int, left:int, period:int}|null Seconds left and in the period.
	 */
	public static function ny_refund( int $charged, int $paid_at, int $period_end, int $cancelled_at ): ?array {
		if ( $cancelled_at < $paid_at || $cancelled_at - $paid_at > self::NY_CANCEL_DAYS * Recalcproof_Notice_Window::DAY || $period_end <= $cancelled_at ) {
			return null;
		}

		$period = $period_end - $paid_at;
		$left   = $period_end - $cancelled_at;

		return array(
			'amount' => (int) round( $charged * $left / $period ),
			'left'   => $left,
			'period' => $period,
		);
	}

	/**
	 * Until when a subscription keeps its baseline: the latest end date of the
	 * choices that cover it, or null when none does.
	 *
	 * @param list<array{until:int}> $choices Each also grandfathered()'s choice keys.
	 * @param array{id:int, product_ids:list<int>, start:int} $sub
	 */
	public static function grandfathered_until( array $choices, array $sub ): ?int {
		$until = null;

		foreach ( $choices as $choice ) {
			if ( self::grandfathered( $choice, $sub ) ) {
				$until = max( (int) $until, (int) $choice['until'] );
			}
		}

		return $until;
	}

	/**
	 * Which subscriptions a grandfathering choice covers (plan 3.5): any of the
	 * listed subscriptions, or those with one of the listed products, signed up
	 * before a date. An empty choice covers nothing, so a slip cannot
	 * grandfather the whole store.
	 *
	 * @param array{subscription_ids?:list<int>, product_ids?:list<int>, signed_up_before?:?int} $choice
	 * @param array{id:int, product_ids:list<int>, start:int}                                      $sub
	 */
	public static function grandfathered( array $choice, array $sub ): bool {
		$ids      = array_map( 'intval', (array) ( $choice['subscription_ids'] ?? array() ) );
		$products = array_map( 'intval', (array) ( $choice['product_ids'] ?? array() ) );
		$before   = $choice['signed_up_before'] ?? null;

		if ( in_array( (int) $sub['id'], $ids, true ) ) {
			return true;
		}

		if ( array() === $products && null === $before ) {
			return false;
		}

		$product_ok = array() === $products || array() !== array_intersect( $products, array_map( 'intval', $sub['product_ids'] ) );
		$date_ok    = null === $before || (int) $sub['start'] < (int) $before;

		return $product_ok && $date_ok;
	}
}
