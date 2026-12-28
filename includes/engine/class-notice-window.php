<?php
/**
 * When a customer notice of a higher renewal has to go out, by the customer's
 * state (price-change plan, research/specs/recalcproof-price-change-plan.md).
 *
 * Six US states ask for a notice before a subscriber's renewal costs more
 * (RULES, read 2026-11-22; research/recalcproof-1.1-phase-0/statutes-2026-11-22.md):
 *
 * - California, B&P 17602(g)(2): no less than 7 and no more than 30 days
 *   before the fee change, a change the customer agreed to included.
 * - New York, GBL 527-a(1)(g): at least five business days and no more than
 *   thirty days before the change.
 * - Minnesota, Virginia, Colorado and Connecticut: before a material change
 *   takes effect, with no minimum. Read as a price rise, and held to a day
 *   before the renewal, since the daily job runs once a day (1.1).
 *
 * Read cautiously. California's 7 days are 7 x 24 hours before the renewal.
 * New York's five business days are five whole business days between the day
 * the notice is sent and the day of the renewal, both excluded, in New York's
 * own time, with every New York public holiday (General Construction Law 24)
 * and the weekday it is observed on counted as a day off.
 *
 * Every other customer keeps 1.0.0's rule: the store's own lead time and no
 * other limit. A subscription with a billing and a shipping address in
 * different states takes the stricter of the two.
 *
 * Pure: every moment is a Unix timestamp passed in, never read from a clock.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Notice_Window {

	public const CA = 'us-ca';
	public const NY = 'us-ny';
	public const MN = 'us-mn';
	public const VA = 'us-va';
	public const CO = 'us-co';
	public const CT = 'us-ct';

	/** A window with a floor in days and a ceiling. */
	private const WINDOW = 'window';
	/** A floor in New York business days and a ceiling. */
	private const BUSINESS = 'business';
	/** Before the change, no minimum: a day before the renewal. */
	private const BEFORE = 'before';

	/**
	 * The rule table. A row is never renamed once shipped: the id is in the log.
	 *
	 * @var array<string,array{state:string,name:string,cite:string,kind:string,read:string}>
	 */
	public const RULES = array(
		self::CA => array(
			'state' => 'CA',
			'name'  => 'California',
			'cite'  => 'Cal. Bus. & Prof. Code 17602(g)(2)',
			'kind'  => self::WINDOW,
			'read'  => 'V2, 2026-11-22',
		),
		self::NY => array(
			'state' => 'NY',
			'name'  => 'New York',
			'cite'  => 'N.Y. Gen. Bus. Law 527-a(1)(g)',
			'kind'  => self::BUSINESS,
			'read'  => 'V2, 2026-11-22',
		),
		self::MN => array(
			'state' => 'MN',
			'name'  => 'Minnesota',
			'cite'  => 'Minn. Stat. 325G.57 subd. 3',
			'kind'  => self::BEFORE,
			'read'  => 'V1, 2026-11-22',
		),
		self::VA => array(
			'state' => 'VA',
			'name'  => 'Virginia',
			'cite'  => 'Va. Code 59.1-207.46(C)',
			'kind'  => self::BEFORE,
			'read'  => 'V1, 2026-11-22',
		),
		self::CO => array(
			'state' => 'CO',
			'name'  => 'Colorado',
			'cite'  => 'Colo. Rev. Stat. 6-1-732(3)',
			'kind'  => self::BEFORE,
			'read'  => 'V2, 2026-11-22',
		),
		self::CT => array(
			'state' => 'CT',
			'name'  => 'Connecticut',
			'cite'  => 'Conn. Gen. Stat. 42-158ff(b)(1)(D)',
			'kind'  => self::BEFORE,
			'read'  => 'V1, 2026-11-22',
		),
	);

	public const DAY               = 86400;
	public const CEILING_DAYS      = 30;
	public const CA_FLOOR_DAYS     = 7;
	public const NY_BUSINESS_DAYS  = 5;
	public const BEFORE_FLOOR_DAYS = 1;

	/** The furthest ahead any rule can ask the daily job to look. */
	public const HORIZON_DAYS = self::CEILING_DAYS;

	private const NY_ZONE = 'America/New_York';

	/**
	 * The state rules that apply to a subscription's addresses.
	 *
	 * @param list<array{0:string,1:string}> $places Country and state codes, e.g. array( 'US', 'CA' ).
	 * @return list<string> Rule ids, sorted, without duplicates.
	 */
	public static function rules( array $places ): array {
		$out = array();

		foreach ( $places as $place ) {
			if ( 'US' !== strtoupper( trim( (string) ( $place[0] ?? '' ) ) ) ) {
				continue;
			}

			$state = strtoupper( trim( (string) ( $place[1] ?? '' ) ) );

			foreach ( self::RULES as $id => $rule ) {
				if ( $rule['state'] === $state ) {
					$out[] = $id;
				}
			}
		}

		$out = array_values( array_unique( $out ) );
		sort( $out );

		return $out;
	}

	/** The last moment a notice can be sent and still count, or null when no rule sets one. */
	public static function latest( array $rules, int $renewal ): ?int {
		$out = null;

		foreach ( $rules as $id ) {
			$one = self::latest_for( (string) $id, $renewal );
			$out = null === $one ? $out : ( null === $out ? $one : min( $out, $one ) );
		}

		return $out;
	}

	private static function latest_for( string $id, int $renewal ): ?int {
		switch ( self::RULES[ $id ]['kind'] ?? '' ) {
			case self::WINDOW:
				return $renewal - self::CA_FLOOR_DAYS * self::DAY;
			case self::BUSINESS:
				return self::ny_latest( $renewal );
			case self::BEFORE:
				return $renewal - self::BEFORE_FLOOR_DAYS * self::DAY;
		}

		return null;
	}

	/**
	 * Why a notice at this moment is too late, in plain English for the log
	 * and the CLI (the admin layer translates its own copy).
	 */
	public static function too_late_why( array $rules, int $renewal ): string {
		$strictest = '';
		$latest    = PHP_INT_MAX;

		foreach ( $rules as $id ) {
			$one = self::latest_for( (string) $id, $renewal );

			if ( null !== $one && $one < $latest ) {
				$latest    = $one;
				$strictest = (string) $id;
			}
		}

		switch ( self::RULES[ $strictest ]['kind'] ?? '' ) {
			case self::WINDOW:
				return self::RULES[ $strictest ]['name'] . ' needs the notice ' . self::CA_FLOOR_DAYS . ' days before the renewal';
			case self::BUSINESS:
				return self::RULES[ $strictest ]['name'] . ' needs the notice five business days before the renewal';
			case self::BEFORE:
				return self::RULES[ $strictest ]['name'] . ' needs the notice before the change; Recalcproof sends it at least a day before the renewal';
		}

		return '';
	}

	/** The first moment a notice may be sent, or null when no rule sets one. */
	public static function earliest( array $rules, int $renewal ): ?int {
		foreach ( $rules as $id ) {
			if ( in_array( self::RULES[ $id ]['kind'] ?? '', array( self::WINDOW, self::BUSINESS ), true ) ) {
				return $renewal - self::CEILING_DAYS * self::DAY;
			}
		}

		return null;
	}

	/** Whether a notice sent at $sent counts for the renewal at $renewal. */
	public static function is_timely( array $rules, int $sent, int $renewal ): bool {
		$latest   = self::latest( $rules, $renewal );
		$earliest = self::earliest( $rules, $renewal );

		return ( null === $latest || $sent <= $latest ) && ( null === $earliest || $sent >= $earliest );
	}

	/**
	 * From when the daily job should send. Without a rule, the store's own lead
	 * ($notice_days before the renewal), exactly as 1.0.0. With one, a day
	 * before its last moment if that is earlier, since the job runs once a day
	 * at a fixed hour; and never before its first moment.
	 */
	public static function send_from( array $rules, int $renewal, int $notice_days ): int {
		$own    = $renewal - $notice_days * self::DAY;
		$latest = self::latest( $rules, $renewal );

		if ( null === $latest ) {
			return $own;
		}

		$earliest = self::earliest( $rules, $renewal );
		$from     = min( $own, $latest - self::DAY );

		return null === $earliest ? $from : max( $earliest, $from );
	}

	/**
	 * New York: the end of the last day that leaves five whole business days
	 * before the renewal day, in New York time.
	 */
	private static function ny_latest( int $renewal ): int {
		$zone = new DateTimeZone( self::NY_ZONE );
		$day  = ( new DateTimeImmutable( '@' . $renewal ) )->setTimezone( $zone )->setTime( 0, 0 );
		$left = self::NY_BUSINESS_DAYS;

		while ( $left > 0 ) {
			$day = $day->modify( '-1 day' );

			if ( self::ny_business_day( $day ) ) {
				--$left;
			}
		}

		// $day is the fifth business day back; the notice has to go out before it starts.
		return $day->getTimestamp() - 1;
	}

	public static function ny_business_day( DateTimeImmutable $day ): bool {
		return (int) $day->format( 'N' ) < 6 && ! in_array( $day->format( 'Y-m-d' ), self::ny_holidays( (int) $day->format( 'Y' ) ), true );
	}

	/**
	 * New York's public holidays for a year (General Construction Law 24), each
	 * fixed-date one with the weekday it is observed on when it falls at a
	 * weekend, the next year's New Year's Day included (observed on 31 December).
	 *
	 * @return list<string> Dates as Y-m-d.
	 */
	public static function ny_holidays( int $year ): array {
		$zone  = new DateTimeZone( self::NY_ZONE );
		$on    = static fn( string $spec ) => ( new DateTimeImmutable( $spec, $zone ) )->format( 'Y-m-d' );
		$fixed = array( "{$year}-01-01", "{$year}-02-12", "{$year}-06-19", "{$year}-07-04", "{$year}-11-11", "{$year}-12-25", ( $year + 1 ) . '-01-01' );
		$out   = array(
			$on( "third monday of january {$year}" ),
			$on( "third monday of february {$year}" ),
			$on( "last monday of may {$year}" ),
			$on( "first monday of september {$year}" ),
			$on( "second monday of october {$year}" ),
			// Election Day: the Tuesday after the first Monday in November.
			( new DateTimeImmutable( "first monday of november {$year}", $zone ) )->modify( '+1 day' )->format( 'Y-m-d' ),
			$on( "fourth thursday of november {$year}" ),
		);

		foreach ( $fixed as $date ) {
			$d     = new DateTimeImmutable( $date, $zone );
			$out[] = $date;
			$dow   = (int) $d->format( 'N' );

			if ( 6 === $dow ) {
				$out[] = $d->modify( '-1 day' )->format( 'Y-m-d' );
			} elseif ( 7 === $dow ) {
				$out[] = $d->modify( '+1 day' )->format( 'Y-m-d' );
			}
		}

		$out = array_values( array_unique( $out ) );
		sort( $out );

		return $out;
	}
}
