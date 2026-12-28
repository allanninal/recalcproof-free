<?php
/**
 * Has what a subscriber will pay for their items and shipping moved since
 * they last paid? (1.1, price-change plan section 3.1.)
 *
 * Phase 0 found that no edit leaves a note of who made it: the admin's item
 * editor, a bulk-price plugin writing through the API and a quantity change
 * all just change the subscription's lines, and the next renewal copies them
 * (research/recalcproof-1.1-phase-0/FINDINGS.md, spike A). So a change is read
 * by comparing the subscription as it stands with the baseline, whoever made it.
 *
 * Kinds, by the net change before tax: none, rounding (one minor unit either
 * way, as in Recalcproof_Drift), increase, decrease, and currency when the two
 * cannot be compared. A line that rose while another fell by more is a
 * decrease: the customer pays less, so there is nothing to tell them.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Price_Change {

	public const NONE     = 'none';
	public const ROUNDING = 'rounding';
	public const UP       = 'increase';
	public const DOWN     = 'decrease';
	public const CURRENCY = 'currency';

	/**
	 * @param array{lines:list<array>, shipping:int, currency:string} $now The subscription as it stands,
	 *        in the same shape as a baseline (minor units, before tax).
	 * @return array{kind:string, was:int, now:int, delta:int, lines:list<array{key:string, product_id:int, variation_id:int, was_qty:int, now_qty:int, was:int, now:int}>, shipping:array{was:int, now:int}, hash:string}
	 *         lines lists only lines that moved, were added or were removed; hash identifies these exact
	 *         new amounts, so a notice is sent once per change.
	 */
	public static function compare( Recalcproof_Price_Baseline $base, array $now ): array {
		$current = Recalcproof_Price_Baseline::from_array(
			$now + array(
				'source_order' => 0,
				'paid_at'      => 0,
			)
		);
		$was     = $base->total();
		$is      = $current->total();
		$moved   = array();

		foreach ( array_unique( array_merge( array_keys( $base->lines() ), array_keys( $current->lines() ) ) ) as $key ) {
			$a = $base->lines()[ $key ] ?? null;
			$b = $current->lines()[ $key ] ?? null;

			if ( $a && $b && $a['total'] === $b['total'] && $a['qty'] === $b['qty'] ) {
				continue;
			}

			$moved[] = array(
				'key'          => $key,
				'product_id'   => (int) ( $a['product_id'] ?? $b['product_id'] ),
				'variation_id' => (int) ( $a['variation_id'] ?? $b['variation_id'] ),
				'was_qty'      => (int) ( $a['qty'] ?? 0 ),
				'now_qty'      => (int) ( $b['qty'] ?? 0 ),
				'was'          => (int) ( $a['total'] ?? 0 ),
				'now'          => (int) ( $b['total'] ?? 0 ),
			);
		}

		usort( $moved, static fn( $x, $y ) => strcmp( $x['key'], $y['key'] ) );

		$delta = $is - $was;

		if ( $base->currency() !== $current->currency() ) {
			$kind = self::CURRENCY;
		} elseif ( 0 === $delta && array() === $moved && $base->shipping() === $current->shipping() ) {
			$kind = self::NONE;
		} elseif ( abs( $delta ) <= Recalcproof_Drift::NOISE_FLOOR_MINOR ) {
			$kind = self::ROUNDING;
		} else {
			$kind = $delta > 0 ? self::UP : self::DOWN;
		}

		return array(
			'kind'     => $kind,
			'was'      => $was,
			'now'      => $is,
			'delta'    => $delta,
			'lines'    => $moved,
			'shipping' => array(
				'was' => $base->shipping(),
				'now' => $current->shipping(),
			),
			'hash'     => self::hash( $current ),
		);
	}

	/** The new amounts, as Recalcproof_Plan::hash() does it: 32 hex characters, same amounts same hash. */
	private static function hash( Recalcproof_Price_Baseline $now ): string {
		$parts = array( $now->currency(), $now->shipping() );

		foreach ( $now->lines() as $key => $line ) {
			$parts[] = $key . '=' . $line['qty'] . 'x' . $line['total'];
		}

		return substr( hash( 'sha256', implode( '|', $parts ) ), 0, 32 );
	}
}
