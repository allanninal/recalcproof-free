<?php
/**
 * WooCommerce's session, cart and customer, booted once per queue run and
 * swapped in only for the duration of a rate lookup (plan 3.3; spike S-1).
 *
 * Why not boot per renewal: a fresh wc_load_cart() per action leaked about
 * 56 KB each (S Test 3a). Why not boot and leave it: every later action in the
 * batch, including other plugins', would see a cart and a customer, and their
 * shutdown saves would write. So the objects are held privately and only put
 * on WC() inside with_cart(), which restores whatever was there before.
 *
 * Two leaks found by S-1 are closed here:
 * - each rate lookup instantiates shipping-method objects whose constructors
 *   hook themselves in (woocommerce_update_options_shipping_<id>, and Blocks'
 *   PickupLocation on woocommerce_attribute_label), which kept every object
 *   alive: 41.7 KB per lookup. The callbacks a lookup added are removed.
 * - the boot itself registers callbacks on the held objects. They are
 *   detached straight after the boot, so nothing of ours runs outside a
 *   lookup and nothing is saved at shutdown.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Runtime {

	/** Re-boot after this many lookups, so a long run cannot grow without bound (3.3 item 4). */
	public const CEILING = 200;

	/** Refuse a lookup (error.memory) above this share of the memory limit. */
	public const MEMORY_REFUSE = 0.9;

	/** @var array{0:mixed,1:mixed,2:mixed}|null */
	private static $held = null;

	/** @var int */
	private static $lookups = 0;

	/** @var int */
	private static $boots = 0;

	/** @var bool */
	private static $hooked = false;

	/**
	 * Run $fn with the held session, cart and customer on WC(), and put back
	 * whatever was there before, whatever $fn does.
	 *
	 * @throws Recalcproof_Runtime_Exception error.memory or error.no_runtime.
	 * @return mixed What $fn returns.
	 */
	public static function with_cart( callable $fn ) {
		if ( self::memory_share() >= self::MEMORY_REFUSE ) {
			self::teardown();
			throw new Recalcproof_Runtime_Exception( Recalcproof_Reason::MEMORY );
		}

		if ( null === self::$held || self::$lookups >= self::CEILING ) {
			self::teardown();
			self::boot();
		}

		++self::$lookups;
		$prev   = array( WC()->session, WC()->cart, WC()->customer );
		$before = self::callbacks( array( __CLASS__, 'is_shipping_hook' ) );
		[ WC()->session, WC()->cart, WC()->customer ] = self::$held;

		try {
			return $fn();
		} finally {
			self::remove_added( $before, array( __CLASS__, 'is_shipping_hook' ) );
			WC()->shipping()->reset_shipping();

			if ( WC()->cart ) {
				WC()->cart->empty_cart( false );
			}

			// WooCommerce caches a package's rates in the session and serves them
			// again, without running woocommerce_package_rates, for an identical
			// package. Rate_Source always uses package key 0. Unset by name:
			// get_session_data() reads the stored row, not memory, so a loop
			// over it found nothing (t-apply, 2026-11-18).
			if ( WC()->session ) {
				WC()->session->__unset( Recalcproof_Rate_Source::SESSION_KEY );
			}

			[ WC()->session, WC()->cart, WC()->customer ] = $prev;
		}
	}

	/** Drop the held objects. Hooked to the end of a queue run and to shutdown. */
	public static function teardown(): void {
		self::$held    = null;
		self::$lookups = 0;
	}

	/**
	 * Run $fn and remove any shipping-method hook it registered. A rate lookup
	 * is not the only thing that builds shipping-method objects: WooCommerce's
	 * calculate_totals() does too, to read a method's tax status, and each
	 * hooks itself to woocommerce_update_options_shipping_<id> and stays alive
	 * (9 KB per call; slow-scale, 2026-11-18).
	 *
	 * @return mixed What $fn returns.
	 */
	public static function contain( callable $fn ) {
		$before = self::callbacks( array( __CLASS__, 'is_shipping_hook' ) );

		try {
			return $fn();
		} finally {
			self::remove_added( $before, array( __CLASS__, 'is_shipping_hook' ) );
		}
	}

	public static function boots(): int {
		return self::$boots;
	}

	public static function is_shipping_hook( string $name ): bool {
		return 0 === strpos( $name, 'woocommerce_update_options_shipping_' ) || 'woocommerce_attribute_label' === $name;
	}

	private static function boot(): void {
		if ( ! function_exists( 'wc_load_cart' ) ) {
			throw new Recalcproof_Runtime_Exception( Recalcproof_Reason::NO_RUNTIME );
		}

		if ( ! self::$hooked ) {
			add_action( 'action_scheduler_after_process_queue', array( __CLASS__, 'teardown' ) );
			add_action( 'shutdown', array( __CLASS__, 'teardown' ), 0 );
			self::$hooked = true;
		}

		$prev          = array( WC()->session, WC()->cart, WC()->customer );
		$before        = self::callbacks();
		WC()->session  = null;
		WC()->cart     = null;
		WC()->customer = null;

		try {
			wc_load_cart();
			self::$held = array( WC()->session, WC()->cart, WC()->customer );
		} finally {
			// Everything the boot hooked in (shutdown saves, cookie setters, cart
			// listeners) comes out again: the objects are only ever used inside a
			// lookup, and no save may run at shutdown (3.3 item 5).
			self::remove_added( $before );
			[ WC()->session, WC()->cart, WC()->customer ] = $prev;
		}

		++self::$boots;
	}

	/**
	 * Real allocated memory against the limit: PHP enforces memory_limit on the
	 * real figure (memory_get_usage( true )), which runs ahead of the used one.
	 * An unlimited limit (-1, as under WP-CLI) never refuses.
	 */
	private static function memory_share(): float {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		return $limit > 0 ? memory_get_usage( true ) / $limit : 0.0;
	}

	/**
	 * @param callable|null $only A hook-name filter, or null for every hook.
	 * @return array<string,true> "hook|priority|id" for every registered callback.
	 */
	private static function callbacks( ?callable $only = null ): array {
		global $wp_filter;
		$out = array();

		foreach ( $wp_filter as $name => $hook ) {
			if ( $only && ! $only( (string) $name ) ) {
				continue;
			}

			foreach ( $hook->callbacks as $priority => $cbs ) {
				foreach ( array_keys( $cbs ) as $id ) {
					$out[ "{$name}|{$priority}|{$id}" ] = true;
				}
			}
		}

		return $out;
	}

	private static function remove_added( array $before, ?callable $only = null ): void {
		global $wp_filter;

		foreach ( $wp_filter as $name => $hook ) {
			if ( $only && ! $only( (string) $name ) ) {
				continue;
			}

			foreach ( $hook->callbacks as $priority => $cbs ) {
				foreach ( $cbs as $id => $cb ) {
					if ( ! isset( $before[ "{$name}|{$priority}|{$id}" ] ) ) {
						remove_filter( (string) $name, $cb['function'], $priority );
					}
				}
			}
		}
	}
}

/** A runtime failure carrying the reason code to record (error.memory, error.no_runtime). */
final class Recalcproof_Runtime_Exception extends RuntimeException {

	/** @var string */
	private $reason;

	public function __construct( string $reason ) {
		parent::__construct( $reason );
		$this->reason = $reason;
	}

	public function reason(): string {
		return $this->reason;
	}
}
