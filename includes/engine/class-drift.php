<?php
/**
 * How far a renewal's stored amounts are from today's, and what that adds up to.
 *
 * Rounding-only: a difference of one minor unit or less is not drift. WooCommerce
 * rounds per line or at the subtotal (`woocommerce_tax_round_at_subtotal`), and
 * what the store used at sign-up cannot be known now, so 14.64 against 14.65
 * (S Test 8g) is the rounding mode, not a rate change. It is reported as
 * "rounding" and never applied, never noticed, never counted.
 *
 * Annualised by each subscription's own schedule (a fortnightly subscription
 * renews 26 times a year, not 12), and kept per currency: adding AUD to USD
 * makes a number nobody can use.
 *
 * Under- and over-collection are kept apart on purpose. Under-collection is
 * money the merchant absorbs; over-collection is money taken from customers
 * that a fall in rates no longer justifies, which is a liability, and netting
 * the two would hide it.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Drift {

	/** One minor unit: the most that rounding alone can explain. */
	public const NOISE_FLOOR_MINOR = 1;

	public const NONE     = 'none';
	public const ROUNDING = 'rounding';
	public const UP       = 'increase';
	public const DOWN     = 'decrease';

	/**
	 * @param array{total:int, shipping:int, shipping_tax:int, cart_tax:int} $new Today's amounts, minor units.
	 * @return array{kind:string, delta:int, old:array<string,int>, new:array<string,int>, currency:string}
	 */
	public static function compare( Recalcproof_Renewal_Snapshot $snapshot, array $new ): array {
		$fields = array( 'total', 'shipping', 'shipping_tax', 'cart_tax' );
		$old    = array();

		foreach ( $fields as $f ) {
			if ( ! isset( $new[ $f ] ) || ! is_int( $new[ $f ] ) ) {
				throw new InvalidArgumentException( "New amounts need an integer {$f}" );
			}
			$old[ $f ] = $snapshot->total( $f );
		}

		$delta = $new['total'] - $old['total'];

		return array(
			'kind'     => self::kind( $delta ),
			'delta'    => $delta,
			'old'      => $old,
			'new'      => array_intersect_key( $new, array_flip( $fields ) ),
			'currency' => $snapshot->currency(),
		);
	}

	public static function kind( int $delta ): string {
		if ( 0 === $delta ) {
			return self::NONE;
		}

		if ( abs( $delta ) <= self::NOISE_FLOOR_MINOR ) {
			return self::ROUNDING;
		}

		return $delta > 0 ? self::UP : self::DOWN;
	}

	/** Renewals in a year for a billing schedule, as a fraction numerator/denominator. */
	public static function renewals_per_year( string $period, int $interval ): array {
		if ( $interval < 1 ) {
			throw new InvalidArgumentException( 'Billing interval must be 1 or more' );
		}

		$per = array(
			'day'   => 365,
			'week'  => 52,
			'month' => 12,
			'year'  => 1,
		);

		if ( ! isset( $per[ $period ] ) ) {
			throw new InvalidArgumentException( "Unknown billing period: {$period}" );
		}

		return array( $per[ $period ], $interval );
	}

	/** A per-renewal delta over a year, rounded half away from zero to a minor unit. */
	public static function annualise( int $delta, string $period, int $interval ): int {
		[ $num, $den ] = self::renewals_per_year( $period, $interval );
		$x             = $delta * $num;

		return intdiv( $x + ( $x >= 0 ? intdiv( $den, 2 ) : -intdiv( $den, 2 ) ), $den );
	}

	/**
	 * The Overview headline, per currency, from a window of renewals.
	 *
	 * @param list<array{currency:string, delta:int, period:string, interval:int}> $items One per renewal in the window.
	 * @return array<string, array{renewals:int, up:int, down:int, rounding:int, more:int, less:int, annual_more:int, annual_less:int}>
	 */
	public static function headline( array $items ): array {
		$out = array();

		foreach ( $items as $i ) {
			$c = strtoupper( (string) $i['currency'] );

			if ( ! isset( $out[ $c ] ) ) {
				$out[ $c ] = array(
					'renewals'    => 0,
					'up'          => 0,
					'down'        => 0,
					'rounding'    => 0,
					'more'        => 0,
					'less'        => 0,
					'annual_more' => 0,
					'annual_less' => 0,
				);
			}

			$row = &$out[ $c ];
			++$row['renewals'];

			switch ( self::kind( (int) $i['delta'] ) ) {
				case self::UP:
					++$row['up'];
					$row['more']        += $i['delta'];
					$row['annual_more'] += self::annualise( $i['delta'], $i['period'], (int) $i['interval'] );
					break;
				case self::DOWN:
					++$row['down'];
					$row['less']        += -$i['delta'];
					$row['annual_less'] += -self::annualise( $i['delta'], $i['period'], (int) $i['interval'] );
					break;
				case self::ROUNDING:
					++$row['rounding'];
					break;
			}

			unset( $row );
		}

		ksort( $out );

		return $out;
	}
}
