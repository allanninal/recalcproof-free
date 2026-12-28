<?php
/**
 * The renewal log (plan 3.7): one row per renewal Recalcproof changed, would
 * have changed, or chose not to, and why.
 *
 * Skips and parks are rows too. A log that only records successes cannot be
 * used to reconstruct anything (Driftproof's repair log says the same). The
 * one exception is "recalculated and nothing moved", which happens to most
 * renewals on most days: that is a counter on the day's run row, not a row.
 *
 * Outside the paid code on purpose: a store whose trial ended can still read
 * what Recalcproof did to its renewals (plan 3.1).
 *
 * Every time is GMT. Every amount is in minor units with its currency beside it.
 */

defined( 'ABSPATH' ) || exit;

/*
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- this class is the gateway for the plugin's own log table.
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- the log is written on every renewal and read on demand.
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only table names built from $wpdb->prefix are interpolated.
 * phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- as above.
 */

final class Recalcproof_Log {

	/** Where the row came from (plan 3.7, plus admin for a setting changed on screen). */
	public const CONTEXTS = array( 'scheduled', 'admin_process', 'cli', 'preview', 'admin_recalc', 'admin' );

	/** The log's words for a decision kind; "event" is a merchant action such as going Live. */
	// Keyed by the Recalcproof_Decision kinds, written out because this class
	// also loads for the locked screen, where the engine does not.
	public const DECISIONS = array(
		'applied' => 'applied',
		'preview' => 'preview',
		'skip'    => 'skipped',
		'park'    => 'parked',
		'error'   => 'error',
		'event'   => 'event',
	);

	/** Option holding the S1 alerts the admin screen shows until dismissed. */
	public const ALERTS_OPTION = 'recalcproof_alerts';

	private const ALERTS_KEPT = 20;

	/**
	 * @param array $row Column => value. context and decision are required;
	 *                   decision is a Recalcproof_Decision kind or 'event'.
	 * @return int The row id.
	 */
	public static function write( array $row, ?int $now = null ): int {
		global $wpdb;

		$row = self::normalise( $row, $now );

		if ( false === $wpdb->insert( Recalcproof_Scan_Store::table( 'log' ), $row ) ) {
			throw new RuntimeException( 'Recalcproof could not write its log: ' . $wpdb->last_error );
		}

		return (int) $wpdb->insert_id;
	}

	/** Rewrite a row written earlier, such as the placeholder taken before an apply. */
	public static function update( int $id, array $row ): void {
		global $wpdb;

		$row = self::normalise( $row, null );
		unset( $row['logged_at'] );

		if ( false === $wpdb->update( Recalcproof_Scan_Store::table( 'log' ), $row, array( 'id' => $id ) ) ) {
			throw new RuntimeException( 'Recalcproof could not update its log: ' . $wpdb->last_error );
		}
	}

	/**
	 * A log row for a plan: its decision, its numbers when it has any, and the
	 * decision's detail as evidence.
	 *
	 * @param array $extra Columns that override or add to the plan's (renewal_order_id, actor, run_id...).
	 */
	public static function row_for( Recalcproof_Plan $plan, string $context, array $extra = array() ): array {
		$a = $plan->to_array();

		[ $method_id, $instance_id ] = '' === $a['method'] ? array( '', null ) : array_pad( explode( ':', $a['method'], 2 ), 2, null );

		return $extra + array(
			'context'          => $context,
			'subscription_id'  => $a['subscription_id'],
			'next_payment_gmt' => '' === $a['next_payment'] ? null : $a['next_payment'],
			'decision'         => $a['decision'],
			'reason_code'      => $a['reason'],
			'old_shipping'     => $a['old_shipping'],
			'new_shipping'     => $a['new_shipping'],
			'old_tax'          => $a['old_tax'],
			'new_tax'          => $a['new_tax'],
			'old_total'        => $a['old_total'],
			'new_total'        => $a['new_total'],
			'currency'         => $a['currency'],
			'method_id'        => (string) $method_id,
			'instance_id'      => null === $instance_id ? null : (int) $instance_id,
			'plan_hash'        => $a['plan_hash'],
			'evidence'         => array(
				'detail'     => $a['detail'],
				'tier'       => $a['tier'],
				'status'     => $a['status'],
				'drift_kind' => $a['drift_kind'],
			),
		);
	}

	/**
	 * Rows, newest first.
	 *
	 * @param array{since?:string, decision?:string, subscription_id?:int, renewal_order_id?:int} $filter
	 *        since is a GMT 'Y-m-d' or 'Y-m-d H:i:s'; decision is a log word (applied, skipped...).
	 */
	public static function rows( array $filter = array(), int $limit = 100 ): array {
		global $wpdb;

		$where = array( '1=1' );
		$args  = array();

		if ( ! empty( $filter['since'] ) ) {
			$where[] = 'logged_at >= %s';
			$args[]  = (string) $filter['since'];
		}

		if ( ! empty( $filter['decision'] ) ) {
			$where[] = 'decision = %s';
			$args[]  = (string) $filter['decision'];
		}

		foreach ( array( 'subscription_id', 'renewal_order_id' ) as $col ) {
			if ( ! empty( $filter[ $col ] ) ) {
				$where[] = "{$col} = %d";
				$args[]  = (int) $filter[ $col ];
			}
		}

		$args[] = max( 1, $limit );
		// The WHERE clause is built only from the fixed fragments above; every value is a placeholder.
		$sql  = 'SELECT * FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d';
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( Recalcproof_Scan_Store::table( 'log' ) ), $args ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is fixed fragments and placeholders, see above.

		foreach ( $rows as &$r ) {
			$r['evidence'] = json_decode( (string) $r['evidence'], true ) ?: array();
		}

		return $rows;
	}

	/**
	 * What renewals applied today have already added, for the daily cap
	 * (plan 3.5). Increases only, in one currency, today in GMT.
	 */
	public static function increase_today( string $currency, ?int $now = null ): int {
		global $wpdb;

		$day = gmdate( 'Y-m-d 00:00:00', $now ?? time() );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(new_total - old_total), 0) FROM %i WHERE decision = 'applied' AND currency = %s AND logged_at >= %s AND new_total > old_total",
				Recalcproof_Scan_Store::table( 'log' ),
				$currency,
				$day
			)
		);
	}

	/**
	 * Count an outcome on today's run row (kind "day"), for the outcomes that
	 * get no log row of their own: no change, zero total, already applied.
	 */
	public static function count( string $key, ?int $now = null ): void {
		global $wpdb;

		$runs = Recalcproof_Scan_Store::table( 'runs' );
		$day  = gmdate( 'Y-m-d 00:00:00', $now ?? time() );
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT id, counts FROM {$runs} WHERE kind = 'day' AND started_at = %s", $day ), ARRAY_A );

		if ( ! $row ) {
			$wpdb->insert(
				$runs,
				array(
					'started_at'     => $day,
					'kind'           => 'day',
					'counts'         => wp_json_encode( array( $key => 1 ) ),
					'plugin_version' => defined( 'RECALCPROOF_VERSION' ) ? RECALCPROOF_VERSION : '',
					'engine_version' => Recalcproof_Scan_Store::ENGINE_VERSION,
				)
			);

			return;
		}

		$counts         = json_decode( (string) $row['counts'], true ) ?: array();
		$counts[ $key ] = (int) ( $counts[ $key ] ?? 0 ) + 1;
		$wpdb->update( $runs, array( 'counts' => wp_json_encode( $counts ) ), array( 'id' => (int) $row['id'] ) );
	}

	/** @return array<string,int> Today's counters. */
	public static function day_counts( ?int $now = null ): array {
		global $wpdb;

		$day = gmdate( 'Y-m-d 00:00:00', $now ?? time() );
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT counts FROM %i WHERE kind = 'day' AND started_at = %s", Recalcproof_Scan_Store::table( 'runs' ), $day ) );

		return array_map( 'intval', json_decode( (string) $raw, true ) ?: array() );
	}

	/**
	 * An S1 problem a merchant must see on screen: a renewal that may be
	 * changed in a way nobody planned. Kept in an option, newest last, until
	 * the admin dismisses it (Phase 6). Never sent by mail alone.
	 */
	public static function alert( array $alert ): void {
		$alerts   = (array) get_option( self::ALERTS_OPTION, array() );
		$alerts[] = $alert + array( 'at' => gmdate( 'Y-m-d H:i:s' ) );
		update_option( self::ALERTS_OPTION, array_slice( $alerts, -self::ALERTS_KEPT ), false );
	}

	private static function normalise( array $row, ?int $now ): array {
		$context  = (string) ( $row['context'] ?? '' );
		$decision = (string) ( $row['decision'] ?? '' );

		if ( ! in_array( $context, self::CONTEXTS, true ) ) {
			throw new InvalidArgumentException( "Unknown log context: {$context}" );
		}

		if ( ! isset( self::DECISIONS[ $decision ] ) ) {
			throw new InvalidArgumentException( "Unknown log decision: {$decision}" );
		}

		$row['decision']  = self::DECISIONS[ $decision ];
		$row['logged_at'] = $row['logged_at'] ?? gmdate( 'Y-m-d H:i:s', $now ?? time() );

		if ( isset( $row['evidence'] ) && ! is_string( $row['evidence'] ) ) {
			$row['evidence'] = wp_json_encode( $row['evidence'] );
		}

		$cols = array( 'logged_at', 'context', 'run_id', 'subscription_id', 'renewal_order_id', 'next_payment_gmt', 'decision', 'reason_code', 'old_shipping', 'new_shipping', 'old_tax', 'new_tax', 'old_total', 'new_total', 'currency', 'method_id', 'instance_id', 'plan_hash', 'actor', 'notice_id', 'evidence' );

		return array_intersect_key( $row, array_flip( $cols ) );
	}

	/**
	 * New York pro-rata refunds the paid edition logged and the merchant has
	 * not marked done, newest first. Here, not in premium/, so a store whose
	 * licence lapsed still sees what it owes.
	 */
	public static function refunds_due(): array {
		$rows = self::rows( array(), 5000 );
		$done = array();

		foreach ( $rows as $r ) {
			if ( 'price.refund_marked' === $r['reason_code'] ) {
				$done[] = (int) ( $r['evidence']['detail']['refund_log_id'] ?? 0 );
			}
		}

		return array_values( array_filter( $rows, static fn( $r ) => 'price.refund_due' === $r['reason_code'] && ! in_array( (int) $r['id'], $done, true ) ) );
	}

	/** The merchant's own note that a refund is done: a log row, nothing else. */
	public static function mark_refunded( int $log_id, string $actor ): bool {
		$due = current( array_filter( self::refunds_due(), static fn( $r ) => (int) $r['id'] === $log_id ) );

		if ( ! $due ) {
			return false;
		}

		self::write(
			array(
				'context'          => 0 === strpos( $actor, 'user:' ) ? 'admin' : 'cli',
				'actor'            => $actor,
				'decision'         => 'event',
				'reason_code'      => 'price.refund_marked',
				'subscription_id'  => (int) $due['subscription_id'],
				'renewal_order_id' => (int) $due['renewal_order_id'],
				'evidence'         => array( 'detail' => array( 'refund_log_id' => $log_id ) ),
			)
		);

		return true;
	}
}
