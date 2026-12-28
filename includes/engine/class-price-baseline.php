<?php
/**
 * What a subscriber last paid for their items and shipping: the baseline a
 * price change is measured against (1.1, price-change plan section 3.1).
 *
 * Taken from the last paid renewal, or the parent order for a subscription
 * that has not renewed yet, and stored once per paid renewal, so a later edit
 * to the subscription is always compared with what was last paid, never with
 * the previous edit.
 *
 * Amounts are minor units before tax. Tax is Recalcproof 1.0's job (the
 * renewal is recalculated at today's rates), so a price change is a change in
 * the items or the shipping the merchant charges, not in what the state adds.
 *
 * Lines are keyed by product and variation, the identity that survives an
 * order being copied into a renewal; the item id does not.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Price_Baseline {

	/** @var array<string,array{product_id:int,variation_id:int,qty:int,subtotal:int,total:int}> */
	private array $lines;
	private int $shipping;
	private string $currency;
	private int $source_order;
	private int $paid_at;

	/**
	 * @param array<string,array{product_id:int,variation_id:int,qty:int,subtotal:int,total:int}> $lines
	 */
	private function __construct( array $lines, int $shipping, string $currency, int $source_order, int $paid_at ) {
		$this->lines        = $lines;
		$this->shipping     = $shipping;
		$this->currency     = $currency;
		$this->source_order = $source_order;
		$this->paid_at      = $paid_at;
	}

	public static function line_key( int $product_id, int $variation_id ): string {
		return $product_id . ':' . $variation_id;
	}

	/**
	 * @param array{lines?:list<array>, shipping?:int, currency?:string, source_order?:int, paid_at?:int} $a
	 *        lines: each with product_id, variation_id, qty, subtotal, total (minor units).
	 * @throws InvalidArgumentException On anything that cannot be a baseline.
	 */
	public static function from_array( array $a ): self {
		$currency = strtoupper( (string) ( $a['currency'] ?? '' ) );

		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			throw new InvalidArgumentException( 'A baseline needs a three-letter currency' );
		}

		$lines = array();

		foreach ( (array) ( $a['lines'] ?? array() ) as $line ) {
			foreach ( array( 'product_id', 'variation_id', 'qty', 'subtotal', 'total' ) as $k ) {
				if ( ! isset( $line[ $k ] ) || ! is_int( $line[ $k ] ) ) {
					throw new InvalidArgumentException( "A baseline line needs an integer {$k}" );
				}
			}

			$key = self::line_key( $line['product_id'], $line['variation_id'] );

			// Two lines of one product (rare, but an admin can add them) add up.
			if ( isset( $lines[ $key ] ) ) {
				$lines[ $key ]['qty']      += $line['qty'];
				$lines[ $key ]['subtotal'] += $line['subtotal'];
				$lines[ $key ]['total']    += $line['total'];
				continue;
			}

			$lines[ $key ] = array_intersect_key( $line, array_flip( array( 'product_id', 'variation_id', 'qty', 'subtotal', 'total' ) ) );
		}

		if ( array() === $lines ) {
			throw new InvalidArgumentException( 'A baseline needs at least one line' );
		}

		ksort( $lines );

		return new self( $lines, (int) ( $a['shipping'] ?? 0 ), $currency, (int) ( $a['source_order'] ?? 0 ), (int) ( $a['paid_at'] ?? 0 ) );
	}

	public function to_array(): array {
		return array(
			'lines'        => array_values( $this->lines ),
			'shipping'     => $this->shipping,
			'currency'     => $this->currency,
			'source_order' => $this->source_order,
			'paid_at'      => $this->paid_at,
		);
	}

	/** @return array<string,array{product_id:int,variation_id:int,qty:int,subtotal:int,total:int}> */
	public function lines(): array {
		return $this->lines;
	}

	public function shipping(): int {
		return $this->shipping;
	}

	public function currency(): string {
		return $this->currency;
	}

	public function source_order(): int {
		return $this->source_order;
	}

	public function paid_at(): int {
		return $this->paid_at;
	}

	/** Items and shipping, before tax. */
	public function total(): int {
		return array_sum( array_column( $this->lines, 'total' ) ) + $this->shipping;
	}
}
