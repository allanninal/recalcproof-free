<?php
/**
 * Which of today's rates is the one this subscription signed up with?
 *
 * Exact method id AND instance id, or nothing. S Test 7 ran the alternatives
 * against real checkout: matching on the method id alone, after the customer
 * moved to another zone or the instance was disabled or deleted, picks a
 * different method's price without any sign that it did; with two flat-rate
 * instances in one zone it is ambiguous. A renewal priced from the wrong
 * method is worse than one not recalculated, so no match is a skip with a
 * reason (calc.no_match), and the scan also reports the method as gone.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Method_Matcher {

	/**
	 * Methods priced on tested evidence (plan 1.2). Everything else is refused,
	 * by name: Table Rate and live carriers were never run, and the block
	 * `pickup_location` was not tested. Unknown means refuse.
	 */
	public const SUPPORTED = array( 'flat_rate', 'free_shipping', 'local_pickup' );

	/**
	 * @param Recalcproof_Rate_Offer[] $offers What WooCommerce offers this package today.
	 * @return Recalcproof_Rate_Offer|Recalcproof_Decision|null The matching offer; a refusal;
	 *         or null when the renewal has no shipping line (tax-only recalculation).
	 */
	public static function match( Recalcproof_Renewal_Snapshot $snapshot, array $offers ) {
		$lines = $snapshot->shipping();

		if ( array() === $lines ) {
			return null;
		}

		if ( count( $lines ) > 1 ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::MULTI_SHIPPING, array( 'lines' => count( $lines ) ) );
		}

		$line = $lines[0];

		if ( ! in_array( $line['method_id'], self::SUPPORTED, true ) ) {
			return Recalcproof_Decision::for_reason( Recalcproof_Reason::METHOD_UNSUPPORTED, array( 'method' => $line['method_id'] ) );
		}

		foreach ( $offers as $offer ) {
			if ( ! $offer instanceof Recalcproof_Rate_Offer ) {
				throw new InvalidArgumentException( 'Offers must be Recalcproof_Rate_Offer objects' );
			}

			if ( $offer->method_id() === $line['method_id'] && $offer->instance_id() === $line['instance_id'] ) {
				return $offer;
			}
		}

		return Recalcproof_Decision::for_reason(
			Recalcproof_Reason::NO_MATCH,
			array(
				'method' => $line['method_id'] . ':' . $line['instance_id'],
				'title'  => $line['title'],
			)
		);
	}
}
