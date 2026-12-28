<?php
/**
 * What happened, or would happen, to one renewal. Immutable.
 *
 * Every decision carries a catalogue code, so nothing is ever logged as a bare
 * "skipped": a merchant can always read why (plan 4.7, "did not run" is never
 * shown as "no drift").
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Decision {

	public const APPLIED = 'applied';
	public const PREVIEW = 'preview';
	public const SKIP    = 'skip';
	public const PARK    = 'park';
	public const ERROR   = 'error';

	private const KINDS = array( self::APPLIED, self::PREVIEW, self::SKIP, self::PARK, self::ERROR );

	/** @var string */
	private $kind;

	/** @var string */
	private $reason;

	/** @var array<string,scalar|null> */
	private $detail;

	/**
	 * @param array<string,scalar|null> $detail Plain values for the log and the message (gateway id, cap, amount).
	 */
	public function __construct( string $kind, string $reason, array $detail = array() ) {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			throw new InvalidArgumentException( "Unknown decision kind: {$kind}" );
		}

		if ( ! Recalcproof_Reason::exists( $reason ) ) {
			throw new InvalidArgumentException( "Unknown reason code: {$reason}" );
		}

		foreach ( $detail as $key => $value ) {
			if ( ! is_string( $key ) || ! ( null === $value || is_scalar( $value ) ) ) {
				throw new InvalidArgumentException( 'Decision detail must be a flat map of scalars' );
			}
		}

		// "applied" means the renewal changed. A code whose default is a refusal
		// cannot be applied, or the log would say a renewal changed for a reason
		// that means it must not.
		if ( self::APPLIED === $kind && self::APPLIED !== Recalcproof_Reason::all()[ $reason ] ) {
			throw new InvalidArgumentException( "Reason {$reason} cannot be applied" );
		}

		$this->kind   = $kind;
		$this->reason = $reason;
		$this->detail = $detail;
	}

	/** The catalogue's default kind for a code. */
	public static function for_reason( string $reason, array $detail = array() ): self {
		if ( ! Recalcproof_Reason::exists( $reason ) ) {
			throw new InvalidArgumentException( "Unknown reason code: {$reason}" );
		}

		return new self( Recalcproof_Reason::all()[ $reason ], $reason, $detail );
	}

	public function kind(): string {
		return $this->kind;
	}

	public function reason(): string {
		return $this->reason;
	}

	/** @return array<string,scalar|null> */
	public function detail(): array {
		return $this->detail;
	}

	/** Did this leave the renewal exactly as Subscriptions created it? */
	public function leaves_renewal_untouched(): bool {
		return self::APPLIED !== $this->kind;
	}
}
