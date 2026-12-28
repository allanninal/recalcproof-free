<?php
/**
 * "Test this method" (plan 4.4, R-calc-03): does Recalcproof price a shipping
 * method the way checkout does, on this store?
 *
 * Recalcproof prices a renewal from the stored line totals (plan 3.3), and
 * checkout prices from a cart. On a subscription whose product prices have
 * not moved since sign-up the two must agree. Anything that makes them
 * disagree (a plugin filtering rates on cart contents, a method reading
 * something the package does not carry) means Recalcproof would charge a
 * number checkout would not, so that method is refused with
 * calc.mismatch_reference until a check passes again.
 *
 * Results are stored per method instance. A method never checked is not
 * refused: the three core methods are proven by the integration suite, and
 * the check is for stores whose rates other plugins touch.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Conformance {

	public const OPTION = 'recalcproof_conformance';

	public const PASS     = 'pass';
	public const FAIL     = 'fail';
	public const UNTESTED = 'untested';

	/** Subscriptions sampled per check. */
	public const SAMPLES = 5;

	/** @return array{status:string, checked_at?:string, samples?:int, mismatches?:list<array>} */
	public static function result( string $method_key ): array {
		$all = get_option( self::OPTION, array() );

		return is_array( $all ) && isset( $all[ $method_key ] ) && is_array( $all[ $method_key ] ) ? $all[ $method_key ] : array( 'status' => self::UNTESTED );
	}

	public static function failed( string $method_key ): bool {
		return self::FAIL === self::result( $method_key )['status'];
	}

	/**
	 * Price up to SAMPLES subscriptions on this method both ways and store
	 * the verdict. A method with no usable subscription stays untested.
	 *
	 * @param string $method_key method_id:instance_id
	 * @return array The stored result.
	 */
	public static function check( string $method_key, ?int $now = null ): array {
		$samples    = 0;
		$mismatches = array();

		foreach ( self::candidates( $method_key ) as $sub ) {
			$snapshot = Recalcproof_Snapshot_Reader::read( $sub );

			if ( ! $snapshot || ! self::prices_unchanged( $sub ) ) {
				continue;
			}

			$package = Recalcproof_Package_Builder::build( $snapshot );

			if ( $package instanceof Recalcproof_Decision ) {
				continue;
			}

			$ours = self::cost_of( Recalcproof_Rate_Source::offers( $package, (int) $sub->get_customer_id() ), $method_key );
			$cart = self::checkout_cost( $sub, $method_key, $snapshot->decimals() );

			if ( null === $ours || null === $cart ) {
				continue;
			}

			++$samples;

			if ( $ours !== $cart ) {
				$mismatches[] = array(
					'subscription_id' => $sub->get_id(),
					'recalcproof'     => $ours,
					'checkout'        => $cart,
				);
			}

			if ( $samples >= self::SAMPLES ) {
				break;
			}
		}

		$result = array(
			'status'     => 0 === $samples ? self::UNTESTED : ( $mismatches ? self::FAIL : self::PASS ),
			'checked_at' => gmdate( 'Y-m-d H:i:s', $now ?? time() ),
			'samples'    => $samples,
			'mismatches' => $mismatches,
		);

		$all                = get_option( self::OPTION, array() );
		$all                = is_array( $all ) ? $all : array();
		$all[ $method_key ] = $result;
		update_option( self::OPTION, $all, false );

		return $result;
	}

	/** Active, automatic subscriptions on this method instance, newest first. */
	private static function candidates( string $method_key ): array {
		$out = array();

		foreach ( wcs_get_subscriptions(
			array(
				'subscription_status'    => array( 'active' ),
				'subscriptions_per_page' => 50,
			)
		) as $sub ) {
			if ( $sub->is_manual() ) {
				continue;
			}

			$ships = $sub->get_items( 'shipping' );
			$ship  = 1 === count( $ships ) ? reset( $ships ) : null;

			if ( $ship && $ship->get_method_id() . ':' . $ship->get_instance_id() === $method_key ) {
				$out[] = $sub;
			}
		}

		return $out;
	}

	/** Each line's stored subtotal equals today's price times quantity, before tax. */
	private static function prices_unchanged( WC_Subscription $sub ): bool {
		$dec = wc_get_price_decimals();

		foreach ( $sub->get_items( 'line_item' ) as $item ) {
			$product = $item->get_product();

			if ( ! $product ) {
				return false;
			}

			$today  = Recalcproof_Money::to_minor( (string) wc_format_decimal( (string) wc_get_price_excluding_tax( $product, array( 'qty' => $item->get_quantity() ) ), $dec ), $dec );
			$stored = Recalcproof_Money::to_minor( (string) wc_format_decimal( (string) $item->get_subtotal() ), $dec );

			if ( $today !== $stored ) {
				return false;
			}
		}

		return true;
	}

	/** @param Recalcproof_Rate_Offer[] $offers */
	private static function cost_of( array $offers, string $method_key ): ?int {
		foreach ( $offers as $o ) {
			if ( $o->key() === $method_key ) {
				return $o->cost_minor();
			}
		}

		return null;
	}

	/** What a real cart with the same products, quantities and address is offered for this method. */
	private static function checkout_cost( WC_Subscription $sub, string $method_key, int $decimals ): ?int {
		return Recalcproof_Runtime::with_cart(
			static function () use ( $sub, $method_key, $decimals ): ?int {
				$address = $sub->get_address( 'shipping' );
				$address = array_filter( (array) $address ) ? $address : $sub->get_address( 'billing' );

				foreach ( array( 'country', 'state', 'postcode', 'city', 'address_1', 'address_2' ) as $k ) {
					WC()->customer->{ 'set_shipping_' . $k }( (string) ( $address[ $k ] ?? '' ) );
				}

				foreach ( $sub->get_items( 'line_item' ) as $item ) {
					WC()->cart->add_to_cart( (int) $item->get_product_id(), (int) $item->get_quantity(), (int) $item->get_variation_id() );
				}

				WC()->shipping()->reset_shipping();
				WC()->session->__unset( Recalcproof_Rate_Source::SESSION_KEY );
				WC()->cart->calculate_totals();

				foreach ( ( WC()->shipping()->get_packages()[0]['rates'] ?? array() ) as $rate ) {
					if ( $rate->get_method_id() . ':' . $rate->get_instance_id() === $method_key ) {
						return Recalcproof_Money::to_minor( (string) wc_format_decimal( (string) $rate->get_cost() ), $decimals );
					}
				}

				return null;
			}
		);
	}
}
