<?php
/**
 * Minor-unit money handling.
 *
 * Amounts are integers in minor units everywhere inside the plugin. A store's
 * decimals come from WooCommerce (wc_get_price_decimals()) at the edge and are
 * carried with every amount; nothing here assumes two. Floats only appear on
 * the way in, when WooCommerce hands over a float, and on the way out for
 * display.
 *
 * Pure on purpose (no WordPress), so the engine can use it: the engine
 * compares 7370 with 6600, never 73.7 with 66.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Money {

	/**
	 * A decimal amount as minor units.
	 *
	 * WooCommerce stores totals as strings ("73.70"), so a string is parsed
	 * exactly rather than through a float: (int) ( 0.29 * 100 ) is 28. A float
	 * is rounded half away from zero, which is what wc_format_decimal and
	 * Stripe's own conversion do.
	 *
	 * @param string|int|float $amount   "73.70", "-5", 66, 0.29.
	 * @param int              $decimals The store's price decimals, 0 to 4.
	 */
	public static function to_minor( $amount, int $decimals ): int {
		if ( $decimals < 0 || $decimals > 4 ) {
			throw new InvalidArgumentException( "Unsupported decimals: {$decimals}" );
		}

		if ( is_int( $amount ) ) {
			return $amount * ( 10 ** $decimals );
		}

		if ( is_float( $amount ) ) {
			if ( ! is_finite( $amount ) ) {
				throw new InvalidArgumentException( 'Amount is not a finite number' );
			}

			return (int) round( $amount * ( 10 ** $decimals ), 0, PHP_ROUND_HALF_UP );
		}

		$s = trim( (string) $amount );

		if ( '' === $s ) {
			return 0;
		}

		if ( ! preg_match( '/^([+-]?)(\d*)(?:\.(\d*))?$/', $s, $m ) || ( '' === $m[2] && '' === ( $m[3] ?? '' ) ) ) {
			throw new InvalidArgumentException( "Not a decimal amount: {$s}" );
		}

		$sign  = '-' === $m[1] ? -1 : 1;
		$whole = '' === $m[2] ? '0' : $m[2];
		$frac  = $m[3] ?? '';

		// Round on the first dropped digit, half away from zero, like the float path.
		$kept    = str_pad( substr( $frac, 0, $decimals ), $decimals, '0' );
		$dropped = substr( $frac, $decimals, 1 );
		$minor   = (int) $whole * ( 10 ** $decimals ) + ( '' === $kept ? 0 : (int) $kept );

		if ( '' !== $dropped && (int) $dropped >= 5 ) {
			++$minor;
		}

		return $sign * $minor;
	}

	/** Minor units as a plain decimal string: "73.70", "-5.00", "1500" for zero decimals. */
	public static function to_decimal( int $minor, int $decimals ): string {
		if ( $decimals < 0 || $decimals > 4 ) {
			throw new InvalidArgumentException( "Unsupported decimals: {$decimals}" );
		}

		if ( 0 === $decimals ) {
			return (string) $minor;
		}

		$abs  = abs( $minor );
		$unit = 10 ** $decimals;

		return ( $minor < 0 ? '-' : '' ) . intdiv( $abs, $unit ) . '.' . str_pad( (string) ( $abs % $unit ), $decimals, '0', STR_PAD_LEFT );
	}
}
