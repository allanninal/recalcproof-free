<?php
/**
 * Plan 3.6: what each renewal due in the next W days would charge, cached.
 *
 * The same runner as a scan, not recorded: a preview is looked at, a scan is
 * kept. Cached for 15 minutes (Driftproof's scan transient), keyed on the
 * window and on everything that changes the answer the merchant controls
 * here (mode and settings), so changing a cap shows its effect at once.
 * Rates changed in WooCommerce settings show after the cache expires or on
 * a fresh run.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Preview {

	/** Bumped by invalidate(); part of the cache key. */
	public const GENERATION_OPTION = 'recalcproof_preview_generation';

	public const TTL          = 15 * MINUTE_IN_SECONDS;
	public const DEFAULT_DAYS = 7;

	/**
	 * @return array{generated_at:int, window_days:int, rows:list<array>, headline:array, statuses:array<string,int>,
	 *               unread:array<int,string>, cached:bool}
	 */
	public static function get( int $days = self::DEFAULT_DAYS, bool $fresh = false ): array {
		$days = max( 1, min( Recalcproof_Scan_Runner::MAX_DAYS, $days ) );
		$key  = self::key( $days );

		if ( ! $fresh ) {
			$hit = get_transient( $key );

			if ( is_array( $hit ) ) {
				return array( 'cached' => true ) + $hit;
			}
		}

		$r   = Recalcproof_Scan_Runner::scan( $days, false );
		$out = array(
			'generated_at' => (int) $r['checked_at'],
			'window_days'  => $days,
			'rows'         => array_map( array( __CLASS__, 'with_price' ), $r['plans'] ),
			'headline'     => $r['headline'],
			'statuses'     => $r['statuses'],
			'unread'       => $r['unread'],
		);

		set_transient( $key, $out, self::TTL );

		return array( 'cached' => false ) + $out;
	}

	/**
	 * A row with what its renewal will meet about a price rise (1.1), or
	 * price null: nothing rose, or it could not be read. The free edition says
	 * the rise and by when the customer has to be told; it sends and holds nothing.
	 */
	public static function with_price( array $row ): array {
		$row['price'] = null;

		try {
			$sub = wcs_get_subscription( (int) $row['subscription_id'] );

			if ( ! $sub ) {
				return $row;
			}

			if ( class_exists( 'Recalcproof_Price_Hold' ) ) {
				$row['price'] = Recalcproof_Price_Hold::project( $sub, time() );
			} else {
				$next         = $sub->get_date( 'next_payment' );
				$rise         = $next ? Recalcproof_Price_Reader::rise( $sub, (int) strtotime( $next . ' UTC' ) ) : null;
				$row['price'] = $rise ? array( 'action' => 'tell' ) + $rise : null;
			}
		} catch ( Throwable $e ) {
			unset( $e ); // The renewal's own row still shows.
		}

		return $row;
	}

	public static function key( int $days ): string {
		// The edition is part of the key: a lapsed licence prices differently.
		return 'recalcproof_preview_' . $days . '_' . substr( md5( (string) wp_json_encode( array( recalcproof_can_use_paid(), get_option( Recalcproof_Environment_Reader::MODE_OPTION ), get_option( Recalcproof_Environment_Reader::SETTINGS_OPTION ), (int) get_option( self::GENERATION_OPTION, 0 ) ) ) ), 0, 8 );
	}

	/**
	 * Start the cache afresh after a change the options do not show: a pin,
	 * a policy or an approval on one subscription. The old entries expire
	 * on their own.
	 */
	public static function invalidate(): void {
		update_option( self::GENERATION_OPTION, (int) get_option( self::GENERATION_OPTION, 0 ) + 1, false );
	}
}
