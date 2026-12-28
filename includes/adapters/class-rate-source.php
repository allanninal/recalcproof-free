<?php
/**
 * What WooCommerce offers a renewal's package today.
 *
 * The package is the engine's (Recalcproof_Package_Builder: stored line
 * totals, never today's product prices), turned into WooCommerce's array
 * with product objects and decimal amounts, and priced by core's own
 * calculate_shipping_for_package(): re-implementing flat-rate formulas would
 * drift from core, and S Test 3b matched a real cart 10/10 this way.
 *
 * Core Free Shipping is NOT taken from WooCommerce here. Its is_available()
 * reads the cart, and the cart in a renewal run is empty, so its answer would
 * be wrong. The engine decides free shipping with E1 (S Test 4, 15/15) from
 * the instance's settings, which free_shipping_settings() reads.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Rate_Source {

	/** The session key WooCommerce caches package 0's rates under; every lookup here is package 0. */
	public const SESSION_KEY = 'shipping_for_package_0';

	/**
	 * @param array $package Recalcproof_Package_Builder::build() output.
	 * @return Recalcproof_Rate_Offer[] Paid methods only; free_shipping is decided by the engine.
	 */
	public static function offers( array $package, int $customer_id = 0 ): array {
		$wc_package = self::to_wc_package( $package, $customer_id );

		return Recalcproof_Runtime::with_cart(
			static function () use ( $wc_package, $package ): array {
				WC()->shipping()->reset_shipping();
				// Every lookup is a fresh one, so a filter on the rates runs each time.
				WC()->session->__unset( self::SESSION_KEY );
				$result = WC()->shipping()->calculate_shipping_for_package( $wc_package, 0 );
				$offers = array();

				foreach ( (array) ( $result['rates'] ?? array() ) as $rate ) {
					/** @var WC_Shipping_Rate $rate */
					if ( 'free_shipping' === $rate->get_method_id() ) {
						continue;
					}

					$offers[] = new Recalcproof_Rate_Offer(
						(string) $rate->get_method_id(),
						(int) $rate->get_instance_id(),
						Recalcproof_Money::to_minor( (string) wc_format_decimal( (string) $rate->get_cost() ), (int) $package['decimals'] ),
						(string) $rate->get_label()
					);
				}

				return $offers;
			}
		);
	}

	/**
	 * A free_shipping instance's settings, with min_amount in minor units, for
	 * Recalcproof_Free_Shipping_Rule. Null when the instance is gone or disabled.
	 *
	 * @return array{requires:string,min_amount:int,ignore_discounts:bool}|null
	 */
	public static function free_shipping_settings( int $instance_id, int $decimals ): ?array {
		$method = WC_Shipping_Zones::get_shipping_method( $instance_id );

		if ( ! $method || 'free_shipping' !== $method->id || 'yes' !== $method->enabled ) {
			return null;
		}

		return array(
			'requires'         => (string) $method->get_option( 'requires', '' ),
			'min_amount'       => Recalcproof_Money::to_minor( (string) wc_format_decimal( (string) $method->get_option( 'min_amount', '0' ) ), $decimals ),
			'ignore_discounts' => 'yes' === $method->get_option( 'ignore_discounts', 'no' ),
		);
	}

	/**
	 * Does this flat-rate instance price by weight? v1 refuses `[weight]`
	 * formulas: S could not test weight-based pricing (plan 1.2).
	 */
	public static function uses_weight_formula( int $instance_id ): bool {
		$method = WC_Shipping_Zones::get_shipping_method( $instance_id );

		if ( ! $method || 'flat_rate' !== $method->id ) {
			return false;
		}

		foreach ( (array) $method->instance_settings as $key => $value ) {
			if ( ( 'cost' === $key || 0 === strpos( (string) $key, 'class_cost_' ) || 'no_class_cost' === $key ) && false !== stripos( (string) $value, '[weight' ) ) {
				return true;
			}
		}

		return false;
	}

	/** The engine's package as WooCommerce's: product objects, decimal amounts, the customer. */
	public static function to_wc_package( array $package, int $customer_id = 0 ): array {
		$dec      = (int) $package['decimals'];
		$contents = array();
		$subtotal = 0;

		foreach ( $package['contents'] as $line ) {
			$product = wc_get_product( (int) $line['product_id'] );

			if ( ! $product ) {
				continue;
			}

			$key              = md5( 'recalcproof' . $line['line_id'] );
			$contents[ $key ] = array(
				'key'               => $key,
				'product_id'        => $product->get_parent_id() ?: $product->get_id(),
				'variation_id'      => $product->get_parent_id() ? $product->get_id() : 0,
				'variation'         => array(),
				'quantity'          => (int) $line['quantity'],
				'data'              => $product,
				'data_hash'         => function_exists( 'wc_get_cart_item_data_hash' ) ? wc_get_cart_item_data_hash( $product ) : md5( (string) $product->get_id() ),
				'line_tax_data'     => array(
					'subtotal' => array(),
					'total'    => array(),
				),
				'line_subtotal'     => (float) Recalcproof_Money::to_decimal( (int) $line['line_subtotal'], $dec ),
				'line_subtotal_tax' => (float) Recalcproof_Money::to_decimal( (int) $line['line_subtotal_tax'], $dec ),
				'line_total'        => (float) Recalcproof_Money::to_decimal( (int) $line['line_total'], $dec ),
				'line_tax'          => 0.0,
			);
			$subtotal        += (int) $line['line_subtotal'] + ( wc_prices_include_tax() ? (int) $line['line_subtotal_tax'] : 0 );
		}

		$d = $package['destination'];

		return array(
			'contents'        => $contents,
			'contents_cost'   => (float) Recalcproof_Money::to_decimal( (int) $package['contents_cost'], $dec ),
			'applied_coupons' => $package['applied_coupons'],
			'user'            => array( 'ID' => $customer_id ),
			'destination'     => array(
				'country'   => $d['country'],
				'state'     => $d['state'],
				'postcode'  => $d['postcode'],
				'city'      => $d['city'],
				'address'   => '',
				'address_1' => '',
				'address_2' => '',
			),
			'cart_subtotal'   => (float) Recalcproof_Money::to_decimal( $subtotal, $dec ),
		);
	}
}
