<?php
/**
 * Which renewals are due, priced one by one, then checked and (for a scan)
 * recorded.
 *
 * The renewals come from Action Scheduler, not from the subscriptions table:
 * a pending `woocommerce_scheduled_subscription_payment` action is the renewal
 * that will actually fire, so a subscription with a next payment date and no
 * action (a broken schedule) is not previewed as if it would charge. Read in
 * pages, oldest first.
 *
 * Shared by the CLI, the preview and (Phase 4) the daily scan job, so they
 * cannot report different things about the same store. The cart runtime is
 * torn down at the end of every run whatever happens: a scan inside a queue
 * run must leave nothing behind for the next action.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Scan_Runner {

	public const HOOK     = 'woocommerce_scheduled_subscription_payment';
	public const PAGE     = 200;
	public const MAX_DAYS = 60;

	/** How far ahead "Run a check now" and the paid daily scan look. */
	public const SCAN_DAYS = 30;

	/**
	 * Pending renewal actions in the window, earliest first.
	 *
	 * @return array<int,int> subscription id => scheduled unix time
	 */
	public static function due( int $days, int $now ): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array();
		}

		$days   = max( 1, min( self::MAX_DAYS, $days ) );
		$until  = new DateTime( '@' . ( $now + $days * DAY_IN_SECONDS ) );
		$out    = array();
		$offset = 0;

		do {
			$actions = as_get_scheduled_actions(
				array(
					'hook'         => self::HOOK,
					'status'       => ActionScheduler_Store::STATUS_PENDING,
					'date'         => $until,
					'date_compare' => '<=',
					'per_page'     => self::PAGE,
					'offset'       => $offset,
					'orderby'      => 'date',
					'order'        => 'ASC',
				),
				OBJECT
			);

			foreach ( $actions as $action ) {
				/** @var ActionScheduler_Action $action */
				$args = $action->get_args();
				$id   = (int) ( $args['subscription_id'] ?? 0 );
				$date = $action->get_schedule() ? $action->get_schedule()->get_date() : null;

				if ( $id > 0 && ! isset( $out[ $id ] ) ) {
					$out[ $id ] = $date ? $date->getTimestamp() : 0;
				}
			}

			$offset += self::PAGE;
			$fetched = count( $actions );
		} while ( self::PAGE === $fetched );

		return $out;
	}

	/**
	 * The engine's Plan for every renewal due in the window.
	 *
	 * @return array{plans:array<int,Recalcproof_Plan>, unread:array<int,string>} unread: subscription id => why
	 *         it could not be read at all (deleted, or the read itself threw). Kept apart from the plans
	 *         because without a snapshot there is nothing to plan, but never dropped: it is coverage.
	 */
	public static function plans( int $days, int $now ): array {
		// About 24 ms a renewal (slow-scale, 2026-11-18): a store with a
		// thousand due is past a 30-second limit, and "Run a check now" and
		// "Price again now" run in the admin's own request.
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 300 );
		}

		$env      = Recalcproof_Environment_Reader::environment();
		$settings = Recalcproof_Environment_Reader::settings();
		$plans    = array();
		$unread   = array();

		try {
			foreach ( array_keys( self::due( $days, $now ) ) as $id ) {
				try {
					$sub = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( $id ) : false;

					if ( ! $sub ) {
						$unread[ $id ] = 'not found';
						continue;
					}

					// What the renewal will meet on the day: an approval the merchant
					// gave, and a notice already sent. Without them a preview shows an
					// approved renewal as still over its limit.
					$quote = class_exists( 'Recalcproof_Notices' ) ? Recalcproof_Notices::quote_for( $sub ) : null;
					$plan  = Recalcproof_Recalculator::plan(
						$sub,
						$env,
						$settings,
						array(
							'quote'         => $quote ? $quote['new_total'] : null,
							'approval_hash' => class_exists( 'Recalcproof_Subscription_Meta' ) ? Recalcproof_Subscription_Meta::approval_hash( $sub ) : '',
						)
					);

					if ( $plan ) {
						$plans[] = $plan;
					} else {
						$unread[ $id ] = 'no next payment';
					}
				} catch ( Throwable $e ) {
					$unread[ $id ] = substr( $e->getMessage(), 0, 200 );
				}
			}
		} finally {
			Recalcproof_Runtime::teardown();
		}

		return array(
			'plans'  => $plans,
			'unread' => $unread,
		);
	}

	/**
	 * Price, check and, when asked, record.
	 *
	 * @return array Recalcproof_Scanner::run() output plus `unread`, `plans` (arrays) and `run_id` (0 unless recorded).
	 */
	public static function scan( int $days, bool $record = true, ?int $now = null ): array {
		$started = $now ?? time();
		$got     = self::plans( $days, $started );
		$context = new Recalcproof_Scan_Context( $got['plans'], max( 1, min( self::MAX_DAYS, $days ) ), $started );
		$result  = ( new Recalcproof_Scanner( Recalcproof_Check_Registry::with_defaults() ) )->run( $context );

		$result['unread'] = $got['unread'];
		$result['plans']  = array_map( static fn( Recalcproof_Plan $p ) => $p->to_array(), $got['plans'] );
		$result['run_id'] = $record ? Recalcproof_Scan_Store::record( $result, $started, time() ) : 0;

		return $result;
	}
}
