<?php
/**
 * The merchant's choices, store-wide and for one subscription. Immutable.
 *
 * Defaults are the cautious ones (plan 3.5): Preview mode lives in the
 * environment; store policy here is RETAIN until the merchant chooses
 * otherwise, so installing Recalcproof changes no renewal by itself.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Settings {

	/** @var array<string,mixed> */
	private $d;

	private function __construct( array $d ) {
		$this->d = $d;
	}

	/**
	 * @param array{store_policy?:string, recalc_shipping?:bool, recalc_tax?:bool, cap_abs?:?int, cap_pct_bp?:?int,
	 *              cap_decreases?:bool, daily_cap?:?int, notices?:bool, notice_days?:int, excluded_products?:list<int>,
	 *              excluded_methods?:list<string>, price_notices?:bool} $a Caps in minor units; cap_pct_bp in basis points (500 = 5%).
	 */
	public static function from_array( array $a = array() ): self {
		$d = array_replace(
			array(
				'store_policy'      => 'retain',
				'recalc_shipping'   => true,
				'recalc_tax'        => true,
				'cap_abs'           => null,
				'cap_pct_bp'        => null,
				'cap_decreases'     => false,
				'daily_cap'         => null,
				'notices'           => false,
				'notice_days'       => 7,
				'excluded_products' => array(),
				'excluded_methods'  => array(),
				// 1.1: tell customers about a price rise, in their state's window where
				// it has one, and everywhere when notices is on. On by default: where a
				// state asks for the notice, a rise without it is held or warned about.
				'price_notices'     => true,
			),
			$a
		);

		if ( ! in_array( $d['store_policy'], array( 'retain', 'recalculate' ), true ) ) {
			throw new InvalidArgumentException( "Unknown store policy: {$d['store_policy']}" );
		}

		foreach ( array( 'recalc_shipping', 'recalc_tax', 'cap_decreases', 'notices', 'price_notices' ) as $k ) {
			if ( ! is_bool( $d[ $k ] ) ) {
				throw new InvalidArgumentException( "Setting {$k} must be a boolean" );
			}
		}

		foreach ( array( 'cap_abs', 'cap_pct_bp', 'daily_cap' ) as $k ) {
			if ( null !== $d[ $k ] && ( ! is_int( $d[ $k ] ) || $d[ $k ] < 0 ) ) {
				throw new InvalidArgumentException( "Setting {$k} must be null or a non-negative integer" );
			}
		}

		// Shipping without tax cannot be honoured: a new shipping cost changes
		// its own tax, and Recalcproof never hand-edits tax lines (plan 3.3).
		// Settled in Phase 6: the choices are shipping and tax, or tax only.
		if ( $d['recalc_shipping'] && ! $d['recalc_tax'] ) {
			throw new InvalidArgumentException( 'Shipping cannot be recalculated without tax: a new shipping cost changes its tax' );
		}

		// How many days before a renewal its customer is told (plan 3.5).
		if ( ! is_int( $d['notice_days'] ) || $d['notice_days'] < 1 || $d['notice_days'] > 30 ) {
			throw new InvalidArgumentException( 'Setting notice_days must be an integer from 1 to 30' );
		}

		$d['excluded_products'] = array_values( array_map( 'intval', (array) $d['excluded_products'] ) );
		$d['excluded_methods']  = array_values( array_map( 'strval', (array) $d['excluded_methods'] ) );

		return new self( array_intersect_key( $d, array_flip( array( 'store_policy', 'recalc_shipping', 'recalc_tax', 'cap_abs', 'cap_pct_bp', 'cap_decreases', 'daily_cap', 'notices', 'notice_days', 'excluded_products', 'excluded_methods', 'price_notices' ) ) ) );
	}

	/** @return mixed */
	public function get( string $key ) {
		if ( ! array_key_exists( $key, $this->d ) ) {
			throw new InvalidArgumentException( "Unknown setting: {$key}" );
		}

		return $this->d[ $key ];
	}
}
