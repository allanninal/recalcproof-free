<?php
/**
 * The shipping package a renewal would be priced on, built from STORED lines.
 *
 * contents_cost is the sum of the stored line totals, not today's product
 * prices: the renewal charges the stored line, and S Test 3c showed a
 * `[cost]` formula priced from the current product price giving 12.00 where
 * the renewal needs 10.00. The adapter turns this into WooCommerce's package
 * array (product objects, decimal amounts); the engine only decides what goes
 * in it.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Package_Builder {

	/**
	 * @return array{contents:list<array<string,mixed>>, contents_cost:int, destination:array<string,string>,
	 *               applied_coupons:list<string>, decimals:int}|Recalcproof_Decision
	 */
	public static function build( Recalcproof_Renewal_Snapshot $snapshot ) {
		$contents = array();
		$cost     = 0;

		foreach ( $snapshot->lines() as $line ) {
			// A deleted product leaves its shipping class and "needs shipping"
			// flag unknown, so the package cannot be priced honestly.
			if ( ! $line['product_exists'] ) {
				return Recalcproof_Decision::for_reason(
					Recalcproof_Reason::LINE_MISSING,
					array(
						'line'    => $line['id'],
						'product' => $line['product_id'],
					)
				);
			}

			if ( ! $line['needs_shipping'] ) {
				continue;
			}

			$contents[] = array(
				'line_id'           => $line['id'],
				'product_id'        => $line['product_id'],
				'quantity'          => $line['quantity'],
				'line_subtotal'     => $line['subtotal'],
				'line_subtotal_tax' => $line['subtotal_tax'],
				'line_total'        => $line['total'],
				'shipping_class'    => $line['shipping_class'],
			);
			$cost      += $line['total'];
		}

		return array(
			'contents'        => $contents,
			'contents_cost'   => $cost,
			'destination'     => $snapshot->destination(),
			'applied_coupons' => array_column( $snapshot->coupons(), 'code' ),
			'decimals'        => $snapshot->decimals(),
		);
	}
}
