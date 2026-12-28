<?php
/**
 * Recalcproof's five tables (plan 3.7): runs, findings, log, quotes, notices.
 *
 * Runs and findings are a scan's history: "we looked on Monday and nothing had
 * drifted" is a fact worth keeping, and "new since the last scan" is a query
 * over it. The log is the record of what happened at each renewal (written by
 * the apply step, Phase 4) and outlives the findings. Quotes back the customer
 * notices (Phase 5). Notices is the record of every price-change notice
 * (1.1): what the customer was told, when, and the email's text. All five are
 * created here so a store's schema is whole from the first activation.
 *
 * Every time is GMT. Every amount is in minor units with its currency beside it.
 */

defined( 'ABSPATH' ) || exit;

/*
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- this class IS the table gateway for the plugin's own tables; WordPress has no API for them.
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- scan history is read once per screen and changes on every scan.
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange -- migrate() and drop() are the schema owner.
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only table names built from $wpdb->prefix are interpolated; every value goes through prepare().
 * phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- as above.
 */

final class Recalcproof_Scan_Store {

	/** Bumped whenever the schema changes. 2: quotes.new_shipping (Phase 5). 3: notices (1.1). */
	public const DB_VERSION = '3';

	/** Bumped when the engine's arithmetic or decisions change, so old runs can be told apart. */
	public const ENGINE_VERSION = '1';

	private const VERSION_OPTION = 'recalcproof_db_version';

	public const RUN_DAYS       = 90;
	public const RUNS_KEPT      = 12;
	public const QUOTE_DAYS     = 90;
	public const LOG_MONTHS_OPT = 'recalcproof_log_months';
	public const LOG_MONTHS     = 24;

	public const TABLES = array( 'runs', 'findings', 'log', 'quotes', 'notices' );

	public static function table( string $name ): string {
		global $wpdb;

		if ( ! in_array( $name, self::TABLES, true ) ) {
			throw new InvalidArgumentException( "Unknown table: {$name}" );
		}

		return $wpdb->prefix . 'recalcproof_' . $name;
	}

	/** Create or migrate. Gated on the version option, so it is one option read per load. */
	public static function migrate(): void {
		if ( self::DB_VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}

		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$c = $wpdb->get_charset_collate();

		dbDelta(
			'CREATE TABLE ' . self::table( 'runs' ) . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				started_at DATETIME NOT NULL,
				finished_at DATETIME NULL,
				kind VARCHAR(16) NOT NULL DEFAULT 'scan',
				window_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				counts LONGTEXT NULL,
				headline LONGTEXT NULL,
				plugin_version VARCHAR(20) NOT NULL DEFAULT '',
				engine_version VARCHAR(20) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY kind_started (kind, started_at)
			) {$c};"
		);

		// (run_id, fingerprint) unique: a run written twice cannot double up.
		dbDelta(
			'CREATE TABLE ' . self::table( 'findings' ) . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				run_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				fingerprint CHAR(16) NOT NULL DEFAULT '',
				check_id VARCHAR(64) NOT NULL DEFAULT '',
				severity VARCHAR(4) NOT NULL DEFAULT '',
				summary TEXT NULL,
				subscription_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				money_minor BIGINT NOT NULL DEFAULT 0,
				annual_minor BIGINT NOT NULL DEFAULT 0,
				currency VARCHAR(8) NOT NULL DEFAULT '',
				evidence LONGTEXT NULL,
				first_seen DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY run_fingerprint (run_id, fingerprint),
				KEY fingerprint (fingerprint),
				KEY subscription (subscription_id)
			) {$c};"
		);

		// One row per renewal Recalcproof acted on or chose not to. "No drift"
		// is counted on the run, not logged (plan 3.7).
		dbDelta(
			'CREATE TABLE ' . self::table( 'log' ) . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				logged_at DATETIME NOT NULL,
				context VARCHAR(16) NOT NULL DEFAULT '',
				run_id BIGINT UNSIGNED NULL,
				subscription_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				renewal_order_id BIGINT UNSIGNED NULL,
				next_payment_gmt DATETIME NULL,
				decision VARCHAR(16) NOT NULL DEFAULT '',
				reason_code VARCHAR(48) NOT NULL DEFAULT '',
				old_shipping BIGINT NULL,
				new_shipping BIGINT NULL,
				old_tax BIGINT NULL,
				new_tax BIGINT NULL,
				old_total BIGINT NULL,
				new_total BIGINT NULL,
				currency VARCHAR(8) NOT NULL DEFAULT '',
				method_id VARCHAR(64) NOT NULL DEFAULT '',
				instance_id BIGINT UNSIGNED NULL,
				plan_hash CHAR(32) NOT NULL DEFAULT '',
				actor VARCHAR(64) NOT NULL DEFAULT '',
				notice_id BIGINT UNSIGNED NULL,
				evidence LONGTEXT NULL,
				PRIMARY KEY  (id),
				KEY subscription_date (subscription_id, next_payment_gmt),
				KEY decision_reason (decision, reason_code),
				KEY logged (logged_at)
			) {$c};"
		);

		// One row per notice: the amount the customer was told, and the shipping
		// cost that produced it, so a renewal can be charged exactly that
		// (notice.capped_to_quote) when rates rise again after the notice.
		dbDelta(
			'CREATE TABLE ' . self::table( 'quotes' ) . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				subscription_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				next_payment_gmt DATETIME NOT NULL,
				quote_hash CHAR(32) NOT NULL DEFAULT '',
				old_total BIGINT NOT NULL DEFAULT 0,
				new_total BIGINT NOT NULL DEFAULT 0,
				new_shipping BIGINT NULL,
				currency VARCHAR(8) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				notice_sent_at DATETIME NULL,
				status VARCHAR(16) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY dedupe (subscription_id, next_payment_gmt, quote_hash)
			) {$c};"
		);

		// One row per price change a customer is told about, per renewal (1.1,
		// plan 3.7): the change hash is the new amounts, so a customer hears
		// once per change, and again only when a renewal was held and the next
		// one needs a notice of its own. body is the email's text, as sent.
		dbDelta(
			'CREATE TABLE ' . self::table( 'notices' ) . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				subscription_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				change_hash CHAR(32) NOT NULL DEFAULT '',
				kind VARCHAR(16) NOT NULL DEFAULT 'price',
				next_payment_gmt DATETIME NOT NULL,
				rules VARCHAR(64) NOT NULL DEFAULT '',
				old_total BIGINT NOT NULL DEFAULT 0,
				new_total BIGINT NOT NULL DEFAULT 0,
				currency VARCHAR(8) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				sent_at DATETIME NULL,
				status VARCHAR(16) NOT NULL DEFAULT '',
				why VARCHAR(191) NOT NULL DEFAULT '',
				body LONGTEXT NULL,
				evidence LONGTEXT NULL,
				consented_at DATETIME NULL,
				consent_ip VARCHAR(45) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY dedupe (subscription_id, change_hash, next_payment_gmt),
				KEY sent (sent_at)
			) {$c};"
		);

		update_option( self::VERSION_OPTION, self::DB_VERSION, true );
	}

	/** Uninstall: every table and the version option. The CSV export is the way out. */
	public static function drop(): void {
		global $wpdb;

		foreach ( self::TABLES as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $t ) ) );
		}

		delete_option( self::VERSION_OPTION );
	}

	/**
	 * Write a scanner result as a run and its findings. first_seen carries over
	 * from the last time the same fingerprint was seen, so a drift that has
	 * stood for three months says so.
	 *
	 * @param array $result Recalcproof_Scanner::run() output.
	 * @return int The run id.
	 */
	public static function record( array $result, int $started_at, int $finished_at, string $kind = 'scan' ): int {
		global $wpdb;

		$ok = $wpdb->insert(
			self::table( 'runs' ),
			array(
				'started_at'     => gmdate( 'Y-m-d H:i:s', $started_at ),
				'finished_at'    => gmdate( 'Y-m-d H:i:s', $finished_at ),
				'kind'           => $kind,
				'window_days'    => (int) $result['window_days'],
				'counts'         => wp_json_encode(
					array(
						'renewals'   => (int) $result['renewals'],
						'calculated' => (int) $result['calculated'],
						'findings'   => count( $result['findings'] ),
						'statuses'   => $result['statuses'],
						'ran'        => $result['ran'],
						'skipped'    => $result['skipped'],
						'failed'     => $result['failed'],
						'unread'     => $result['unread'] ?? array(),
					)
				),
				'headline'       => wp_json_encode( $result['headline'] ),
				'plugin_version' => defined( 'RECALCPROOF_VERSION' ) ? RECALCPROOF_VERSION : '',
				'engine_version' => self::ENGINE_VERSION,
			)
		);

		if ( ! $ok ) {
			throw new RuntimeException( 'Could not record the scan run: ' . $wpdb->last_error );
		}

		$run_id = (int) $wpdb->insert_id;
		$seen   = self::first_seen( array_map( static fn( Recalcproof_Finding $f ) => $f->fingerprint(), $result['findings'] ) );

		foreach ( $result['findings'] as $f ) {
			/** @var Recalcproof_Finding $f */
			$wpdb->insert(
				self::table( 'findings' ),
				array(
					'run_id'          => $run_id,
					'fingerprint'     => $f->fingerprint(),
					'check_id'        => $f->check_id,
					'severity'        => $f->severity,
					'summary'         => $f->summary,
					'subscription_id' => $f->subscription_id,
					'money_minor'     => $f->money_minor,
					'annual_minor'    => $f->annual_minor,
					'currency'        => $f->currency,
					'evidence'        => wp_json_encode( $f->evidence ),
					'first_seen'      => $seen[ $f->fingerprint() ] ?? gmdate( 'Y-m-d H:i:s', $started_at ),
				)
			);
		}

		return $run_id;
	}

	/** @return array<string,string> fingerprint => earliest first_seen */
	private static function first_seen( array $fingerprints ): array {
		global $wpdb;

		if ( array() === $fingerprints ) {
			return array();
		}

		$in   = implode( ',', array_fill( 0, count( $fingerprints ), '%s' ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT fingerprint, MIN(first_seen) AS first_seen FROM %i WHERE fingerprint IN ({$in}) GROUP BY fingerprint", self::table( 'findings' ), ...$fingerprints ), // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is a list of %s placeholders.
			ARRAY_A
		);

		return array_column( (array) $rows, 'first_seen', 'fingerprint' );
	}

	/** @return array<string,mixed>|null The latest run of a kind, with counts and headline decoded. */
	public static function latest_run( string $kind = 'scan' ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1', self::table( 'runs' ), $kind ), ARRAY_A );

		return $row ? self::decode_run( $row ) : null;
	}

	/** @return array<int,Recalcproof_Finding> */
	public static function findings( int $run_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d ORDER BY severity, ABS(money_minor) DESC, subscription_id', self::table( 'findings' ), $run_id ), ARRAY_A );

		return array_map( array( Recalcproof_Finding::class, 'from_row' ), (array) $rows );
	}

	/**
	 * What changed between a run and the one of the same kind before it.
	 *
	 * @return array{new:list<string>, resolved:list<string>, previous:?int}
	 */
	public static function diff( int $run_id ): array {
		global $wpdb;

		$runs = self::table( 'runs' );
		$prev = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$runs} WHERE id < %d AND kind = (SELECT kind FROM {$runs} WHERE id = %d) ORDER BY id DESC LIMIT 1", $run_id, $run_id ) );
		$now  = array_map( static fn( $f ) => $f->fingerprint(), self::findings( $run_id ) );

		if ( null === $prev ) {
			return array(
				'new'      => $now,
				'resolved' => array(),
				'previous' => null,
			);
		}

		$before = array_map( static fn( $f ) => $f->fingerprint(), self::findings( (int) $prev ) );

		return array(
			'new'      => array_values( array_diff( $now, $before ) ),
			'resolved' => array_values( array_diff( $before, $now ) ),
			'previous' => (int) $prev,
		);
	}

	/**
	 * Retention (plan 3.7): runs and their findings after 90 days, always
	 * keeping the latest 12; quotes 90 days after their renewal; the log and
	 * the price-change notices after the configured months (24 by default).
	 *
	 * @return array{runs:int, findings:int, quotes:int, log:int, notices:int} Rows deleted.
	 */
	public static function prune( int $now ): array {
		global $wpdb;

		$runs     = self::table( 'runs' );
		$findings = self::table( 'findings' );
		$keep     = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$runs} ORDER BY id DESC LIMIT %d", self::RUNS_KEPT ) ) );
		$cutoff   = gmdate( 'Y-m-d H:i:s', $now - self::RUN_DAYS * DAY_IN_SECONDS );
		$old      = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$runs} WHERE started_at < %s", $cutoff ) ) );
		$old      = array_values( array_diff( $old, $keep ) );
		$out      = array(
			'runs'     => 0,
			'findings' => 0,
			'quotes'   => 0,
			'log'      => 0,
			'notices'  => 0,
		);

		if ( $old ) {
			$in              = implode( ',', $old );
			$out['findings'] = (int) $wpdb->query( "DELETE FROM {$findings} WHERE run_id IN ({$in})" );
			$out['runs']     = (int) $wpdb->query( "DELETE FROM {$runs} WHERE id IN ({$in})" );
		}

		$out['quotes'] = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE next_payment_gmt < %s', self::table( 'quotes' ), gmdate( 'Y-m-d H:i:s', $now - self::QUOTE_DAYS * DAY_IN_SECONDS ) ) );

		$months         = max( 1, (int) get_option( self::LOG_MONTHS_OPT, self::LOG_MONTHS ) );
		$before         = gmdate( 'Y-m-d H:i:s', strtotime( "-{$months} months", $now ) );
		$out['log']     = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE logged_at < %s', self::table( 'log' ), $before ) );
		$out['notices'] = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::table( 'notices' ), $before ) );

		return $out;
	}

	private static function decode_run( array $row ): array {
		$row['id']          = (int) $row['id'];
		$row['window_days'] = (int) $row['window_days'];
		$row['counts']      = json_decode( (string) $row['counts'], true ) ?: array();
		$row['headline']    = json_decode( (string) $row['headline'], true ) ?: array();

		return $row;
	}
}
