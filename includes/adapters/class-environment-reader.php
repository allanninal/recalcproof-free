<?php
/**
 * The store as the engine needs to see it: Recalcproof_Environment, the
 * merchant's Recalcproof_Settings, and one subscription's policy and pin.
 *
 * Detection of third-party tax services and multi-currency plugins is by the
 * classes and options each is known to define. The lists are [U]: written
 * from each plugin's public code, not yet run against every one. Both are
 * filterable, so a store can name one we miss; anything named refuses.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Environment_Reader {

	public const MODE_OPTION     = 'recalcproof_mode';
	public const SETTINGS_OPTION = 'recalcproof_settings';
	public const POLICY_META     = '_recalcproof_policy';
	public const PIN_META        = '_recalcproof_pin';

	/** Set on a renewal order the paid edition recalculated. */
	public const APPLIED_META = '_recalcproof_applied';

	/**
	 * Whether a marker meta on a renewal order is set, given what get_meta()
	 * answered. The paid edition stores an array, which must not be cast to a
	 * string to ask; '' is what get_meta() answers when there is none.
	 *
	 * @param mixed $meta
	 */
	public static function is_marked( $meta ): bool {
		return is_array( $meta ) || '' !== (string) $meta;
	}

	/** Class or function => the name shown on the Compatibility tab. */
	private const TAX_SERVICES = array(
		'WC_AvaTax_Loader'              => 'AvaTax',
		'WC_Taxjar'                     => 'TaxJar',
		'TaxJar_WC_Plugin'              => 'TaxJar',
		'WC_Quaderno'                   => 'Quaderno',
		'Quaderno_Loader'               => 'Quaderno',
		'WC_Connect_TaxJar_Integration' => 'WooCommerce Tax',
	);

	private const CURRENCY_PLUGINS = array(
		'WOOCS'                       => 'FOX Currency Switcher',
		'woocommerce_wpml'            => 'WPML Multicurrency',
		'WC_Aelia_CurrencySwitcher'   => 'Aelia Currency Switcher',
		'WOOMULTI_CURRENCY_Data'      => 'CURCY',
		'WOOMULTI_CURRENCY_F_Data'    => 'CURCY',
		'Yay_Currency\\Engine\\Hooks' => 'YayCurrency',
	);

	public static function environment(): Recalcproof_Environment {
		// Without a licence nothing is applied, whatever a paid install left in
		// the option, so the screens must not say Live.
		$mode = recalcproof_can_use_paid() ? get_option( self::MODE_OPTION, Recalcproof_Environment::MODE_PREVIEW ) : Recalcproof_Environment::MODE_PREVIEW;

		return Recalcproof_Environment::from_array(
			array(
				'mode'                  => Recalcproof_Environment::MODE_LIVE === $mode ? $mode : Recalcproof_Environment::MODE_PREVIEW,
				'subscriptions_version' => self::subscriptions_version(),
				'paid_subscriptions'    => class_exists( 'WC_Subscriptions' ) && '' !== self::subscriptions_version(),
				'staging'               => self::is_staging(),
				'prices_include_tax'    => function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax(),
				'tax_plugin'            => self::first_present( self::TAX_SERVICES, 'recalcproof_tax_plugin', 'yes' === get_option( 'wc_connect_taxes_enabled' ) ? 'WooCommerce Tax' : '' ),
				'multi_currency'        => self::first_present( self::CURRENCY_PLUGINS, 'recalcproof_multi_currency' ),
				'base_currency'         => (string) get_option( 'woocommerce_currency', 'USD' ),
				'rate_filters'          => array() !== self::rate_filters(),
			)
		);
	}

	/**
	 * Stored settings, or the cautious defaults when the option is missing or
	 * unreadable. A broken option must never become "recalculate everything".
	 */
	public static function settings(): Recalcproof_Settings {
		// The free edition has no policy screen and changes nothing, so it prices
		// every renewal at today's rates: shipping and tax, no limits. A stored
		// policy belongs to the paid edition and is left as it is.
		if ( ! recalcproof_can_use_paid() ) {
			return Recalcproof_Settings::from_array(
				array(
					'store_policy'  => 'recalculate',
					'price_notices' => false,
				)
			);
		}

		$stored = get_option( self::SETTINGS_OPTION, array() );

		try {
			return Recalcproof_Settings::from_array( is_array( $stored ) ? $stored : array() );
		} catch ( InvalidArgumentException $e ) {
			return Recalcproof_Settings::from_array();
		}
	}

	/** @return array{policy:string, pin:?array{user:string,date:string,reason:string}} */
	public static function subscription( WC_Subscription $sub ): array {
		$policy = (string) $sub->get_meta( self::POLICY_META );
		$pin    = $sub->get_meta( self::PIN_META );

		return array(
			'policy' => in_array( $policy, array( 'retain', 'recalculate' ), true ) ? $policy : 'inherit',
			'pin'    => is_array( $pin ) && $pin ? array(
				'user'   => (string) ( $pin['user'] ?? '' ),
				'date'   => (string) ( $pin['date'] ?? '' ),
				'reason' => (string) ( $pin['reason'] ?? '' ),
			) : null,
		);
	}

	public static function subscriptions_version(): string {
		return class_exists( 'WC_Subscriptions' ) && isset( WC_Subscriptions::$version ) ? (string) WC_Subscriptions::$version : '';
	}

	/**
	 * Subscriptions' own duplicate-site lock, or any environment type other
	 * than production. A clone must never apply or email (plan 3.9).
	 */
	public static function is_staging(): bool {
		$staging = ( class_exists( 'WCS_Staging' ) && WCS_Staging::is_duplicate_site() )
			|| ( function_exists( 'wp_get_environment_type' ) && 'production' !== wp_get_environment_type() );

		/**
		 * Treat this site as production. For a test site that should behave
		 * like a live store; never set on a copy of one.
		 *
		 * @param bool $staging
		 */
		return (bool) apply_filters( 'recalcproof_is_staging', $staging );
	}

	/**
	 * Callbacks on woocommerce_package_rates defined outside WooCommerce. A
	 * warning on the Compatibility tab, not a refusal (plan 4.3).
	 *
	 * @return list<string> Where each is defined, relative to the plugins directory.
	 */
	public static function rate_filters(): array {
		global $wp_filter;

		$out  = array();
		$hook = $wp_filter['woocommerce_package_rates'] ?? null;

		if ( ! $hook instanceof WP_Hook ) {
			return $out;
		}

		$wc = defined( 'WC_ABSPATH' ) ? wp_normalize_path( WC_ABSPATH ) : '';

		foreach ( $hook->callbacks as $callbacks ) {
			foreach ( $callbacks as $cb ) {
				$file = self::defined_in( $cb['function'] );

				if ( '' === $file || ( '' !== $wc && str_starts_with( $file, $wc ) ) ) {
					continue;
				}

				$out[] = str_replace( wp_normalize_path( WP_PLUGIN_DIR ) . '/', '', $file );
			}
		}

		return array_values( array_unique( $out ) );
	}

	private static function defined_in( $fn ): string {
		try {
			if ( is_array( $fn ) && 2 === count( $fn ) ) {
				$r = new ReflectionMethod( is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0], (string) $fn[1] );
			} elseif ( is_string( $fn ) && str_contains( $fn, '::' ) ) {
				$r = new ReflectionMethod( $fn );
			} elseif ( $fn instanceof Closure || is_string( $fn ) ) {
				$r = new ReflectionFunction( $fn );
			} elseif ( is_object( $fn ) && method_exists( $fn, '__invoke' ) ) {
				$r = new ReflectionMethod( $fn, '__invoke' );
			} else {
				return '';
			}
		} catch ( ReflectionException $e ) {
			return '';
		}

		return wp_normalize_path( (string) $r->getFileName() );
	}

	/** The first known plugin present, as filtered; '' for none. */
	private static function first_present( array $known, string $filter, string $found = '' ): string {
		foreach ( $known as $symbol => $name ) {
			if ( '' !== $found ) {
				break;
			}

			if ( class_exists( $symbol, false ) || isset( $GLOBALS[ $symbol ] ) ) {
				$found = $name;
			}
		}

		return (string) apply_filters( $filter, $found ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- recalcproof_tax_plugin or recalcproof_multi_currency.
	}

	/** Every shipping method instance, with Recalcproof's verdict on it. */
	public static function shipping_methods(): array {
		$zones = array_merge( array( new WC_Shipping_Zone( 0 ) ), array_map( static fn( $z ) => new WC_Shipping_Zone( (int) $z['id'] ), WC_Shipping_Zones::get_zones() ) );
		$rows  = array();

		foreach ( $zones as $zone ) {
			foreach ( $zone->get_shipping_methods( false ) as $m ) {
				$supported = in_array( $m->id, Recalcproof_Method_Matcher::SUPPORTED, true );

				if ( $supported && 'flat_rate' === $m->id && Recalcproof_Rate_Source::uses_weight_formula( (int) $m->instance_id ) ) {
					$supported = false;
				}

				$rows[] = array(
					'zone'        => $zone->get_zone_name(),
					'instance'    => (int) $m->instance_id,
					'method'      => $m->id,
					'title'       => $m->get_title(),
					'enabled'     => 'yes' === $m->enabled ? 'yes' : 'no',
					'recalcproof' => $supported ? 'supported' : 'refused',
				);
			}
		}

		return $rows;
	}
}
