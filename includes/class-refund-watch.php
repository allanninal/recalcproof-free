<?php
/**
 * New York's pro-rata refund (GBL 527-a(1)(b-1)): a customer charged a raised
 * price without accepting it, who cancels within 14 days of the charge, is owed
 * the unused share back.
 *
 * Both editions run this. A duty the merchant may owe is never paid-only. It
 * records the refund on Recalcproof's own log, which the Notices tab lists. It
 * emails nobody, writes nothing to the order or subscription and moves no money;
 * the paid edition adds its note to the subscription on recalcproof_refund_due.
 *
 * What says a rise was charged, in this order:
 *
 * 1. the paid gate's own record that it let a rise through at this renewal;
 * 2. otherwise (the free edition, a lapsed licence, or a rise the paid edition
 *    could only warn about) the renewal compared with the paid order before it.
 *
 * The second cannot see a rise when there is no earlier order at the recurring
 * price, and cannot know of an acceptance taken outside Recalcproof.
 */

defined( 'ABSPATH' ) || exit;

/*
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- the notices table is the plugin's own.
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- read once per cancel.
 */

final class Recalcproof_Refund_Watch {

	public const DUE = 'price.refund_due';

	public static function boot(): void {
		add_action( 'woocommerce_subscription_status_cancelled', array( __CLASS__, 'on_status' ), 10, 1 );
		add_action( 'woocommerce_subscription_status_pending-cancel', array( __CLASS__, 'on_status' ), 10, 1 );
	}

	/** @param WC_Subscription $sub */
	public static function on_status( $sub ): void {
		try {
			self::on_cancel( $sub );
		} catch ( Throwable $e ) {
			// A cancellation always goes through; what failed is said in the store's log.
			wc_get_logger()->error( 'New York refund check failed: ' . $e->getMessage(), array( 'source' => 'recalcproof' ) );
		}
	}

	/**
	 * A cancel: is a New York pro-rata refund owed? Logged once per renewal.
	 *
	 * @param WC_Subscription $sub
	 * @return array|null The refund-due row written, or null.
	 */
	public static function on_cancel( $sub, ?int $now = null ): ?array {
		if ( ! $sub instanceof WC_Subscription || ! in_array( 'us-ny', Recalcproof_Price_Reader::rules_for( $sub ), true ) ) {
			return null;
		}

		$now     = $now ?? time();
		$renewal = $sub->get_last_order( 'all', 'renewal' );
		$paid    = $renewal instanceof WC_Order ? $renewal->get_date_paid() : null;

		if ( ! $paid ) {
			return null;
		}

		$rows = Recalcproof_Log::rows( array( 'renewal_order_id' => $renewal->get_id() ), 50 );

		if ( array() !== array_filter( $rows, static fn( $r ) => self::DUE === $r['reason_code'] ) ) {
			return null;
		}

		$rise = self::rise_charged( $sub, $renewal, $rows );

		if ( ! $rise || ( $rise['consented_at'] && strtotime( $rise['consented_at'] . ' UTC' ) <= $paid->getTimestamp() ) ) {
			return null;
		}

		$dec     = wc_get_price_decimals();
		$charged = Recalcproof_Money::to_minor( (string) wc_format_decimal( (string) $renewal->get_total() ), $dec );
		$end     = (int) wcs_add_time( (int) $sub->get_billing_interval(), (string) $sub->get_billing_period(), $paid->getTimestamp() );
		$due     = Recalcproof_Price_Gate::ny_refund( $charged, $paid->getTimestamp(), $end, $now );

		if ( ! $due ) {
			return null;
		}

		$row = array(
			'context'          => 'scheduled',
			'actor'            => 'system',
			'decision'         => 'event',
			'reason_code'      => self::DUE,
			'subscription_id'  => $sub->get_id(),
			'renewal_order_id' => $renewal->get_id(),
			'old_total'        => $charged,
			'new_total'        => $due['amount'],
			'currency'         => $sub->get_currency(),
			'notice_id'        => $rise['notice_id'],
			'evidence'         => array(
				'detail' => array(
					'amount'        => $due['amount'],
					'charged'       => $charged,
					'paid_at'       => $paid->getTimestamp(),
					'cancelled_at'  => $now,
					'period_end'    => $end,
					'left'          => $due['left'],
					'period'        => $due['period'],
					'switched'      => $rise['switched'],
					'lines_changed' => $rise['lines_changed'],
				),
			),
		);

		$row['id'] = Recalcproof_Log::write( $row, $now );

		do_action( 'recalcproof_refund_due', $row, $sub, $renewal );

		return $row;
	}

	/**
	 * Did this renewal charge a rise, and did the customer accept it?
	 *
	 * @param list<array> $rows The renewal's log rows.
	 * @return array{notice_id:?int, consented_at:?string, switched:bool, lines_changed:bool}|null
	 */
	private static function rise_charged( WC_Subscription $sub, WC_Order $renewal, array $rows ): ?array {
		$gate = current( array_filter( $rows, static fn( $r ) => 'skipped' === $r['decision'] && in_array( $r['reason_code'], array( Recalcproof_Price_Gate::NOTICED, Recalcproof_Price_Gate::NO_RULE ), true ) ) );

		if ( $gate ) {
			$notice_id = $gate['notice_id'] ? (int) $gate['notice_id'] : null;

			return array(
				'notice_id'     => $notice_id,
				'consented_at'  => $notice_id ? self::consented_at( 'id', $sub->get_id(), (string) $notice_id ) : null,
				'switched'      => false,
				'lines_changed' => false,
			);
		}

		$previous = self::paid_before( $sub, $renewal );
		$base     = $previous ? Recalcproof_Price_Reader::from_order( $previous, $sub ) : null;
		$charged  = Recalcproof_Price_Reader::from_order( $renewal, $sub );

		if ( ! $base || ! $charged ) {
			return null;
		}

		$change = Recalcproof_Price_Change::compare( $base, $charged->to_array() );

		if ( Recalcproof_Price_Change::UP !== $change['kind'] ) {
			return null;
		}

		$switches = $sub->get_related_orders( 'all', array( 'switch' ) );

		return array(
			'notice_id'     => null,
			// A notice for these exact amounts that the customer accepted (the paid edition sent it).
			'consented_at'  => self::consented_at( 'change_hash', $sub->get_id(), (string) $change['hash'] ),
			'switched'      => array() !== array_filter( $switches, static fn( $o ) => $o instanceof WC_Order && $o->is_paid() && $o->get_id() > $previous->get_id() && $o->get_id() < $renewal->get_id() ),
			'lines_changed' => ! Recalcproof_Price_Gate::holdable( $change ),
		);
	}

	/** The paid parent or renewal order before this one. */
	private static function paid_before( WC_Subscription $sub, WC_Order $renewal ): ?WC_Order {
		$orders = $sub->get_related_orders( 'all', array( 'parent', 'renewal' ) );

		krsort( $orders );

		foreach ( $orders as $order ) {
			if ( $order instanceof WC_Order && $order->get_id() < $renewal->get_id() && $order->is_paid() ) {
				return $order;
			}
		}

		return null;
	}

	/** When the notice (by id, or by the amounts it announced) was accepted, or null. */
	private static function consented_at( string $column, int $subscription_id, string $value ): ?string {
		global $wpdb;

		$at = $wpdb->get_var( $wpdb->prepare( 'SELECT consented_at FROM %i WHERE subscription_id = %d AND %i = %s AND consented_at IS NOT NULL ORDER BY consented_at LIMIT 1', Recalcproof_Scan_Store::table( 'notices' ), $subscription_id, $column, $value ) );

		return $at ? (string) $at : null;
	}
}
