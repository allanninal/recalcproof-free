<?php
/**
 * Which checks exist. Registration is explicit, so a check that stops being
 * registered is a visible deletion in a diff (Driftproof's rule).
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Check_Registry {

	/** @var array<string,Recalcproof_Check> */
	private array $checks = array();

	public function register( Recalcproof_Check $check ): void {
		$this->checks[ $check->id() ] = $check;
	}

	/** @return array<string,Recalcproof_Check> */
	public function all(): array {
		return $this->checks;
	}

	public function get( string $id ): ?Recalcproof_Check {
		return $this->checks[ $id ] ?? null;
	}

	/** @return array<string,Recalcproof_Check> */
	public function applicable( Recalcproof_Scan_Context $context ): array {
		return array_filter( $this->checks, static fn( $c ) => $c->applies( $context ) );
	}

	/** @return array<int,string> The ids of checks that could not run, so the screen can say so. */
	public function skipped( Recalcproof_Scan_Context $context ): array {
		return array_keys( array_filter( $this->checks, static fn( $c ) => ! $c->applies( $context ) ) );
	}

	/** The shipped set: money first, then what could not be priced. */
	public static function with_defaults(): self {
		$registry = new self();

		$registry->register( new Recalcproof_Check_Shipping_Drift() );
		$registry->register( new Recalcproof_Check_Tax_Drift() );
		$registry->register( new Recalcproof_Check_Free_Shipping_Flip() );
		$registry->register( new Recalcproof_Check_Method_Gone() );
		$registry->register( new Recalcproof_Check_Cannot_Calculate() );

		if ( function_exists( 'do_action' ) ) {
			/**
			 * Add or remove checks. The registry is passed by handle, so a
			 * listener that forgets to return cannot empty the catalogue.
			 *
			 * @param Recalcproof_Check_Registry $registry
			 */
			do_action( 'recalcproof_register_checks', $registry );
		}

		return $registry;
	}
}
