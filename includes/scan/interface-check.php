<?php
/**
 * One kind of renewal drift, one check.
 *
 * A check is a PURE FUNCTION of the scan context: the Plans the engine made for
 * the renewals in the window. It does not call WooCommerce, read the clock or
 * write anything, so every check is provable on fixtures, and the arithmetic of
 * "this renewal would charge X more" can be checked in isolation (the same rule
 * as Driftproof's checks, for the same reason).
 */

defined( 'ABSPATH' ) || exit;

interface Recalcproof_Check {

	/** Stable, kebab-case, never changed once shipped: findings are keyed on it. */
	public function id(): string;

	/** Short label for the admin screen. */
	public function title(): string;

	/** One of Recalcproof_Finding::S1..S4, the worst this check can produce. */
	public function severity(): string;

	/**
	 * Can this check say anything about this context at all? False keeps
	 * "did not run" apart from "ran and found nothing".
	 */
	public function applies( Recalcproof_Scan_Context $context ): bool;

	/** @return array<int,Recalcproof_Finding> */
	public function run( Recalcproof_Scan_Context $context ): array;
}
