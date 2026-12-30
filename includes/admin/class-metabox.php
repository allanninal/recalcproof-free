<?php
/**
 * Recalcproof on the subscription and renewal order screens (plan 3.8, 6.6).
 *
 * This class only reads: a box with the next renewal at today's rates, and on
 * a renewal order what was changed. The paid edition's policy, pin, order
 * action and shipping-row note are in Recalcproof_Metabox_Pro (premium/admin/).
 */

defined( 'ABSPATH' ) || exit;

class Recalcproof_Metabox {

	public function boot(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ) );
	}

	public function add(): void {
		add_meta_box( 'recalcproof-subscription', __( 'Recalcproof', 'recalcproof' ), array( $this, 'render_subscription' ), wcs_get_page_screen_id( 'shop_subscription' ), 'side', 'default' );
		add_meta_box( 'recalcproof-renewal', __( 'Recalcproof', 'recalcproof' ), array( $this, 'render_renewal' ), wcs_get_page_screen_id( 'shop_order' ), 'side', 'default' );
	}

	/** @param WP_Post|WC_Order $object */
	public function render_subscription( $object ): void {
		$sub = wcs_get_subscription( $object instanceof WP_Post ? $object->ID : $object->get_id() );

		if ( ! $sub instanceof WC_Subscription ) {
			return;
		}

		echo wp_kses_post( self::subscription_summary( $sub ) );

		$this->subscription_controls( $sub );
	}

	/**
	 * Below the summary. The free edition changes nothing, so it has no fields:
	 * only the price rise, if there is one, and by when the customer has to be told.
	 */
	protected function subscription_controls( WC_Subscription $sub ): void {
		$next = $sub->get_date( 'next_payment' );
		$rise = $next ? Recalcproof_Price_Reader::rise( $sub, (int) strtotime( $next . ' UTC' ) ) : null;

		if ( $rise ) {
			echo '<p><strong>' . esc_html__( 'Price rise:', 'recalcproof' ) . '</strong> ' . esc_html( Recalcproof_Admin::money( $rise['was'], '' ) . ' → ' . Recalcproof_Admin::money( $rise['now'], $rise['currency'] ) . '. ' . Recalcproof_Admin::window_sentence( $rise, time() ) ) . '</p>';
		}

		echo '<p class="description">' . esc_html__( 'Recalcproof\'s free edition changes nothing: to charge a different amount, edit the subscription yourself.', 'recalcproof' ) . '</p>';
	}

	/** What the box says above its fields: the next renewal at today's rates, and the last change. */
	public static function subscription_summary( WC_Subscription $sub ): string {
		if ( $sub->is_manual() ) {
			return '<p>' . esc_html__( 'Manual renewals are repriced at checkout; Recalcproof does not touch them.', 'recalcproof' ) . '</p>';
		}

		// What the renewal will meet on the day: an approval and a sent notice.
		// Both exist only in the paid edition.
		$quote = class_exists( 'Recalcproof_Notices' ) ? Recalcproof_Notices::quote_for( $sub ) : null;
		$plan  = Recalcproof_Recalculator::plan(
			$sub,
			Recalcproof_Environment_Reader::environment(),
			Recalcproof_Environment_Reader::settings(),
			array(
				'quote'         => $quote ? $quote['new_total'] : null,
				'approval_hash' => class_exists( 'Recalcproof_Subscription_Meta' ) ? Recalcproof_Subscription_Meta::approval_hash( $sub ) : '',
			),
			true
		);

		if ( ! $plan ) {
			return '<p>' . esc_html__( 'No renewal is scheduled.', 'recalcproof' ) . '</p>';
		}

		$a   = $plan->to_array();
		$dec = (int) $a['decimals'];
		$m   = static fn( $v ) => Recalcproof_Money::to_decimal( (int) $v, $dec );
		$out = '';

		if ( $a['calculated'] ) {
			$out .= '<p>' . sprintf(
				/* translators: 1: date, 2: total, 3: shipping, 4: tax, 5: stored total */
				esc_html__( 'At today\'s rates, the renewal on %1$s would be %2$s (shipping %3$s, tax %4$s). Stored: %5$s.', 'recalcproof' ),
				esc_html( Recalcproof_Admin::date( (string) $a['next_payment'] ) ),
				'<strong>' . esc_html( $m( $a['new_total'] ) . ' ' . $a['currency'] ) . '</strong>',
				esc_html( $m( $a['new_shipping'] ) ),
				esc_html( $m( $a['new_tax'] ) ),
				esc_html( $m( $a['old_total'] ) )
			) . '</p>';
		}

		// <strong>, not the screen's pill: admin.css loads only on Recalcproof's own page.
		$status = Recalcproof_Messages::status( (string) $a['status'] );
		$reason = Recalcproof_Messages::reason( (string) $a['reason'], (array) $a['detail'] + array( 'currency' => $a['currency'] ), $dec );

		// Without the paid edition there is no Live to speak of.
		if ( ! recalcproof_can_use_paid() ) {
			$status = Recalcproof_Plan::WILL_CHANGE === $a['status'] ? __( 'Would change', 'recalcproof' ) : $status;
			$reason = Recalcproof_Admin::upcoming_reason( $a );
		}

		$out .= '<p><strong>' . esc_html( $status ) . ':</strong> ' . esc_html( $reason ) . '</p>';

		$last = Recalcproof_Log::rows(
			array(
				'subscription_id' => $sub->get_id(),
				'decision'        => 'applied',
			),
			1
		)[0] ?? null;

		if ( $last ) {
			$out .= '<p class="description">' . sprintf(
				/* translators: 1: date, 2: old total, 3: new total */
				esc_html__( 'Last changed %1$s: %2$s to %3$s.', 'recalcproof' ),
				esc_html( Recalcproof_Admin::date( (string) $last['logged_at'] ) ),
				esc_html( $m( $last['old_total'] ) ),
				esc_html( $m( $last['new_total'] ) )
			) . '</p>';
		}

		return $out;
	}

	/** @param WP_Post|WC_Order $object */
	public function render_renewal( $object ): void {
		$order = $object instanceof WP_Post ? wc_get_order( $object->ID ) : $object;

		if ( ! $order instanceof WC_Order || ! function_exists( 'wcs_order_contains_renewal' ) || ! wcs_order_contains_renewal( $order ) ) {
			echo '<p class="description">' . esc_html__( 'Not a subscription renewal.', 'recalcproof' ) . '</p>';

			return;
		}

		echo wp_kses_post( self::renewal_summary( $order ) );
	}

	public static function renewal_summary( WC_Order $order ): string {
		$dec    = (int) wc_get_price_decimals();
		$m      = static fn( $v ) => Recalcproof_Money::to_decimal( (int) $v, $dec );
		$marker = $order->get_meta( Recalcproof_Environment_Reader::APPLIED_META );

		if ( is_array( $marker ) && $marker ) {
			return '<p>' . sprintf(
				/* translators: 1: old total, 2: new total */
				esc_html__( 'Recalculated by Recalcproof: %1$s to %2$s.', 'recalcproof' ),
				esc_html( $m( $marker['old'] ?? 0 ) ),
				'<strong>' . esc_html( $m( $marker['new'] ?? 0 ) ) . '</strong>'
			) . '</p>';
		}

		// The dry run against today's rates belongs to the paid order action.
		if ( ! class_exists( 'Recalcproof_Renewal_Apply' ) || ! self::recalculable( $order ) ) {
			$last = Recalcproof_Log::rows( array( 'renewal_order_id' => $order->get_id() ), 1 )[0] ?? null;

			return $last
				? '<p>' . esc_html( Recalcproof_Messages::decision( (string) $last['decision'] ) . ': ' . Recalcproof_Messages::reason( (string) $last['reason_code'], (array) ( $last['evidence']['detail'] ?? array() ), $dec ) ) . '</p>'
				: '<p class="description">' . esc_html__( 'Recalcproof did not change this renewal.', 'recalcproof' ) . '</p>';
		}

		$r = Recalcproof_Renewal_Apply::for_order( $order, 'admin_recalc', 'user:' . get_current_user_id(), false );

		if ( 'applied' === $r['outcome'] ) {
			return '<p>' . sprintf(
				/* translators: 1: stored total, 2: total at today's rates */
				esc_html__( 'Unpaid. At today\'s rates this renewal would be %2$s instead of %1$s.', 'recalcproof' ),
				esc_html( $m( $r['plan']['old_total'] ) ),
				'<strong>' . esc_html( $m( $r['plan']['new_total'] ) ) . '</strong>'
			) . '</p><p class="description">' . esc_html__( 'To charge that, choose "Recalculate at today\'s rates" under Order actions and update.', 'recalcproof' ) . '</p>';
		}

		return '<p>' . esc_html( Recalcproof_Messages::reason( (string) $r['reason'], (array) $r['detail'], $dec ) ) . '</p>';
	}

	/** Only an unpaid, pending renewal that Recalcproof has not changed yet. */
	public static function recalculable( WC_Order $order ): bool {
		return function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order )
			&& $order->has_status( 'pending' ) && ! $order->is_paid() && '' === (string) $order->get_transaction_id()
			&& ! Recalcproof_Environment_Reader::is_marked( $order->get_meta( Recalcproof_Environment_Reader::APPLIED_META ) );
	}
}
