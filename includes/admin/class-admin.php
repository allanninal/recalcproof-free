<?php
/**
 * WooCommerce → Recalcproof (plan 3.8).
 *
 * Six tabs, in the order a merchant needs them: what it would mean
 * (Overview), each renewal (Upcoming), what to do about it (Policy), what
 * the store allows (Compatibility), what customers are told (Notices), and
 * what happened (Log).
 *
 * The same shape as the four siblings: no build step and no bundled
 * JavaScript, plain forms posting to admin-post.php, each handler checking
 * the capability and its own nonce first. Every number on these screens
 * comes from the classes the renewal hook and the CLI use, so a screen
 * cannot report something different from what will be charged.
 *
 * This class is the free edition: it presents, and writes only Recalcproof's
 * own records (a check, a gateway test, a cleared alert, a refund the
 * merchant marked done). Everything that changes a subscription, an order, a
 * price or a setting, or emails anyone, is added by Recalcproof_Admin_Pro in
 * premium/admin/, which the free build does not contain. Its handlers are not
 * registered here, so a forged POST gets WordPress's own 400.
 *
 * The work behind each handler is a public static method returning a flag,
 * so the integration suite can run it without a redirect.
 */

defined( 'ABSPATH' ) || exit;

class Recalcproof_Admin {

	public const SLUG = 'recalcproof';
	public const CAP  = 'manage_woocommerce';

	private const WINDOWS = array( 7, 14, 30, 60 );

	/** Rows on the Log tab; the CSV export goes further. */
	private const LOG_ROWS    = 200;
	private const EXPORT_ROWS = 5000;

	public function boot(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );

		foreach ( $this->actions() as $action ) {
			add_action( 'admin_post_recalcproof_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/** @return list<string> The admin-post actions this edition answers. */
	protected function actions(): array {
		return array( 'scan', 'dismiss', 'export', 'conformance', 'refund_marked' );
	}

	/** @return array<string,string> Tab slug => label, in the order shown. */
	protected function tab_labels(): array {
		return array(
			'overview'      => __( 'Overview', 'recalcproof' ),
			'upcoming'      => __( 'Upcoming', 'recalcproof' ),
			'compatibility' => __( 'Compatibility', 'recalcproof' ),
			'notices'       => __( 'Notices', 'recalcproof' ),
			'log'           => __( 'Log', 'recalcproof' ),
		);
	}

	public function menu(): void {
		add_submenu_page( 'woocommerce', __( 'Recalcproof', 'recalcproof' ), __( 'Recalcproof', 'recalcproof' ), self::CAP, self::SLUG, array( $this, 'render' ) );
	}

	public function enqueue( string $hook ): void {
		if ( ! str_ends_with( $hook, '_page_' . self::SLUG ) ) {
			return;
		}

		wp_enqueue_style( 'recalcproof-admin', plugins_url( 'assets/admin.css', RECALCPROOF_FILE ), array(), RECALCPROOF_VERSION );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to view this.', 'recalcproof' ) );
		}

		// Display state only, behind the capability check; nothing here writes.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$tab = isset( $this->tab_labels()[ $tab ] ) ? $tab : 'overview';

		echo '<div class="wrap rp-wrap">';
		echo '<h1>' . esc_html__( 'Recalcproof', 'recalcproof' ) . '</h1>';

		$this->mode_banner();
		$this->edition_note();
		$this->flash();
		$this->tabs( $tab );
		$this->{ 'render_' . $tab }();

		echo '</div>';
	}

	// ------------------------------------------------------------- shell

	private function tabs( string $current ): void {
		echo '<nav class="nav-tab-wrapper">';

		foreach ( $this->tab_labels() as $slug => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( $slug ) ), $slug === $current ? ' nav-tab-active' : '', esc_html( $label ) );
		}

		echo '</nav>';
	}

	protected function mode_banner(): void {
		echo '<div class="rp-banner"><strong>' . esc_html__( 'Free edition:', 'recalcproof' ) . '</strong> ' . esc_html__( 'it shows what each renewal would come to at today\'s shipping and tax. No subscription, order or price is changed, and no customer is emailed.', 'recalcproof' ) . '</div>';

		// A store that was in Live before its licence ended must not believe it still is.
		if ( Recalcproof_Environment::MODE_LIVE === get_option( Recalcproof_Environment_Reader::MODE_OPTION ) ) {
			echo '<div class="rp-banner rp-banner--warn"><strong>' . esc_html__( 'This store was in Live.', 'recalcproof' ) . '</strong> ' . esc_html__( 'Without a licence nothing is recalculated, held or emailed: renewals are charged the amounts stored on each subscription.', 'recalcproof' ) . '</div>';
		}
	}

	/** What the paid edition adds, in one plain line. No disabled controls anywhere. */
	protected function edition_note(): void {
		echo '<p class="rp-upsell rp-upsell--edition">';
		echo esc_html__( 'The paid edition applies the change at renewal within your limits, emails customers in their state\'s window and holds a rise they were not told about, grandfathers subscribers, and runs every day and from WP-CLI.', 'recalcproof' );
		echo ' ';
		$this->upgrade_links();
		echo '</p>';
	}

	/** Trial and upgrade links, or nothing when Freemius is not loaded. */
	private function upgrade_links(): void {
		$fs = recalcproof_fs();

		if ( ! $fs ) {
			return;
		}

		if ( ! $fs->is_trial_utilized() ) {
			printf( '<a href="%s">%s</a> · ', esc_url( $fs->get_trial_url() ), esc_html__( 'Try it free for 14 days', 'recalcproof' ) );
		}

		printf( '<a href="%s">%s</a>', esc_url( $fs->get_upgrade_url() ), esc_html__( 'See plans', 'recalcproof' ) );
	}

	/** The result of the last action, set by back(). */
	private function flash(): void {
		$flash = get_transient( self::flash_key() );

		if ( ! is_array( $flash ) ) {
			return;
		}

		delete_transient( self::flash_key() );
		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $flash[0] ), esc_html( $flash[1] ) );
	}

	// ------------------------------------------------------------- overview

	protected function render_overview(): void {
		$this->render_alerts();
		$this->render_rise_warning();

		$run = Recalcproof_Scan_Store::latest_run();

		echo '<div class="rp-card">';

		if ( ! $run ) {
			echo '<h2>' . esc_html__( 'No check has run yet', 'recalcproof' ) . '</h2>';
			echo '<p>' . esc_html__( 'A check prices every renewal due in the next 30 days at today\'s shipping and tax, and changes nothing.', 'recalcproof' ) . '</p>';
			$this->post_button( 'scan', __( 'Run a check now', 'recalcproof' ), array(), 'button button-primary' );
			echo '</div>';

			return;
		}

		$counts = $run['counts'];

		foreach ( $run['headline'] as $currency => $h ) {
			echo '<p class="rp-headline">' . wp_kses_post( self::headline_sentence( (string) $currency, $h, (int) $run['window_days'] ) ) . '</p>';
		}

		if ( ! $run['headline'] ) {
			echo '<p class="rp-headline">' . esc_html__( 'No renewal in the window could be priced. The counts below say why.', 'recalcproof' ) . '</p>';
		}

		$st = (array) ( $counts['statuses'] ?? array() );

		echo '<div class="rp-stats">';
		self::stat( __( 'Checked', 'recalcproof' ), (string) (int) ( $counts['renewals'] ?? 0 ) );
		self::stat( __( 'With drift', 'recalcproof' ), (string) array_sum( array_map( static fn( $h ) => (int) $h['up'] + (int) $h['down'], $run['headline'] ) ), 'warn' );
		self::stat( __( 'Cannot calculate', 'recalcproof' ), (string) (int) ( $st['cannot_calculate'] ?? 0 ), ( $st['cannot_calculate'] ?? 0 ) ? 'bad' : '' );
		self::stat( __( 'Over a limit', 'recalcproof' ), (string) (int) ( $st['over_cap'] ?? 0 ) );
		echo '<div class="rp-actions">';
		$this->post_button( 'scan', __( 'Run a check now', 'recalcproof' ) );
		/* translators: %s: time since the last check */
		echo '<span class="rp-muted">' . esc_html( sprintf( __( 'Last check %s ago', 'recalcproof' ), human_time_diff( strtotime( $run['started_at'] . ' UTC' ) ) ) ) . '</span>';
		echo '</div></div>';
		echo '<p class="rp-muted">' . esc_html__( 'Rises and falls are shown apart: charging less than you should is money you are absorbing, and charging more is money you would owe back.', 'recalcproof' ) . '</p>';
		echo '</div>';

		$findings = array_values( array_filter( Recalcproof_Scan_Store::findings( (int) $run['id'] ), static fn( $f ) => 0 !== (int) $f->money_minor ) );
		usort( $findings, static fn( $a, $b ) => abs( (int) $b->annual_minor ) <=> abs( (int) $a->annual_minor ) );

		if ( $findings ) {
			echo '<div class="rp-card"><h2>' . esc_html__( 'Largest differences', 'recalcproof' ) . '</h2>';
			echo '<table class="widefat striped rp-table"><thead><tr><th>' . esc_html__( 'Subscription', 'recalcproof' ) . '</th><th>' . esc_html__( 'What', 'recalcproof' ) . '</th><th class="rp-num">' . esc_html__( 'Per renewal', 'recalcproof' ) . '</th><th class="rp-num">' . esc_html__( 'Per year', 'recalcproof' ) . '</th></tr></thead><tbody>';

			foreach ( array_slice( $findings, 0, 10 ) as $f ) {
				printf(
					'<tr><td>%s</td><td>%s</td><td class="rp-num">%s</td><td class="rp-num">%s</td></tr>',
					self::subscription_link( (int) $f->subscription_id ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
					esc_html( $f->summary ),
					esc_html( self::money( (int) $f->money_minor, $f->currency, true ) ),
					esc_html( self::money( (int) $f->annual_minor, $f->currency, true ) )
				);
			}

			echo '</tbody></table></div>';
		}

		$today = Recalcproof_Log::day_counts();

		if ( $today ) {
			echo '<p class="rp-muted">' . esc_html(
				sprintf(
					/* translators: 1: renewals with no change, 2: renewals already recalculated */
					__( 'Today, also: %1$d renewals came out the same at today\'s rates, %2$d were already recalculated.', 'recalcproof' ),
					(int) ( $today['calc.no_change'] ?? 0 ),
					(int) ( $today['state.already_applied'] ?? 0 )
				)
			) . '</p>';
		}
	}

	/**
	 * A rise a customer may have to be told about is said on the first screen.
	 * The count is kept for 15 minutes, so a large store does not walk every
	 * renewal on each visit; the Notices tab always reads afresh.
	 */
	protected function render_rise_warning(): void {
		$key = 'recalcproof_rises_' . (int) get_option( Recalcproof_Preview::GENERATION_OPTION, 0 );
		$n   = get_transient( $key );

		if ( false === $n ) {
			$n = count( Recalcproof_Price_Reader::rises( time() ) );
			set_transient( $key, $n, Recalcproof_Preview::TTL );
		}

		$n = (int) $n;

		if ( ! $n ) {
			return;
		}

		echo '<div class="rp-card rp-card--bad"><p><strong>' . esc_html(
			sprintf(
				/* translators: %d: number of renewals */
				_n( '%d renewal in the next 30 days costs more for items or shipping than the customer last paid.', '%d renewals in the next 30 days cost more for items or shipping than the customer last paid.', $n, 'recalcproof' ),
				$n
			)
		) . '</strong> ' . esc_html__( 'A state may require you to tell the customer first.', 'recalcproof' ) . ' <a href="' . esc_url( self::url( 'notices' ) ) . '">' . esc_html__( 'See who, and by when', 'recalcproof' ) . '</a></p></div>';
	}

	private function render_alerts(): void {
		$alerts = (array) get_option( Recalcproof_Log::ALERTS_OPTION, array() );

		if ( ! $alerts ) {
			return;
		}

		echo '<div class="rp-card rp-card--bad"><h2>' . esc_html__( 'Check these renewals before they are charged', 'recalcproof' ) . '</h2><ul>';

		foreach ( $alerts as $a ) {
			printf(
				'<li>%s %s: %s</li>',
				esc_html( (string) ( $a['at'] ?? '' ) ),
				self::order_link( (int) ( $a['renewal_order_id'] ?? 0 ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
				esc_html( Recalcproof_Messages::reason( (string) ( $a['reason'] ?? '' ), array( 'restored' => false ) ) )
			);
		}

		echo '</ul>';
		$this->post_button( 'dismiss', __( 'I have checked these', 'recalcproof' ) );
		echo '</div>';
	}

	/** The plan 3.8 sentence, from one currency of a run's headline. */
	public static function headline_sentence( string $currency, array $h, int $days ): string {
		$more = '<strong>' . esc_html( self::money( (int) $h['more'], $currency ) ) . '</strong>';
		$out  = sprintf(
			/* translators: 1: number of days, 2: amount more per cycle, 3: amount a year */
			__( 'At today\'s rates your next %1$d days of renewals would collect %2$s more shipping and tax; a year of that is %3$s you are absorbing.', 'recalcproof' ),
			$days,
			$more,
			'<strong>' . esc_html( self::money( (int) $h['annual_more'], $currency ) ) . '</strong>'
		);

		if ( (int) $h['less'] > 0 ) {
			$out .= ' ' . sprintf(
				/* translators: 1: amount less, 2: amount a year */
				__( 'Some renewals would fall: %1$s less, %2$s a year you are over-collecting.', 'recalcproof' ),
				'<strong>' . esc_html( self::money( (int) $h['less'], $currency ) ) . '</strong>',
				'<strong>' . esc_html( self::money( (int) $h['annual_less'], $currency ) ) . '</strong>'
			);
		}

		return $out;
	}

	// ------------------------------------------------------------- upcoming

	protected function render_upcoming(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display filters only.
		$days = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : Recalcproof_Preview::DEFAULT_DAYS;
		$days = in_array( $days, self::WINDOWS, true ) ? $days : Recalcproof_Preview::DEFAULT_DAYS;
		$only = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		// Re-pricing every renewal costs a rate lookup each, so the link carries a nonce.
		$fresh = ! empty( $_GET['fresh'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'recalcproof_fresh' );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$p    = Recalcproof_Preview::get( $days, $fresh );
		$rows = '' === $only ? $p['rows'] : array_values( array_filter( $p['rows'], static fn( $r ) => $only === $r['status'] ) );

		echo '<form method="get" class="rp-filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="upcoming">';
		echo '<label>' . esc_html__( 'Due in', 'recalcproof' ) . ' <select name="days">';

		foreach ( self::WINDOWS as $w ) {
			/* translators: %d: number of days */
			printf( '<option value="%d"%s>%s</option>', (int) $w, selected( $w, $days, false ), esc_html( sprintf( __( 'the next %d days', 'recalcproof' ), $w ) ) );
		}

		echo '</select></label> <label>' . esc_html__( 'Showing', 'recalcproof' ) . ' <select name="status"><option value="">' . esc_html__( 'every renewal', 'recalcproof' ) . '</option>';

		foreach ( $p['statuses'] as $status => $n ) {
			printf( '<option value="%s"%s>%s (%d)</option>', esc_attr( $status ), selected( $status, $only, false ), esc_html( $this->status_label( (string) $status ) ), (int) $n );
		}

		echo '</select></label> <button class="button">' . esc_html__( 'Show', 'recalcproof' ) . '</button> ';
		printf(
			'<a class="button-link" href="%s">%s</a>',
			esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'days'  => $days,
							'fresh' => 1,
						),
						self::url( 'upcoming' )
					),
					'recalcproof_fresh'
				)
			),
			esc_html__( 'Price again now', 'recalcproof' )
		);
		/* translators: %s: time since the prices were worked out */
		echo ' <span class="rp-muted">' . esc_html( sprintf( __( 'Priced %s ago', 'recalcproof' ), human_time_diff( (int) $p['generated_at'] ) ) ) . '</span></form>';

		if ( ! $rows ) {
			echo '<div class="rp-card rp-empty"><p>' . esc_html__( 'No renewals due in this window.', 'recalcproof' ) . '</p></div>';

			return;
		}

		echo '<table class="widefat striped rp-table"><thead><tr>';

		$heads = array( __( 'Subscription', 'recalcproof' ), __( 'Renews', 'recalcproof' ), __( 'Status', 'recalcproof' ), __( 'Stored', 'recalcproof' ), __( 'Today', 'recalcproof' ), __( 'Shipping', 'recalcproof' ), __( 'Tax', 'recalcproof' ), __( 'Change', 'recalcproof' ) );

		if ( $this->has_row_actions() ) {
			$heads[] = '';
		}

		foreach ( $heads as $i => $h ) {
			printf( '<th%s>%s</th>', $i >= 3 && $i <= 7 ? ' class="rp-num"' : '', esc_html( $h ) );
		}

		echo '</tr></thead><tbody>';

		foreach ( $rows as $r ) {
			$this->upcoming_row( $r );
		}

		echo '</tbody></table>';

		$this->upcoming_footer();

		foreach ( $p['headline'] as $currency => $h ) {
			echo '<p>' . wp_kses_post( self::headline_sentence( (string) $currency, $h, $days ) ) . '</p>';
		}
	}

	/** The free edition has no row buttons: nothing on a subscription can be changed from here. */
	protected function has_row_actions(): bool {
		return false;
	}

	protected function row_actions( array $r ): void {}

	protected function status_label( string $status ): string {
		return 'will_change' === $status ? __( 'Would change', 'recalcproof' ) : Recalcproof_Messages::status( $status );
	}

	/** Under the table: how to make a change yourself. */
	protected function upcoming_footer(): void {
		echo '<div class="rp-card"><h2>' . esc_html__( 'To change one by hand', 'recalcproof' ) . '</h2>';
		echo '<p>' . esc_html__( 'Open the subscription, edit its shipping line to the shipping amount shown under Today, press Recalculate for the tax, then Update. WooCommerce Subscriptions only lets you edit the items of a subscription whose payment method allows the amount to change.', 'recalcproof' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'If the customer will pay more, tell them first.', 'recalcproof' ) . '</strong> ' . esc_html__( 'The Notices tab lists every rise due in the next 30 days and the window the customer\'s state expects.', 'recalcproof' ) . ' <a href="' . esc_url( self::url( 'notices' ) ) . '">' . esc_html__( 'Notices', 'recalcproof' ) . '</a></p></div>';
	}

	private function upcoming_row( array $r ): void {
		$amount = static fn( $minor ) => null === $minor ? '&ndash;' : esc_html( Recalcproof_Money::to_decimal( (int) $minor, (int) $r['decimals'] ) );
		$tone   = array(
			'will_change'      => 'warn',
			'cannot_calculate' => 'bad',
			'error'            => 'bad',
			'over_cap'         => 'warn',
			'needs_notice'     => 'info',
			'same'             => 'ok',
		)[ $r['status'] ] ?? 'muted';

		echo '<tr>';
		echo '<td>' . self::subscription_link( (int) $r['subscription_id'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
		echo '<td>' . esc_html( self::date( (string) $r['next_payment'] ) ) . '</td>';
		printf(
			'<td><span class="rp-pill rp-pill--%s">%s</span><br><span class="rp-muted">%s</span>%s</td>',
			esc_attr( $tone ),
			esc_html( $this->status_label( (string) $r['status'] ) ),
			esc_html( static::upcoming_reason( $r ) ),
			self::upcoming_price( $r ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
		);
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $amount escapes.
		echo '<td class="rp-num">' . $amount( $r['old_total'] ) . '</td>';
		echo '<td class="rp-num">' . $amount( $r['new_total'] ) . '</td>';
		echo '<td class="rp-num">' . $amount( $r['old_shipping'] ) . ' &rarr; ' . $amount( $r['new_shipping'] ) . '</td>';
		echo '<td class="rp-num">' . $amount( $r['old_tax'] ) . ' &rarr; ' . $amount( $r['new_tax'] ) . '</td>';
		echo '<td class="rp-num">' . ( $r['calculated'] ? $amount( $r['delta'] ) : '' ) . '</td>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $this->has_row_actions() ) {
			echo '<td class="rp-row-actions">';
			$this->row_actions( $r );
			echo '</td>';
		}

		echo '</tr>';
	}

	/**
	 * A price rise on an Upcoming row (1.1): what the renewal will meet, said
	 * before it happens. Escaped HTML, or '' when nothing rose.
	 */
	public static function upcoming_price( array $r ): string {
		$p = $r['price'] ?? null;

		if ( ! is_array( $p ) ) {
			return '';
		}

		$dec  = (int) $r['decimals'];
		$rise = sprintf(
			/* translators: 1: previous amount, 2: new amount, 3: currency */
			__( 'Price rise %1$s -> %2$s %3$s.', 'recalcproof' ),
			Recalcproof_Money::to_decimal( (int) $p['was'], $dec ),
			Recalcproof_Money::to_decimal( (int) $p['now'], $dec ),
			(string) $r['currency']
		);

		switch ( $p['action'] ) {
			// The free edition: nothing is sent or held, so say by when the customer has to be told.
			case 'tell':
				$tone = null !== $p['latest'] && $p['latest'] < time() ? 'bad' : 'warn';
				$text = self::window_sentence( $p, time() );
				break;
			case 'notice':
				$tone = 'info';
				$text = __( 'The customer will be emailed in their state\'s window first.', 'recalcproof' );
				break;
			case 'hold':
				$tone = 'warn';
				$text = 'price.grandfathered' === $p['reason']
					/* translators: %s: date grandfathering ends */
					? sprintf( __( 'Grandfathered until %s: this renewal will be held at the previous price.', 'recalcproof' ), wp_date( wc_date_format(), (int) ( $p['until'] ?? 0 ) ) )
					: __( 'Not told in time: this renewal will be held at the previous price.', 'recalcproof' );
				break;
			case 'warn':
				$tone = 'bad';
				$text = ( 'price.grandfathered' === $p['reason'] ? __( 'Grandfathered, but will charge the new price.', 'recalcproof' ) : __( 'Will charge the new price without a timely notice.', 'recalcproof' ) ) . ' ' . (
					array(
						'preview' => __( 'The store is in Preview, so it will not be held.', 'recalcproof' ),
						'gateway' => __( 'Recalcproof does not change renewals on this payment method.', 'recalcproof' ),
						'lines'   => __( 'A product or quantity changed, so it cannot be held.', 'recalcproof' ),
					)[ $p['why'] ] ?? ''
				);
				break;
			default:
				$tone = 'muted';
				$text = 'price.noticed' === $p['reason'] ? __( 'The customer was told in time.', 'recalcproof' ) : __( 'No notice is needed.', 'recalcproof' );
		}

		return sprintf( '<br><span class="rp-pill rp-pill--%s rp-price">%s</span> <span class="rp-muted">%s</span>', esc_attr( $tone ), esc_html( $rise ), esc_html( trim( $text ) ) );
	}

	/**
	 * When a rise has to be told, from a Recalcproof_Price_Reader::rise() row.
	 * Shown in the free edition, which sends nothing itself. Plain text.
	 */
	public static function window_sentence( array $p, int $now ): string {
		$when  = static fn( int $ts ): string => wp_date( wc_date_format() . ' ' . wc_time_format(), $ts );
		$names = implode( ', ', array_map( static fn( $id ) => Recalcproof_Notice_Window::RULES[ $id ]['name'] . ' (' . Recalcproof_Notice_Window::RULES[ $id ]['cite'] . ')', $p['rules'] ) );

		if ( ! $p['rules'] ) {
			$out = __( 'No state rule that Recalcproof knows of applies to this address. Other rules, and your own terms, may still ask you to tell the customer.', 'recalcproof' );
		} elseif ( $p['latest'] < $now ) {
			/* translators: 1: states and their statutes, 2: date and time */
			$out = sprintf( __( 'Too late to tell the customer in time for this renewal: %1$s needed the notice by %2$s.', 'recalcproof' ), $names, $when( (int) $p['latest'] ) );
		} elseif ( null !== $p['earliest'] && $now < $p['earliest'] ) {
			/* translators: 1: states and their statutes, 2: first date and time, 3: last date and time */
			$out = sprintf( __( '%1$s: tell the customer between %2$s and %3$s.', 'recalcproof' ), $names, $when( (int) $p['earliest'] ), $when( (int) $p['latest'] ) );
		} else {
			/* translators: 1: states and their statutes, 2: date and time */
			$out = sprintf( __( '%1$s: tell the customer by %2$s.', 'recalcproof' ), $names, $when( (int) $p['latest'] ) );
		}

		if ( $p['switched'] ) {
			$out .= ' ' . __( 'The subscription was switched since it last paid: if the rise is only the customer\'s own switch, there is nothing to tell.', 'recalcproof' );
		}

		if ( null !== $p['grandfathered_until'] ) {
			/* translators: %s: date grandfathering ends */
			$out .= ' ' . sprintf( __( 'You grandfathered it until %s, and the free edition does not hold it: this renewal charges the new price.', 'recalcproof' ), wp_date( wc_date_format(), (int) $p['grandfathered_until'] ) );
		}

		return $out;
	}

	/**
	 * The reason on an Upcoming row. The log's sentences are past tense ("was
	 * changed"); here the renewal is still to come, so the two outcomes that
	 * mean "it will be recalculated" are said in the future.
	 */
	public static function upcoming_reason( array $r ): string {
		$would = (string) ( $r['detail']['would'] ?? '' );

		if ( 'ok' === $r['reason'] ) {
			return __( 'Will be charged at today\'s shipping and tax.', 'recalcproof' );
		}

		if ( 'state.preview_mode' === $r['reason'] && 'ok' === $would ) {
			return static::preview_sentence();
		}

		if ( 'gate.gateway_untested' === $r['reason'] && 'ok' === $would ) {
			return Recalcproof_Messages::reason( 'gate.gateway_untested', (array) $r['detail'] ) . ' ' . static::untested_sentence();
		}

		return Recalcproof_Messages::reason( (string) $r['reason'], (array) $r['detail'] + array( 'currency' => $r['currency'] ), (int) $r['decimals'] );
	}

	protected static function preview_sentence(): string {
		return __( 'The renewal will be charged the stored amount, not today\'s.', 'recalcproof' );
	}

	protected static function untested_sentence(): string {
		return __( 'The renewal will be charged the stored amount.', 'recalcproof' );
	}

	// ------------------------------------------------------------- compatibility

	protected function render_compatibility(): void {
		$env    = Recalcproof_Environment_Reader::environment();
		$tested = $env->has_paid_subscriptions() && Recalcproof_Eligibility::version_is_tested( $env->subscriptions_version() );
		$yes    = static fn( bool $ok ) => $ok ? '<span class="rp-pill rp-pill--ok">' . esc_html__( 'OK', 'recalcproof' ) . '</span>' : '<span class="rp-pill rp-pill--bad">' . esc_html__( 'Stops recalculation', 'recalcproof' ) . '</span>';

		echo '<div class="rp-card"><h2>' . esc_html__( 'This store', 'recalcproof' ) . '</h2><table class="widefat rp-table"><tbody>';

		$rows = array(
			array( __( 'WooCommerce Subscriptions', 'recalcproof' ), '' === $env->subscriptions_version() ? __( 'not active', 'recalcproof' ) : $env->subscriptions_version(), $tested, $tested ? '' : Recalcproof_Messages::reason( 'state.version_fence' ) ),
			array( __( 'Staging copy', 'recalcproof' ), $env->is_staging() ? __( 'yes', 'recalcproof' ) : __( 'no', 'recalcproof' ), ! $env->is_staging(), $env->is_staging() ? Recalcproof_Messages::reason( 'state.staging_site' ) : '' ),
			array( __( 'Prices include tax', 'recalcproof' ), $env->prices_include_tax() ? __( 'yes', 'recalcproof' ) : __( 'no', 'recalcproof' ), ! $env->prices_include_tax(), $env->prices_include_tax() ? Recalcproof_Messages::reason( 'gate.tax_inclusive' ) : '' ),
			array( __( 'Tax service', 'recalcproof' ), '' === $env->tax_plugin() ? __( 'none', 'recalcproof' ) : $env->tax_plugin(), '' === $env->tax_plugin(), '' === $env->tax_plugin() ? '' : Recalcproof_Messages::reason( 'gate.tax_plugin' ) ),
			array( __( 'Multi-currency', 'recalcproof' ), '' === $env->multi_currency() ? __( 'none', 'recalcproof' ) : $env->multi_currency(), true, '' === $env->multi_currency() ? '' : __( 'Subscriptions in your base currency are covered; others are left as they are.', 'recalcproof' ) ),
		);

		foreach ( $rows as [ $label, $value, $ok, $why ] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $yes returns fixed escaped markup.
			printf( '<tr><th>%s</th><td>%s</td><td>%s</td><td class="rp-muted">%s</td></tr>', esc_html( $label ), esc_html( $value ), $yes( $ok ), esc_html( $why ) );
		}

		$filters = Recalcproof_Environment_Reader::rate_filters();

		if ( $filters ) {
			printf( '<tr><th>%s</th><td>%s</td><td><span class="rp-pill rp-pill--warn">%s</span></td><td class="rp-muted">%s</td></tr>', esc_html__( 'Plugins changing shipping rates', 'recalcproof' ), esc_html( implode( ', ', $filters ) ), esc_html__( 'Check', 'recalcproof' ), esc_html__( 'Recalcproof asks WooCommerce for rates, so these plugins are included; compare a few renewals on the Upcoming tab with what checkout charges.', 'recalcproof' ) );
		}

		echo '</tbody></table></div>';

		echo '<div class="rp-card"><h2>' . esc_html__( 'Payment gateways', 'recalcproof' ) . '</h2><table class="widefat striped rp-table"><thead><tr><th>' . esc_html__( 'Gateway', 'recalcproof' ) . '</th><th>' . esc_html__( 'Recalcproof', 'recalcproof' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( $this->gateway_rows() as $g ) {
			printf( '<tr><td>%s</td><td><span class="rp-pill rp-pill--%s">%s</span></td><td class="rp-muted">%s</td></tr>', esc_html( $g['title'] ), esc_attr( $g['tone'] ), esc_html( $g['label'] ), esc_html( $g['why'] ) );
		}

		echo '</tbody></table></div>';

		echo '<div class="rp-card"><h2>' . esc_html__( 'Shipping methods', 'recalcproof' ) . '</h2><p class="rp-muted">' . esc_html( $this->conformance_intro() ) . '</p><table class="widefat striped rp-table"><thead><tr><th>' . esc_html__( 'Zone', 'recalcproof' ) . '</th><th>' . esc_html__( 'Method', 'recalcproof' ) . '</th><th>' . esc_html__( 'Recalcproof', 'recalcproof' ) . '</th><th>' . esc_html__( 'Checked against checkout', 'recalcproof' ) . '</th></tr></thead><tbody>';

		foreach ( Recalcproof_Environment_Reader::shipping_methods() as $m ) {
			$ok = 'supported' === $m['recalcproof'];
			printf(
				'<tr><td>%s</td><td>%s <span class="rp-muted">%s</span></td><td><span class="rp-pill rp-pill--%s">%s</span>%s</td>',
				esc_html( $m['zone'] ),
				esc_html( $m['title'] ),
				esc_html( $m['method'] . ( 'yes' === $m['enabled'] ? '' : ', ' . __( 'disabled', 'recalcproof' ) ) ),
				$ok ? 'ok' : 'bad',
				esc_html( $ok ? __( 'Supported', 'recalcproof' ) : __( 'Refused', 'recalcproof' ) ),
				$ok ? '' : ' <span class="rp-muted">' . esc_html__( 'Renewals on it keep their stored shipping.', 'recalcproof' ) . '</span>'
			);
			$this->conformance_cell( $m['method'] . ':' . $m['instance'], $ok );
			echo '</tr>';
		}

		echo '</tbody></table></div>';
	}

	protected function conformance_intro(): string {
		return __( '"Test this method" prices a few of your subscriptions on it the way Recalcproof does and the way checkout does. If they disagree, do not rely on the Upcoming figures for that method.', 'recalcproof' );
	}

	/** gateways(), worded for an edition that changes no renewal. */
	protected function gateway_rows(): array {
		return array_map(
			static function ( array $g ): array {
				if ( 'ok' === $g['tone'] ) {
					$g['label'] = __( 'Tested', 'recalcproof' );
					$g['why']   = __( 'The paid edition can change renewals on it.', 'recalcproof' );
				}

				return $g;
			},
			self::gateways()
		);
	}

	private function conformance_cell( string $key, bool $supported ): void {
		echo '<td>';

		if ( $supported ) {
			$r = Recalcproof_Conformance::result( $key );

			if ( Recalcproof_Conformance::PASS === $r['status'] ) {
				/* translators: 1: number of subscriptions, 2: date */
				echo '<span class="rp-pill rp-pill--ok">' . esc_html__( 'Matches', 'recalcproof' ) . '</span> <span class="rp-muted">' . esc_html( sprintf( __( '%1$d subscriptions, %2$s', 'recalcproof' ), (int) $r['samples'], self::date( (string) $r['checked_at'] ) ) ) . '</span> ';
			} elseif ( Recalcproof_Conformance::FAIL === $r['status'] ) {
				echo '<span class="rp-pill rp-pill--bad">' . esc_html__( 'Differs', 'recalcproof' ) . '</span> <span class="rp-muted">' . esc_html( Recalcproof_Messages::reason( 'calc.mismatch_reference' ) ) . '</span> ';
			} elseif ( isset( $r['checked_at'] ) ) {
				echo '<span class="rp-muted">' . esc_html__( 'No subscription on it with unchanged prices to compare.', 'recalcproof' ) . '</span> ';
			}

			$this->post_button( 'conformance', __( 'Test this method', 'recalcproof' ), array( 'method' => $key ), 'button button-small' );
		}

		echo '</td>';
	}

	/** Every enabled gateway that takes subscription payments, and what Recalcproof does with it. */
	public static function gateways(): array {
		$out = array();

		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $g ) {
			if ( 'yes' !== $g->enabled || ! $g->supports( 'subscriptions' ) ) {
				continue;
			}

			$title = wp_strip_all_tags( (string) $g->get_method_title() );

			if ( ! $g->supports( 'subscription_amount_changes' ) ) {
				$out[] = array(
					'title' => $title,
					'tone'  => 'bad',
					'label' => __( 'Refused', 'recalcproof' ),
					'why'   => Recalcproof_Messages::reason( 'gate.gateway_fixed_amount', array( 'gateway' => $id ) ),
				);
			} elseif ( in_array( $id, Recalcproof_Gateway_Policy::LIVE_ALLOWLIST, true ) ) {
				$out[] = array(
					'title' => $title,
					'tone'  => 'ok',
					'label' => __( 'Live', 'recalcproof' ),
					'why'   => __( 'Tested: charges the recalculated renewal total.', 'recalcproof' ),
				);
			} else {
				$out[] = array(
					'title' => $title,
					'tone'  => 'warn',
					'label' => __( 'Preview only', 'recalcproof' ),
					'why'   => Recalcproof_Messages::reason( 'gate.gateway_untested', array( 'gateway' => $id ) ),
				);
			}
		}

		return $out;
	}

	// ------------------------------------------------------------- notices

	protected function render_notices(): void {
		$this->render_notice_controls();
		$this->render_refunds_due();
		$this->render_price_notices();
		$this->render_sent_quotes();
	}

	/**
	 * The free edition sends nothing, so this is the list a merchant needs to
	 * send notices by hand. A legal date is never behind the paid edition.
	 */
	protected function render_notice_controls(): void {
		$survey = Recalcproof_Price_Reader::survey( time() );
		$rises  = $survey['rises'];

		echo '<div class="rp-card"><h2>' . esc_html__( 'Price rises due in the next 30 days', 'recalcproof' ) . '</h2>';
		echo '<p>' . esc_html__( 'Renewals whose items or shipping cost more than on the customer\'s last paid order, whoever changed them. California, New York, Minnesota, Virginia, Colorado and Connecticut expect a subscriber to be told before such a rise. The free edition emails nobody and holds nothing: send the notice yourself inside the window shown, and keep a copy. This is not legal advice.', 'recalcproof' ) . '</p>';

		if ( ! $rises ) {
			echo '<p class="rp-muted">' . esc_html__( 'No rise found in the renewals that could be compared.', 'recalcproof' ) . '</p>';
			$this->render_unknown_prices( $survey['unknown'] );
			echo '</div>';

			return;
		}

		echo '<table class="widefat striped rp-table"><thead><tr><th>' . esc_html__( 'Subscription', 'recalcproof' ) . '</th><th>' . esc_html__( 'Renews', 'recalcproof' ) . '</th><th class="rp-num">' . esc_html__( 'Items and shipping, before tax', 'recalcproof' ) . '</th><th>' . esc_html__( 'When to tell them', 'recalcproof' ) . '</th></tr></thead><tbody>';

		foreach ( $rises as $r ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td class="rp-num">%s &rarr; %s</td><td>%s</td></tr>',
				self::subscription_link( (int) $r['subscription_id'] ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
				esc_html( self::date( gmdate( 'Y-m-d H:i:s', (int) $r['renewal'] ) ) ),
				esc_html( self::money( (int) $r['was'], '' ) ),
				esc_html( self::money( (int) $r['now'], (string) $r['currency'] ) ),
				esc_html( self::window_sentence( $r, time() ) )
			);
		}

		echo '</tbody></table>';
		$this->render_unknown_prices( $survey['unknown'] );
		echo '</div>';
	}

	/**
	 * Renewals where no rise can be seen, so that none is read as "no rise".
	 *
	 * @param list<int> $ids
	 */
	private function render_unknown_prices( array $ids ): void {
		if ( ! $ids ) {
			return;
		}

		$n     = count( $ids );
		$links = implode( ', ', array_map( array( __CLASS__, 'subscription_link' ), array_slice( $ids, 0, 20 ) ) );

		echo '<p class="rp-unknown-prices"><strong>' . esc_html(
			sprintf(
				/* translators: %d: number of subscriptions */
				_n( '%d subscription has no earlier price to compare against.', '%d subscriptions have no earlier price to compare against.', $n, 'recalcproof' ),
				$n
			)
		) . '</strong> ' . esc_html__( 'They renew in the next 30 days and have no paid order at the recurring price yet (a free trial or discounted sign-up, or an imported subscription). If you changed their price, check them yourself:', 'recalcproof' ) . ' ' . $links . ( $n > 20 ? ' &hellip;' : '' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- links are built escaped.
	}

	/** The free edition says what its refund check can see; see render_refunds_due(). */
	protected function explains_refunds(): bool {
		return true;
	}

	/** The free edition shows a record of past notices only when there is one. */
	protected function shows_empty_records(): bool {
		return false;
	}

	/** Renewal-increase notices already sent: the record stays readable in every edition. */
	protected function render_sent_quotes(): void {
		global $wpdb;

		$quotes = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 100', Recalcproof_Scan_Store::table( 'quotes' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.

		if ( ! $quotes && ! $this->shows_empty_records() ) {
			return;
		}

		echo '<div class="rp-card"><h2>' . esc_html__( 'Sent', 'recalcproof' ) . '</h2>';

		if ( ! $quotes ) {
			echo '<p class="rp-muted">' . esc_html__( 'No notices yet.', 'recalcproof' ) . '</p></div>';

			return;
		}

		echo '<table class="widefat striped rp-table"><thead><tr><th>' . esc_html__( 'Subscription', 'recalcproof' ) . '</th><th>' . esc_html__( 'Renewal', 'recalcproof' ) . '</th><th class="rp-num">' . esc_html__( 'Told', 'recalcproof' ) . '</th><th>' . esc_html__( 'Status', 'recalcproof' ) . '</th><th>' . esc_html__( 'Sent', 'recalcproof' ) . '</th></tr></thead><tbody>';

		foreach ( $quotes as $q ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td class="rp-num">%s &rarr; %s</td><td>%s</td><td>%s</td></tr>',
				self::subscription_link( (int) $q['subscription_id'] ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
				esc_html( self::date( (string) $q['next_payment_gmt'] ) ),
				esc_html( self::money( (int) $q['old_total'], '' ) ),
				esc_html( self::money( (int) $q['new_total'], $q['currency'] ) ),
				esc_html( 'sent' === $q['status'] ? __( 'Sent', 'recalcproof' ) : ( 'failed' === $q['status'] ? __( 'Failed, retried daily', 'recalcproof' ) : $q['status'] ) ),
				esc_html( $q['notice_sent_at'] ? self::date( (string) $q['notice_sent_at'] ) : '' )
			);
		}

		echo '</tbody></table></div>';
	}

	/** The price-change notices sent (1.1): the record a merchant shows when asked whether a customer was told. */
	protected function price_notices_intro(): void {}

	private function render_price_notices(): void {
		global $wpdb;

		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 100', Recalcproof_Scan_Store::table( 'notices' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.

		if ( ! $rows && ! $this->shows_empty_records() ) {
			return;
		}

		echo '<div class="rp-card"><h2>' . esc_html__( 'Price changes', 'recalcproof' ) . '</h2>';
		$this->price_notices_intro();

		if ( ! $rows ) {
			echo '<p class="rp-muted">' . esc_html__( 'No price-change notices yet.', 'recalcproof' ) . '</p></div>';

			return;
		}

		echo '<table class="widefat striped rp-table"><thead><tr><th>' . esc_html__( 'Subscription', 'recalcproof' ) . '</th><th>' . esc_html__( 'Renewal', 'recalcproof' ) . '</th><th class="rp-num">' . esc_html__( 'Told', 'recalcproof' ) . '</th><th>' . esc_html__( 'State rule', 'recalcproof' ) . '</th><th>' . esc_html__( 'Status', 'recalcproof' ) . '</th><th>' . esc_html__( 'Sent', 'recalcproof' ) . '</th><th>' . esc_html__( 'Accepted', 'recalcproof' ) . '</th></tr></thead><tbody>';

		foreach ( $rows as $n ) {
			$rules  = array_filter( explode( ',', (string) $n['rules'] ) );
			$states = array_map( static fn( $r ) => Recalcproof_Notice_Window::RULES[ $r ]['name'] ?? $r, $rules );
			$status = array(
				'sent'    => __( 'Sent', 'recalcproof' ),
				'failed'  => __( 'Failed, retried daily', 'recalcproof' ),
				'pending' => __( 'Sending', 'recalcproof' ),
			)[ $n['status'] ] ?? $n['status'];

			printf(
				'<tr><td>%s</td><td>%s</td><td class="rp-num">%s &rarr; %s</td><td>%s</td><td>%s%s</td><td>%s</td><td>%s</td></tr>',
				self::subscription_link( (int) $n['subscription_id'] ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
				esc_html( self::date( (string) $n['next_payment_gmt'] ) ),
				esc_html( self::money( (int) $n['old_total'], '' ) ),
				esc_html( self::money( (int) $n['new_total'], (string) $n['currency'] ) ),
				esc_html( $states ? implode( ', ', $states ) : __( 'none', 'recalcproof' ) ),
				esc_html( $status ),
				$n['body'] ? '<details><summary>' . esc_html__( 'What it said', 'recalcproof' ) . '</summary><pre class="rp-mail">' . esc_html( (string) $n['body'] ) . '</pre></details>' : ( $n['why'] ? '<br><span class="rp-muted">' . esc_html( (string) $n['why'] ) . '</span>' : '' ),
				esc_html( $n['sent_at'] ? self::date( (string) $n['sent_at'] ) : '' ),
				esc_html( $n['consented_at'] ? self::date( (string) $n['consented_at'] ) : '' )
			);
		}

		echo '</tbody></table></div>';
	}

	/**
	 * New York pro-rata refunds the merchant owes and has not marked done (1.1).
	 * The free edition always shows the card, with what it can and cannot see,
	 * so that an empty list is not read as nothing owed.
	 */
	private function render_refunds_due(): void {
		$due = Recalcproof_Log::refunds_due();

		if ( ! $due && ! $this->explains_refunds() ) {
			return;
		}

		echo '<div class="rp-card"><h2>' . esc_html__( 'Refunds due (New York)', 'recalcproof' ) . '</h2>';

		if ( $this->explains_refunds() ) {
			echo '<p>' . esc_html__( 'Recalcproof checks when a subscription is cancelled. A New York customer is listed here if their last renewal was paid no more than 14 days before and charged more for items or shipping than the paid order before it.', 'recalcproof' ) . '</p>';
			echo '<p>' . esc_html__( 'It cannot see: a rise on a renewal with no earlier paid order at the recurring price (for example the first renewal after a free trial); a cancellation made while Recalcproof was not active; or that a customer accepted the new price, unless they used an accept link from the paid edition. Check those yourself. This is not legal advice.', 'recalcproof' ) . '</p>';
		}

		if ( ! $due ) {
			echo '<p class="rp-muted">' . esc_html__( 'No refund recorded.', 'recalcproof' ) . '</p></div>';

			return;
		}

		echo '<p>' . esc_html__( 'These customers were charged a price rise without accepting it and cancelled within 14 days. New York law gives them a pro-rata refund. Recalcproof does not refund: refund each from its renewal order, then mark it here.', 'recalcproof' ) . '</p>';
		echo '<table class="widefat striped rp-table"><thead><tr><th>' . esc_html__( 'Subscription', 'recalcproof' ) . '</th><th>' . esc_html__( 'Renewal', 'recalcproof' ) . '</th><th class="rp-num">' . esc_html__( 'Charged', 'recalcproof' ) . '</th><th class="rp-num">' . esc_html__( 'Refund due', 'recalcproof' ) . '</th><th>' . esc_html__( 'Cancelled', 'recalcproof' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( $due as $r ) {
			echo '<tr><td>' . self::subscription_link( (int) $r['subscription_id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.

			if ( ! empty( $r['evidence']['detail']['switched'] ) ) {
				echo '<br><span class="rp-muted">' . esc_html__( 'The customer switched plan in between. If the rise is their own choice, no refund is owed.', 'recalcproof' ) . '</span>';
			} elseif ( ! empty( $r['evidence']['detail']['lines_changed'] ) ) {
				echo '<br><span class="rp-muted">' . esc_html__( 'The items or quantity changed too. If the customer asked for that, no refund is owed.', 'recalcproof' ) . '</span>';
			}

			echo '</td><td>' . self::order_link( (int) $r['renewal_order_id'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
			echo '<td class="rp-num">' . esc_html( self::money( (int) $r['old_total'], (string) $r['currency'] ) ) . '</td><td class="rp-num"><strong>' . esc_html( self::money( (int) $r['new_total'], (string) $r['currency'] ) ) . '</strong></td>';
			echo '<td>' . esc_html( self::date( (string) $r['logged_at'] ) ) . '</td><td>';
			$this->post_button( 'refund_marked', __( 'Mark refunded', 'recalcproof' ), array( 'log_id' => (int) $r['id'] ), 'button button-small' );
			echo '</td></tr>';
		}

		echo '</tbody></table></div>';
	}

	// ------------------------------------------------------------- log

	protected function render_log(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display filter only.
		$decision = isset( $_GET['decision'] ) ? sanitize_key( wp_unslash( $_GET['decision'] ) ) : '';
		$decision = in_array( $decision, Recalcproof_Log::DECISIONS, true ) ? $decision : '';
		$rows     = Recalcproof_Log::rows( array( 'decision' => $decision ), self::LOG_ROWS );

		echo '<form method="get" class="rp-filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="log"><select name="decision"><option value="">' . esc_html__( 'Everything', 'recalcproof' ) . '</option>';

		foreach ( array_unique( Recalcproof_Log::DECISIONS ) as $d ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $d ), selected( $d, $decision, false ), esc_html( Recalcproof_Messages::decision( $d ) ) );
		}

		echo '</select> <button class="button">' . esc_html__( 'Show', 'recalcproof' ) . '</button> ';
		printf(
			'<a class="button" href="%s">%s</a>',
			esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'action'   => 'recalcproof_export',
							'decision' => $decision,
						),
						admin_url( 'admin-post.php' )
					),
					'recalcproof_export'
				)
			),
			esc_html__( 'Download CSV', 'recalcproof' )
		);
		echo '</form>';

		self::log_table( $rows );
	}

	/** The log as a table. */
	public static function log_table( array $rows ): void {
		if ( ! $rows ) {
			echo '<div class="rp-card rp-empty"><p>' . esc_html__( 'Nothing logged yet. Each renewal Recalcproof looks at is logged here, changed or not.', 'recalcproof' ) . '</p></div>';

			return;
		}

		$dec = (int) wc_get_price_decimals();

		echo '<table class="widefat striped rp-table"><thead><tr><th>' . esc_html__( 'When', 'recalcproof' ) . '</th><th>' . esc_html__( 'Subscription', 'recalcproof' ) . '</th><th>' . esc_html__( 'Renewal', 'recalcproof' ) . '</th><th>' . esc_html__( 'Outcome', 'recalcproof' ) . '</th><th class="rp-num">' . esc_html__( 'Total', 'recalcproof' ) . '</th><th>' . esc_html__( 'By', 'recalcproof' ) . '</th></tr></thead><tbody>';

		foreach ( $rows as $r ) {
			$detail = (array) ( $r['evidence']['detail'] ?? array() ) + array( 'currency' => $r['currency'] );
			$total  = null === $r['old_total'] ? '' : Recalcproof_Money::to_decimal( (int) $r['old_total'], $dec ) . ( null === $r['new_total'] ? '' : ' → ' . Recalcproof_Money::to_decimal( (int) $r['new_total'], $dec ) ) . ' ' . $r['currency'];

			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td><strong>%s</strong> %s</td><td class="rp-num">%s</td><td>%s</td></tr>',
				esc_html( self::date( (string) $r['logged_at'], true ) ),
				$r['subscription_id'] ? self::subscription_link( (int) $r['subscription_id'] ) : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
				$r['renewal_order_id'] ? self::order_link( (int) $r['renewal_order_id'] ) : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
				esc_html( Recalcproof_Messages::decision( (string) $r['decision'] ) ),
				esc_html( Recalcproof_Messages::reason( (string) $r['reason_code'], $detail, $dec ) ),
				esc_html( $total ),
				esc_html( Recalcproof_Messages::actor( (string) $r['actor'] ) )
			);
		}

		echo '</tbody></table>';
	}

	/** The log as CSV text: the same rows as the screen, with the codes and the sentences. */
	public static function log_csv( array $filter = array() ): string {
		$out = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory stream for fputcsv(), not a file.
		$dec = (int) wc_get_price_decimals();
		$amt = static fn( $v ) => null === $v ? '' : Recalcproof_Money::to_decimal( (int) $v, $dec );
		$csv = static fn( $s ) => preg_match( '/^[=+\-@\t\r]/', (string) $s ) ? "'" . $s : (string) $s;

		fputcsv( $out, array( 'id', 'logged_at_gmt', 'context', 'subscription', 'renewal_order', 'next_payment_gmt', 'decision', 'reason_code', 'reason', 'old_shipping', 'new_shipping', 'old_tax', 'new_tax', 'old_total', 'new_total', 'currency', 'method', 'notice_id', 'actor' ), ',', '"', '' );

		foreach ( Recalcproof_Log::rows( $filter, self::EXPORT_ROWS ) as $r ) {
			fputcsv(
				$out,
				array(
					$r['id'],
					$r['logged_at'],
					$r['context'],
					$r['subscription_id'],
					$r['renewal_order_id'],
					$r['next_payment_gmt'],
					$r['decision'],
					$r['reason_code'],
					$csv( Recalcproof_Messages::reason( (string) $r['reason_code'], (array) ( $r['evidence']['detail'] ?? array() ) + array( 'currency' => $r['currency'] ), $dec ) ),
					$amt( $r['old_shipping'] ),
					$amt( $r['new_shipping'] ),
					$amt( $r['old_tax'] ),
					$amt( $r['new_tax'] ),
					$amt( $r['old_total'] ),
					$amt( $r['new_total'] ),
					$r['currency'],
					trim( $r['method_id'] . ':' . $r['instance_id'], ':' ),
					$r['notice_id'],
					$csv( $r['actor'] ),
				),
				',',
				'"',
				''
			);
		}

		rewind( $out );
		$text = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://temp.

		return $text;
	}

	// ------------------------------------------------------------- handlers
	//
	// Each checks the capability and its nonce in authorize() before reading
	// any input, then does its work in a static method a test can call.
	// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- authorize() verifies first.

	public function handle_scan(): void {
		self::authorize( 'recalcproof_scan' );
		self::back( 'overview', self::scan() );
	}

	public function handle_conformance(): void {
		self::authorize( 'recalcproof_conformance' );
		self::back( 'compatibility', self::conformance( sanitize_text_field( wp_unslash( $_POST['method'] ?? '' ) ) ) );
	}

	public function handle_refund_marked(): void {
		self::authorize( 'recalcproof_refund_marked' );
		$ok = Recalcproof_Log::mark_refunded( absint( $_POST['log_id'] ?? 0 ), self::user() );
		self::back( 'notices', $ok ? array( 'success', __( 'Marked as refunded. The log keeps both entries.', 'recalcproof' ) ) : array( 'error', __( 'Already marked.', 'recalcproof' ) ) );
	}

	public function handle_dismiss(): void {
		self::authorize( 'recalcproof_dismiss' );
		delete_option( Recalcproof_Log::ALERTS_OPTION );
		self::back( 'overview', array( 'success', __( 'Cleared. The log keeps every entry.', 'recalcproof' ) ) );
	}

	public function handle_export(): void {
		self::authorize( 'recalcproof_export' );
		$decision = sanitize_key( wp_unslash( $_GET['decision'] ?? '' ) );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=recalcproof-log-' . gmdate( 'Y-m-d' ) . '.csv' );
		echo self::log_csv( array( 'decision' => in_array( $decision, Recalcproof_Log::DECISIONS, true ) ? $decision : '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV body, formula-safe.
		exit;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended

	// ------------------------------------------------------------- work

	/** @return array{0:string,1:string} A notice tone and message. */
	public static function scan(): array {
		$r = Recalcproof_Scan_Runner::scan( Recalcproof_Scan_Runner::SCAN_DAYS, true );

		return array(
			'success',
			sprintf(
				/* translators: 1: renewals checked, 2: findings */
				__( 'Checked %1$d renewals; %2$d things to look at.', 'recalcproof' ),
				(int) $r['renewals'],
				count( $r['findings'] )
			),
		);
	}

	/** Run the conformance check on one method instance. */
	public static function conformance( string $key ): array {
		if ( ! preg_match( '/^[a-z0-9_\-]+:\d+$/', $key ) ) {
			return array( 'error', __( 'Unknown shipping method.', 'recalcproof' ) );
		}

		$r = Recalcproof_Conformance::check( $key );
		Recalcproof_Preview::invalidate();

		if ( Recalcproof_Conformance::FAIL === $r['status'] ) {
			/* translators: %d: number of subscriptions that disagreed */
			return array( 'error', sprintf( __( 'Checkout prices this method differently on %d subscriptions. Recalcproof will not change renewals on it until a test passes.', 'recalcproof' ), count( $r['mismatches'] ) ) );
		}

		return Recalcproof_Conformance::PASS === $r['status']
			/* translators: %d: number of subscriptions */
			? array( 'success', sprintf( __( 'Matches checkout on %d subscriptions.', 'recalcproof' ), (int) $r['samples'] ) )
			: array( 'warning', __( 'No subscription on this method has unchanged prices, so there was nothing to compare.', 'recalcproof' ) );
	}

	// ------------------------------------------------------------- helpers

	public static function url( string $tab = 'overview' ): string {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'tab'  => $tab,
			),
			admin_url( 'admin.php' )
		);
	}

	public static function money( int $minor, string $currency, bool $signed = false ): string {
		$s = Recalcproof_Money::to_decimal( abs( $minor ), (int) wc_get_price_decimals() );

		return ( $signed ? ( $minor < 0 ? '−' : '+' ) : ( $minor < 0 ? '−' : '' ) ) . $s . ( '' === $currency ? '' : ' ' . $currency );
	}

	public static function date( string $gmt, bool $time = false ): string {
		$ts = strtotime( $gmt . ' UTC' );

		return $ts ? wp_date( wc_date_format() . ( $time ? ' ' . wc_time_format() : '' ), $ts ) : '';
	}

	public static function subscription_link( int $id ): string {
		$sub = $id && function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( $id ) : null;

		return $sub ? sprintf( '<a href="%s">#%s</a>', esc_url( $sub->get_edit_order_url() ), esc_html( $sub->get_order_number() ) ) : esc_html( '#' . $id );
	}

	public static function order_link( int $id ): string {
		$o = $id ? wc_get_order( $id ) : null;

		return $o ? sprintf( '<a href="%s">#%s</a>', esc_url( $o->get_edit_order_url() ), esc_html( $o->get_order_number() ) ) : ( $id ? esc_html( '#' . $id ) : '' );
	}

	private static function stat( string $label, string $value, string $tone = '' ): void {
		printf( '<div class="rp-stat"><span class="rp-stat-label">%s</span><span class="rp-stat-value rp-%s">%s</span></div>', esc_html( $label ), esc_attr( $tone ?: 'plain' ), esc_html( $value ) );
	}

	/** A one-button form posting to admin-post.php with its own nonce. */
	public function post_button( string $action, string $label, array $fields = array(), string $class = 'button' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rp-inline">';
		echo '<input type="hidden" name="action" value="recalcproof_' . esc_attr( $action ) . '">';
		wp_nonce_field( 'recalcproof_' . $action );

		foreach ( $fields as $k => $v ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $k ), esc_attr( (string) $v ) );
		}

		printf( '<button class="%s">%s</button></form>', esc_attr( $class ), esc_html( $label ) );
	}

	protected static function authorize( string $action ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'recalcproof' ) );
		}

		check_admin_referer( $action );
	}

	protected static function user(): string {
		return 'user:' . get_current_user_id();
	}

	private static function flash_key(): string {
		return 'recalcproof_flash_' . get_current_user_id();
	}

	public static function flash_set( array $flash ): void {
		set_transient( self::flash_key(), $flash, MINUTE_IN_SECONDS );
	}

	protected static function back( string $tab, array $flash ): void {
		self::flash_set( $flash );
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}
}
