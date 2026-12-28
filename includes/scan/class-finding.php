<?php
/**
 * One renewal whose stored amounts are not what today's rates would charge, or
 * one renewal Recalcproof could not price.
 *
 * Evidence, never an instruction: what happens at the renewal is the engine's
 * decision, made again on the day with the numbers of the day.
 *
 * `money_minor` is the amount at stake on the NEXT renewal (new minus stored,
 * signed: negative is over-collection), and `annual_minor` the same over a year
 * of the subscription's own schedule. A check that cannot put a number on its
 * finding passes 0 rather than guessing.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Finding {

	/**
	 * S1 money is moving wrongly now. S2 a customer is affected at the next
	 * renewal. S3 the amounts are wrong but nothing is failing. S4 coverage and
	 * information.
	 */
	public const S1 = 'S1';
	public const S2 = 'S2';
	public const S3 = 'S3';
	public const S4 = 'S4';

	/**
	 * @param array<string,scalar|null> $evidence Flat, printable, nothing secret or personal.
	 */
	public function __construct(
		public readonly string $check_id,
		public readonly string $severity,
		public readonly string $summary,
		public readonly int $subscription_id,
		public readonly int $money_minor = 0,
		public readonly int $annual_minor = 0,
		public readonly string $currency = '',
		public readonly array $evidence = array()
	) {
		if ( ! in_array( $severity, array( self::S1, self::S2, self::S3, self::S4 ), true ) ) {
			throw new InvalidArgumentException( "Unknown severity: {$severity}" );
		}
	}

	/**
	 * The same drift on the same subscription next week has the same
	 * fingerprint, whatever the amount, so "new since the last scan" works and
	 * a rate that moves again is the same finding, not a second one.
	 */
	public function fingerprint(): string {
		return substr( md5( $this->check_id . '|' . $this->subscription_id ), 0, 16 );
	}

	/**
	 * From a stored row. Columns arrive as strings; evidence as JSON or an
	 * array. The fingerprint is derived, never read from the row.
	 *
	 * @param array<string,mixed> $row
	 */
	public static function from_row( array $row ): self {
		$evidence = $row['evidence'] ?? array();

		if ( is_string( $evidence ) ) {
			$evidence = json_decode( $evidence, true );
		}

		return new self(
			check_id: (string) ( $row['check_id'] ?? '' ),
			severity: (string) ( $row['severity'] ?? self::S4 ),
			summary: (string) ( $row['summary'] ?? '' ),
			subscription_id: (int) ( $row['subscription_id'] ?? 0 ),
			money_minor: (int) ( $row['money_minor'] ?? 0 ),
			annual_minor: (int) ( $row['annual_minor'] ?? 0 ),
			currency: (string) ( $row['currency'] ?? '' ),
			evidence: is_array( $evidence ) ? $evidence : array()
		);
	}

	/** @return array<string,mixed> */
	public function to_array(): array {
		return array(
			'check_id'        => $this->check_id,
			'severity'        => $this->severity,
			'summary'         => $this->summary,
			'subscription_id' => $this->subscription_id,
			'money_minor'     => $this->money_minor,
			'annual_minor'    => $this->annual_minor,
			'currency'        => $this->currency,
			'evidence'        => $this->evidence,
			'fingerprint'     => $this->fingerprint(),
		);
	}
}
