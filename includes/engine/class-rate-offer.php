<?php
/**
 * One shipping rate WooCommerce offers for a package today. Immutable.
 *
 * Identified by method id AND instance id: S Test 7 showed that matching on
 * the method id alone silently prices the renewal at another zone's flat rate.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Rate_Offer {

	/** @var string */
	private $method_id;

	/** @var int */
	private $instance_id;

	/** @var int */
	private $cost_minor;

	/** @var string */
	private $label;

	public function __construct( string $method_id, int $instance_id, int $cost_minor, string $label = '' ) {
		if ( '' === $method_id ) {
			throw new InvalidArgumentException( 'A rate needs a method id' );
		}

		if ( $instance_id < 0 || $cost_minor < 0 ) {
			throw new InvalidArgumentException( 'Instance id and cost cannot be negative' );
		}

		$this->method_id   = $method_id;
		$this->instance_id = $instance_id;
		$this->cost_minor  = $cost_minor;
		$this->label       = $label;
	}

	public function method_id(): string {
		return $this->method_id;
	}

	public function instance_id(): int {
		return $this->instance_id;
	}

	public function cost_minor(): int {
		return $this->cost_minor;
	}

	public function label(): string {
		return $this->label;
	}

	/** "flat_rate:4", the id WooCommerce gives the rate. */
	public function key(): string {
		return $this->method_id . ':' . $this->instance_id;
	}
}
