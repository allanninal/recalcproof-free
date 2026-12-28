<?php
/**
 * Everything the engine may know about one subscription's next renewal. Immutable.
 *
 * Built by the snapshot reader (an adapter) from STORED order lines through
 * CRUD, and from fixtures in the unit suite. The engine reads nothing else:
 * no product prices, no live cart, no clock. Stored line totals are the truth,
 * because the renewal charges the stored line (S Test 3c: a formula priced
 * from the current product price gives 12.00 where the renewal needs 10.00).
 *
 * Amounts are minor units in the snapshot's currency at its decimals.
 * from_array() is the only constructor and validates every field, so an
 * engine function can trust a snapshot it is given.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Renewal_Snapshot {

	/** @var array<string,mixed> */
	private $d;

	private function __construct( array $d ) {
		$this->d = $d;
	}

	/**
	 * @param array<string,mixed> $a {
	 *     subscription_id: int, currency: string, decimals: int, next_payment: string (UTC, Y-m-d H:i:s),
 *     billing_period: day|week|month|year, billing_interval: int (1 or more),
	 *     lines: list<{id:int, product_id:int, quantity:int, subtotal:int, subtotal_tax:int, total:int, tax_class:string,
	 *                  shipping_class:string, needs_shipping:bool, product_exists:bool}>,
	 *     shipping: list<{id:int, method_id:string, instance_id:int, title:string, total:int, taxes:int}>,
	 *     coupons: list<{code:string, discount:int, free_shipping:bool, readable:bool}>,
	 *     destination: {country:string, state:string, postcode:string, city:string},
	 *     flags: {vat_exempt:bool, prices_include_tax:bool, manual:bool, switched:bool, unknown_schedule:bool},
	 *     gateway: {id:string, supports_amount_changes:bool, provider_billed:bool},
	 *     totals: {total:int, shipping:int, shipping_tax:int, cart_tax:int, discount:int, discount_tax:int}
	 * }
	 */
	public static function from_array( array $a ): self {
		$int  = static function ( $v, string $k, bool $nonneg = true ): int {
			if ( ! is_int( $v ) || ( $nonneg && $v < 0 ) ) {
				throw new InvalidArgumentException( "Snapshot field {$k} must be a" . ( $nonneg ? ' non-negative' : 'n' ) . ' integer' );
			}

			return $v;
		};
		$str  = static function ( $v, string $k ): string {
			if ( ! is_string( $v ) ) {
				throw new InvalidArgumentException( "Snapshot field {$k} must be a string" );
			}

			return $v;
		};
		$bool = static function ( $v, string $k ): bool {
			if ( ! is_bool( $v ) ) {
				throw new InvalidArgumentException( "Snapshot field {$k} must be a boolean" );
			}

			return $v;
		};
		$need = static function ( array $from, array $keys, string $what ): void {
			foreach ( $keys as $k ) {
				if ( ! array_key_exists( $k, $from ) ) {
					throw new InvalidArgumentException( "Snapshot {$what} is missing {$k}" );
				}
			}
		};

		$need( $a, array( 'subscription_id', 'currency', 'decimals', 'next_payment', 'billing_period', 'billing_interval', 'lines', 'shipping', 'coupons', 'destination', 'flags', 'gateway', 'totals' ), 'root' );

		$d = array(
			'subscription_id'  => $int( $a['subscription_id'], 'subscription_id' ),
			'currency'         => strtoupper( $str( $a['currency'], 'currency' ) ),
			'decimals'         => $int( $a['decimals'], 'decimals' ),
			'next_payment'     => $str( $a['next_payment'], 'next_payment' ),
			'billing_period'   => $str( $a['billing_period'], 'billing_period' ),
			'billing_interval' => $int( $a['billing_interval'], 'billing_interval' ),
		);

		if ( ! in_array( $d['billing_period'], array( 'day', 'week', 'month', 'year' ), true ) || $d['billing_interval'] < 1 ) {
			throw new InvalidArgumentException( 'Snapshot billing_period must be day, week, month or year, with an interval of 1 or more' );
		}

		if ( ! preg_match( '/^[A-Z]{3}$/', $d['currency'] ) ) {
			throw new InvalidArgumentException( 'Snapshot currency must be a three-letter code' );
		}

		if ( $d['decimals'] > 4 ) {
			throw new InvalidArgumentException( 'Snapshot decimals must be 0 to 4' );
		}

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $d['next_payment'] ) ) {
			throw new InvalidArgumentException( 'Snapshot next_payment must be Y-m-d H:i:s' );
		}

		$d['lines'] = array();
		foreach ( (array) $a['lines'] as $i => $l ) {
			$need( $l, array( 'id', 'product_id', 'quantity', 'subtotal', 'subtotal_tax', 'total', 'tax_class', 'shipping_class', 'needs_shipping', 'product_exists' ), "line {$i}" );
			$d['lines'][] = array(
				'id'             => $int( $l['id'], 'line.id' ),
				'product_id'     => $int( $l['product_id'], 'line.product_id' ),
				'quantity'       => $int( $l['quantity'], 'line.quantity' ),
				'subtotal'       => $int( $l['subtotal'], 'line.subtotal' ),
				'subtotal_tax'   => $int( $l['subtotal_tax'], 'line.subtotal_tax' ),
				'total'          => $int( $l['total'], 'line.total' ),
				'tax_class'      => $str( $l['tax_class'], 'line.tax_class' ),
				'shipping_class' => $str( $l['shipping_class'], 'line.shipping_class' ),
				'needs_shipping' => $bool( $l['needs_shipping'], 'line.needs_shipping' ),
				'product_exists' => $bool( $l['product_exists'], 'line.product_exists' ),
			);
		}

		$d['shipping'] = array();
		foreach ( (array) $a['shipping'] as $i => $s ) {
			$need( $s, array( 'id', 'method_id', 'instance_id', 'title', 'total', 'taxes' ), "shipping line {$i}" );
			$d['shipping'][] = array(
				'id'          => $int( $s['id'], 'shipping.id' ),
				'method_id'   => $str( $s['method_id'], 'shipping.method_id' ),
				'instance_id' => $int( $s['instance_id'], 'shipping.instance_id' ),
				'title'       => $str( $s['title'], 'shipping.title' ),
				'total'       => $int( $s['total'], 'shipping.total' ),
				'taxes'       => $int( $s['taxes'], 'shipping.taxes' ),
			);
		}

		$d['coupons'] = array();
		foreach ( (array) $a['coupons'] as $i => $c ) {
			$need( $c, array( 'code', 'discount', 'free_shipping', 'readable' ), "coupon {$i}" );
			$d['coupons'][] = array(
				'code'          => $str( $c['code'], 'coupon.code' ),
				'discount'      => $int( $c['discount'], 'coupon.discount' ),
				'free_shipping' => $bool( $c['free_shipping'], 'coupon.free_shipping' ),
				'readable'      => $bool( $c['readable'], 'coupon.readable' ),
			);
		}

		$need( $a['destination'], array( 'country', 'state', 'postcode', 'city' ), 'destination' );
		$d['destination'] = array();
		foreach ( array( 'country', 'state', 'postcode', 'city' ) as $k ) {
			$d['destination'][ $k ] = $str( $a['destination'][ $k ], "destination.{$k}" );
		}

		$need( $a['flags'], array( 'vat_exempt', 'prices_include_tax', 'manual', 'switched', 'unknown_schedule' ), 'flags' );
		$d['flags'] = array();
		foreach ( array( 'vat_exempt', 'prices_include_tax', 'manual', 'switched', 'unknown_schedule' ) as $k ) {
			$d['flags'][ $k ] = $bool( $a['flags'][ $k ], "flags.{$k}" );
		}

		$need( $a['gateway'], array( 'id', 'supports_amount_changes', 'provider_billed' ), 'gateway' );
		$d['gateway'] = array(
			'id'                      => $str( $a['gateway']['id'], 'gateway.id' ),
			'supports_amount_changes' => $bool( $a['gateway']['supports_amount_changes'], 'gateway.supports_amount_changes' ),
			'provider_billed'         => $bool( $a['gateway']['provider_billed'], 'gateway.provider_billed' ),
		);

		$need( $a['totals'], array( 'total', 'shipping', 'shipping_tax', 'cart_tax', 'discount', 'discount_tax' ), 'totals' );
		$d['totals'] = array();
		foreach ( array( 'total', 'shipping', 'shipping_tax', 'cart_tax', 'discount', 'discount_tax' ) as $k ) {
			$d['totals'][ $k ] = $int( $a['totals'][ $k ], "totals.{$k}" );
		}

		return new self( $d );
	}

	public function subscription_id(): int {
		return $this->d['subscription_id'];
	}

	public function currency(): string {
		return $this->d['currency'];
	}

	public function decimals(): int {
		return $this->d['decimals'];
	}

	/** The renewal this snapshot is for; quotes and the applied marker are keyed on it. */
	public function next_payment(): string {
		return $this->d['next_payment'];
	}

	public function billing_period(): string {
		return $this->d['billing_period'];
	}

	public function billing_interval(): int {
		return $this->d['billing_interval'];
	}

	/** @return list<array<string,mixed>> */
	public function lines(): array {
		return $this->d['lines'];
	}

	/** @return list<array<string,mixed>> */
	public function shipping(): array {
		return $this->d['shipping'];
	}

	/** @return list<array<string,mixed>> */
	public function coupons(): array {
		return $this->d['coupons'];
	}

	/** @return array<string,string> */
	public function destination(): array {
		return $this->d['destination'];
	}

	public function flag( string $name ): bool {
		if ( ! array_key_exists( $name, $this->d['flags'] ) ) {
			throw new InvalidArgumentException( "Unknown snapshot flag: {$name}" );
		}

		return $this->d['flags'][ $name ];
	}

	/** @return array{id:string,supports_amount_changes:bool,provider_billed:bool} */
	public function gateway(): array {
		return $this->d['gateway'];
	}

	public function total( string $which = 'total' ): int {
		if ( ! array_key_exists( $which, $this->d['totals'] ) ) {
			throw new InvalidArgumentException( "Unknown snapshot total: {$which}" );
		}

		return $this->d['totals'][ $which ];
	}
}
