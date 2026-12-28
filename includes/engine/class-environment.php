<?php
/**
 * The store-wide facts every renewal's eligibility depends on. Immutable.
 *
 * Read once per run by the environment adapter (versions, active plugins,
 * the Subscriptions staging lock, store tax settings), so the engine never
 * asks WordPress itself and a test can state any store in one line.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Environment {

	public const MODE_PREVIEW = 'preview';
	public const MODE_LIVE    = 'live';

	/** @var array<string,mixed> */
	private $d;

	private function __construct( array $d ) {
		$this->d = $d;
	}

	/**
	 * @param array{mode:string, subscriptions_version:string, paid_subscriptions:bool, staging:bool,
	 *              prices_include_tax:bool, tax_plugin:string, multi_currency:string, base_currency:string,
	 *              rate_filters:bool} $a tax_plugin and multi_currency name the active plugin, or ''.
	 */
	public static function from_array( array $a ): self {
		$keys = array( 'mode', 'subscriptions_version', 'paid_subscriptions', 'staging', 'prices_include_tax', 'tax_plugin', 'multi_currency', 'base_currency', 'rate_filters' );

		foreach ( $keys as $k ) {
			if ( ! array_key_exists( $k, $a ) ) {
				throw new InvalidArgumentException( "Environment is missing {$k}" );
			}
		}

		if ( ! in_array( $a['mode'], array( self::MODE_PREVIEW, self::MODE_LIVE ), true ) ) {
			throw new InvalidArgumentException( "Unknown mode: {$a['mode']}" );
		}

		foreach ( array( 'paid_subscriptions', 'staging', 'prices_include_tax', 'rate_filters' ) as $k ) {
			if ( ! is_bool( $a[ $k ] ) ) {
				throw new InvalidArgumentException( "Environment field {$k} must be a boolean" );
			}
		}

		foreach ( array( 'subscriptions_version', 'tax_plugin', 'multi_currency', 'base_currency' ) as $k ) {
			if ( ! is_string( $a[ $k ] ) ) {
				throw new InvalidArgumentException( "Environment field {$k} must be a string" );
			}
		}

		$a['base_currency'] = strtoupper( $a['base_currency'] );

		return new self( array_intersect_key( $a, array_flip( $keys ) ) );
	}

	/**
	 * The same store in another mode. A merchant pressing "Recalculate at
	 * current rates" on one unpaid renewal has asked for that one change,
	 * whatever the store-wide mode says; every other fence still holds.
	 */
	public function with_mode( string $mode ): self {
		return self::from_array( array( 'mode' => $mode ) + $this->d );
	}

	public function mode(): string {
		return $this->d['mode'];
	}

	public function is_live(): bool {
		return self::MODE_LIVE === $this->d['mode'];
	}

	public function subscriptions_version(): string {
		return $this->d['subscriptions_version'];
	}

	/** The paid WooCommerce Subscriptions plugin, not the core library alone (WooPayments bundles core). */
	public function has_paid_subscriptions(): bool {
		return $this->d['paid_subscriptions'];
	}

	public function is_staging(): bool {
		return $this->d['staging'];
	}

	public function prices_include_tax(): bool {
		return $this->d['prices_include_tax'];
	}

	public function tax_plugin(): string {
		return $this->d['tax_plugin'];
	}

	public function multi_currency(): string {
		return $this->d['multi_currency'];
	}

	public function base_currency(): string {
		return $this->d['base_currency'];
	}

	/** Non-core callbacks on woocommerce_package_rates: a warning, decided per method by the conformance check. */
	public function has_rate_filters(): bool {
		return $this->d['rate_filters'];
	}
}
