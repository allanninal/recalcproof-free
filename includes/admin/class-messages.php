<?php
/**
 * The sentence a merchant reads for each reason code (plan section 4).
 *
 * The engine stores codes, never prose, because prose needs translating and
 * the engine does not touch WordPress. This is the one map from code to
 * words, shared by every screen and the locked log, so the same refusal
 * reads the same everywhere (plan 4.7).
 *
 * Loaded with or without a licence: the locked screen shows the log too.
 * So it names no engine class, only the code strings, which never change.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Messages {

	/**
	 * @param array<string,scalar|null> $d The decision's detail.
	 * @param int                       $decimals For amounts in the detail.
	 */
	public static function reason( string $code, array $d = array(), int $decimals = 2 ): string {
		$money = static fn( $minor ): string => Recalcproof_Money::to_decimal( (int) $minor, $decimals ) . ( isset( $d['currency'] ) ? ' ' . $d['currency'] : '' );

		switch ( $code ) {
			case 'ok':
				return __( 'Recalculated at today\'s shipping and tax.', 'recalcproof' );
			case 'state.no_licence':
				return __( 'Recalcproof needs an active trial or licence. Renewals are charged at the amounts stored on each subscription until one is active.', 'recalcproof' );
			case 'state.preview_mode':
				return __( 'Preview only: nothing was changed. This is what Live would have done.', 'recalcproof' );
			case 'state.version_fence':
				return __( 'Recalcproof has not been tested with this version of WooCommerce Subscriptions. Recalculation is paused; renewals charge as WooCommerce Subscriptions would.', 'recalcproof' );
			case 'state.staging_site':
				return __( 'This looks like a staging copy. Recalcproof does not apply or email from a copy.', 'recalcproof' );
			case 'state.not_renewal':
				if ( 'total_differs' === ( $d['why'] ?? '' ) ) {
					return __( 'Something else had already changed this renewal\'s total, so Recalcproof left it alone.', 'recalcproof' );
				}

				return __( 'The renewal order was not in a state Recalcproof will change.', 'recalcproof' );
			case 'state.already_applied':
				return __( 'Already recalculated; the earlier entry stands.', 'recalcproof' );
			case 'state.zero_total':
				return __( 'A zero total completes on its own; nothing to recalculate.', 'recalcproof' );
			case 'state.guard':
				return __( 'Not called from a scheduled renewal.', 'recalcproof' );
			case 'gate.manual':
				return __( 'Manual renewals are repriced at checkout.', 'recalcproof' );
			case 'gate.gateway_fixed_amount':
				return sprintf(
					/* translators: %s: payment gateway */
					__( 'This subscription pays through %s, which holds the amount, so it cannot be changed from WooCommerce.', 'recalcproof' ),
					self::gateway( (string) ( $d['gateway'] ?? '' ) )
				);
			case 'gate.gateway_bundled_billing':
				return __( 'The amount is fixed at the payment provider; a changed total would put the renewal on hold.', 'recalcproof' );
			case 'gate.gateway_untested':
				return sprintf(
					/* translators: %s: payment gateway */
					__( 'Not yet tested with %s. Preview only.', 'recalcproof' ),
					self::gateway( (string) ( $d['gateway'] ?? '' ) )
				);
			case 'gate.prepaid_schedule':
				return __( 'This subscription uses a payment schedule Recalcproof does not understand.', 'recalcproof' );
			case 'gate.switched':
				return __( 'Switched subscriptions are not covered yet.', 'recalcproof' );
			case 'gate.multi_shipping':
				return __( 'More than one shipping line; Recalcproof does not guess.', 'recalcproof' );
			case 'gate.currency':
				return __( 'Multi-currency is not supported yet.', 'recalcproof' );
			case 'gate.tax_inclusive':
				return __( 'Your prices include tax. A tax change would move what customers pay, so Recalcproof will not change anything.', 'recalcproof' );
			case 'gate.tax_plugin':
				return __( 'A tax service calculates your tax; Recalcproof cannot reproduce it.', 'recalcproof' );
			case 'gate.rate_filters':
				return __( 'Another plugin changes shipping rates; check each method on the Compatibility tab.', 'recalcproof' );
			case 'calc.method_unsupported':
				return sprintf(
					/* translators: %s: shipping method id */
					__( 'Cannot calculate: %s is not supported.', 'recalcproof' ),
					(string) ( $d['method'] ?? '' )
				);
			case 'calc.no_match':
				if ( 'free_shipping_not_met' === ( $d['rule'] ?? '' ) ) {
					return __( 'This subscription signed up with free shipping and no longer meets the rule. Recalcproof does not pick a paid method for it; that is your call.', 'recalcproof' );
				}

				return __( 'The shipping method this subscription signed up with is no longer offered to this address.', 'recalcproof' );
			case 'calc.mismatch_reference':
				return __( 'This method prices differently here than at checkout, so Recalcproof will not change it.', 'recalcproof' );
			case 'calc.exempt_lost':
				return __( 'Tax-exempt status could not be carried over.', 'recalcproof' );
			case 'calc.coupon_unreadable':
				return __( 'The coupon behind this subscription\'s free shipping could not be read.', 'recalcproof' );
			case 'calc.line_missing':
				return __( 'A product on this subscription has been deleted, so its shipping class and tax are unknown.', 'recalcproof' );
			case 'calc.no_change':
				return __( 'Today\'s shipping and tax come to the same total.', 'recalcproof' );
			case 'policy.pinned':
				return sprintf(
					/* translators: 1: who pinned it, 2: date, 3: reason given */
					__( 'Pinned by %1$s on %2$s: %3$s', 'recalcproof' ),
					self::actor( (string) ( $d['user'] ?? '' ) ),
					(string) ( $d['date'] ?? '' ),
					'' === (string) ( $d['why'] ?? '' ) ? __( 'no reason given', 'recalcproof' ) : (string) $d['why']
				);
			case 'policy.retain':
				return 'toggles' === ( $d['level'] ?? '' )
					? __( 'Policy: recalculate nothing.', 'recalcproof' )
					: __( 'Policy: keep the sign-up amounts.', 'recalcproof' );
			case 'policy.excluded':
				return isset( $d['product'] )
					/* translators: %d: product id */
					? sprintf( __( 'Excluded: product #%d.', 'recalcproof' ), (int) $d['product'] )
					/* translators: %s: shipping method and instance */
					: sprintf( __( 'Excluded: shipping method %s.', 'recalcproof' ), (string) ( $d['method'] ?? '' ) );
			case 'cap.abs':
			case 'cap.pct':
			case 'cap.daily':
				$limit = 'cap.pct' === $code
					? number_format_i18n( ( (int) ( $d['cap_bp'] ?? 0 ) ) / 100, 2 ) . '%'
					: $money( $d['cap'] ?? 0 );

				return sprintf(
					/* translators: 1: the limit, 2: the rise */
					'cap.daily' === $code ? __( 'Over today\'s limit of %1$s for all renewals (this one would rise %2$s). Approve to apply.', 'recalcproof' ) : __( 'Over your limit of %1$s (would rise %2$s). Approve to apply.', 'recalcproof' ),
					$limit,
					$money( $d['delta'] ?? 0 )
				);
			case 'notice.required':
				if ( 'quote_exceeded' === ( $d['why'] ?? '' ) ) {
					return __( 'Even at the shipping the customer was told, today\'s tax would charge more than their notice said. Nothing was raised; the next notice tells them the new amount.', 'recalcproof' );
				}

				return __( 'Waiting for the customer notice before raising this.', 'recalcproof' );
			case 'notice.capped_to_quote':
				return __( 'Rates rose again after the customer was told; charged the amount in their notice.', 'recalcproof' );
			case 'error.exception':
				return __( 'Something went wrong while recalculating; the renewal was left as it was.', 'recalcproof' );
			case 'error.timeout':
				return __( 'Recalculating took too long; the renewal was left as it was.', 'recalcproof' );
			case 'error.memory':
				return __( 'The server was nearly out of memory; the renewal was left as it was.', 'recalcproof' );
			case 'error.no_runtime':
				return __( 'WooCommerce\'s cart could not be started to look up shipping rates.', 'recalcproof' );
			case 'error.write_verify':
				return empty( $d['restored'] )
					? __( 'The change could not be verified or undone. Check this renewal\'s totals before it is charged.', 'recalcproof' )
					: __( 'The change did not save as planned and was undone; the renewal is as it was.', 'recalcproof' );
			case 'error.partial':
				return __( 'Recalcproof stopped part way through this renewal. Check its totals.', 'recalcproof' );
			case 'mode.live':
				return __( 'Switched to Live.', 'recalcproof' );
			case 'mode.preview':
				return __( 'Switched to Preview.', 'recalcproof' );
			case 'settings.saved':
				return __( 'Settings changed.', 'recalcproof' );
			case 'retention.prune':
				return __( 'Old history cleared on schedule.', 'recalcproof' );
			case 'price.no_change':
				return __( 'Nothing rose since the last payment.', 'recalcproof' );
			case 'price.decrease':
				return __( 'The price went down since the last payment; there is nothing to tell the customer.', 'recalcproof' );
			case 'price.currency':
				return __( 'The subscription changed currency since the last payment, so its prices cannot be compared.', 'recalcproof' );
			case 'price.noticed':
				return __( 'The customer was told about this price rise in time, so the new price was charged.', 'recalcproof' );
			case 'price.no_rule':
				return __( 'A price rise no state rule or store setting asks to be told about; the new price was charged.', 'recalcproof' );
			case 'price.not_noticed':
			case 'price.late_notice':
				$told = 'price.late_notice' === $code
					? __( 'The customer was told about this price rise too late for their state.', 'recalcproof' )
					: __( 'The customer was not told about this price rise in time.', 'recalcproof' );

				if ( 'warn' === ( $d['action'] ?? '' ) ) {
					return $told . ' ' . self::hold_why( (string) ( $d['why'] ?? '' ) );
				}

				return $told . ' ' . __( 'The renewal was held at the previous price; the new price applies from the next renewal.', 'recalcproof' );
			case 'price.grandfathered':
				return 'warn' === ( $d['action'] ?? '' )
					? __( 'This subscription is grandfathered.', 'recalcproof' ) . ' ' . self::hold_why( (string) ( $d['why'] ?? '' ) )
					: __( 'Grandfathered: this renewal was held at the previous price.', 'recalcproof' );
			case 'price.consented':
				return __( 'The customer accepted the new price (New York).', 'recalcproof' );
			case 'price.refund_due':
				/* translators: %s: refund amount */
				return sprintf( __( 'Cancelled within 14 days of a raised renewal charged without the customer\'s acceptance (New York): a pro-rata refund of %s is due. Refund it from the renewal order.', 'recalcproof' ), $money( $d['amount'] ?? 0 ) );
			case 'price.refund_marked':
				return __( 'Marked as refunded.', 'recalcproof' );
			case 'grandfather.added':
				return __( 'Grandfathering added.', 'recalcproof' );
			case 'grandfather.removed':
				return __( 'Grandfathering removed.', 'recalcproof' );
			case 'price.notice_due':
				return __( 'Price rise: the customer will be emailed in their state\'s window before this renewal.', 'recalcproof' );
			case 'price.notice_sent':
				return __( 'The customer was emailed about a price rise.', 'recalcproof' );
			case 'price.notice_failed':
				return __( 'The price-change email to the customer could not be sent; it is tried again tomorrow.', 'recalcproof' );
		}

		return $code;
	}

	/** Why a rise that needed holding was charged instead (1.1: hold where Live, warn elsewhere). */
	public static function hold_why( string $why ): string {
		switch ( $why ) {
			case 'preview':
				return __( 'The store is in Preview, so Recalcproof did not hold it and the new price was charged.', 'recalcproof' );
			case 'gateway':
				return __( 'Recalcproof does not change renewals on this payment method, so the new price was charged.', 'recalcproof' );
			case 'lines':
				return __( 'A product or quantity changed, not just a price, so Recalcproof could not hold it and the new price was charged.', 'recalcproof' );
		}

		return __( 'The new price was charged.', 'recalcproof' );
	}

	/** The Upcoming tab's chips (plan 3.8). */
	public static function status( string $status ): string {
		$labels = array(
			'will_change'      => __( 'Will change', 'recalcproof' ),
			'same'             => __( 'Same', 'recalcproof' ),
			'cannot_calculate' => __( 'Cannot calculate', 'recalcproof' ),
			'skipped_gateway'  => __( 'Skipped gateway', 'recalcproof' ),
			'pinned'           => __( 'Pinned', 'recalcproof' ),
			'kept'             => __( 'Kept', 'recalcproof' ),
			'over_cap'         => __( 'Over cap', 'recalcproof' ),
			'needs_notice'     => __( 'Needs notice', 'recalcproof' ),
			'error'            => __( 'Error', 'recalcproof' ),
		);

		return $labels[ $status ] ?? $status;
	}

	/** The log's decision words. */
	public static function decision( string $decision ): string {
		$labels = array(
			'applied' => __( 'Applied', 'recalcproof' ),
			'preview' => __( 'Preview', 'recalcproof' ),
			'skipped' => __( 'Skipped', 'recalcproof' ),
			'parked'  => __( 'Parked', 'recalcproof' ),
			'error'   => __( 'Error', 'recalcproof' ),
			'event'   => __( 'Event', 'recalcproof' ),
		);

		return $labels[ $decision ] ?? $decision;
	}

	/** "user:12" as a display name; "system" and "cli" as words. */
	public static function actor( string $actor ): string {
		if ( 0 === strpos( $actor, 'user:' ) ) {
			$user = get_userdata( (int) substr( $actor, 5 ) );

			return $user ? $user->display_name : $actor;
		}

		return array(
			'system' => __( 'the scheduled renewal', 'recalcproof' ),
			'cli'    => __( 'WP-CLI', 'recalcproof' ),
		)[ $actor ] ?? $actor;
	}

	private static function gateway( string $id ): string {
		$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();

		return isset( $gateways[ $id ] ) ? wp_strip_all_tags( (string) $gateways[ $id ]->get_method_title() ) : ( '' === $id ? __( 'this gateway', 'recalcproof' ) : $id );
	}
}
