<?php
/**
 * The reason-code catalogue (plan section 4).
 *
 * Every case where Recalcproof leaves a renewal untouched, holds it for
 * approval, or applies with a note has one code here. Codes are stored in the
 * log and shown to merchants, so **a code is never renamed or reused once it
 * has shipped**: add a new one instead. ReasonTest pins the full list.
 *
 * The sentence a merchant reads is not here. Messages need translating, and
 * the engine does not touch WordPress; the admin layer maps code to message.
 */

defined( 'ABSPATH' ) || exit;

final class Recalcproof_Reason {

	// 4.1 State and environment.
	public const NO_LICENCE      = 'state.no_licence';
	public const PREVIEW_MODE    = 'state.preview_mode';
	public const VERSION_FENCE   = 'state.version_fence';
	public const STAGING_SITE    = 'state.staging_site';
	public const NOT_RENEWAL     = 'state.not_renewal';
	public const ALREADY_APPLIED = 'state.already_applied';
	public const ZERO_TOTAL      = 'state.zero_total';
	public const GUARD           = 'state.guard';

	// 4.2 Subscription and gateway gates.
	public const MANUAL                  = 'gate.manual';
	public const GATEWAY_FIXED_AMOUNT    = 'gate.gateway_fixed_amount';
	public const GATEWAY_BUNDLED_BILLING = 'gate.gateway_bundled_billing';
	public const GATEWAY_UNTESTED        = 'gate.gateway_untested';
	public const PREPAID_SCHEDULE        = 'gate.prepaid_schedule';
	public const SWITCHED                = 'gate.switched';
	public const MULTI_SHIPPING          = 'gate.multi_shipping';
	public const CURRENCY                = 'gate.currency';

	// 4.3 Store configuration.
	public const TAX_INCLUSIVE = 'gate.tax_inclusive';
	public const TAX_PLUGIN    = 'gate.tax_plugin';
	public const RATE_FILTERS  = 'gate.rate_filters';

	// 4.4 Calculation.
	public const METHOD_UNSUPPORTED = 'calc.method_unsupported';
	public const NO_MATCH           = 'calc.no_match';
	public const MISMATCH_REFERENCE = 'calc.mismatch_reference';
	public const EXEMPT_LOST        = 'calc.exempt_lost';
	public const COUPON_UNREADABLE  = 'calc.coupon_unreadable';
	public const LINE_MISSING       = 'calc.line_missing';
	// Added 2026-11-18 (Phase 1): recalculated, and today's amounts equal the stored ones, or differ by rounding only.
	public const NO_CHANGE = 'calc.no_change';

	// 4.5 Policy.
	public const PINNED          = 'policy.pinned';
	public const RETAIN          = 'policy.retain';
	public const EXCLUDED        = 'policy.excluded';
	public const CAP_ABS         = 'cap.abs';
	public const CAP_PCT         = 'cap.pct';
	public const CAP_DAILY       = 'cap.daily';
	public const NOTICE_REQUIRED = 'notice.required';
	public const CAPPED_TO_QUOTE = 'notice.capped_to_quote';

	// 4.6 Errors.
	public const EXCEPTION    = 'error.exception';
	public const TIMEOUT      = 'error.timeout';
	public const MEMORY       = 'error.memory';
	public const NO_RUNTIME   = 'error.no_runtime';
	public const WRITE_VERIFY = 'error.write_verify';
	public const PARTIAL      = 'error.partial';

	// Not a refusal: the renewal was recalculated (or would be, in Preview) with nothing to note.
	public const OK = 'ok';

	/**
	 * Every code, with the decision it leads to by default.
	 *
	 * "skip" leaves the renewal exactly as Subscriptions created it; "park"
	 * holds a change for approval and also leaves the renewal untouched;
	 * "preview" reports what Live would do; "error" is a skip that went wrong;
	 * "applied" changed the renewal.
	 *
	 * @return array<string,string> code => default decision kind
	 */
	public static function all(): array {
		return array(
			self::NO_LICENCE              => Recalcproof_Decision::SKIP,
			self::PREVIEW_MODE            => Recalcproof_Decision::PREVIEW,
			self::VERSION_FENCE           => Recalcproof_Decision::SKIP,
			self::STAGING_SITE            => Recalcproof_Decision::SKIP,
			self::NOT_RENEWAL             => Recalcproof_Decision::SKIP,
			self::ALREADY_APPLIED         => Recalcproof_Decision::SKIP,
			self::ZERO_TOTAL              => Recalcproof_Decision::SKIP,
			self::GUARD                   => Recalcproof_Decision::SKIP,
			self::MANUAL                  => Recalcproof_Decision::SKIP,
			self::GATEWAY_FIXED_AMOUNT    => Recalcproof_Decision::SKIP,
			self::GATEWAY_BUNDLED_BILLING => Recalcproof_Decision::SKIP,
			self::GATEWAY_UNTESTED        => Recalcproof_Decision::PREVIEW,
			self::PREPAID_SCHEDULE        => Recalcproof_Decision::SKIP,
			self::SWITCHED                => Recalcproof_Decision::SKIP,
			self::MULTI_SHIPPING          => Recalcproof_Decision::SKIP,
			self::CURRENCY                => Recalcproof_Decision::SKIP,
			self::TAX_INCLUSIVE           => Recalcproof_Decision::SKIP,
			self::TAX_PLUGIN              => Recalcproof_Decision::SKIP,
			self::RATE_FILTERS            => Recalcproof_Decision::SKIP,
			self::METHOD_UNSUPPORTED      => Recalcproof_Decision::SKIP,
			self::NO_MATCH                => Recalcproof_Decision::SKIP,
			self::MISMATCH_REFERENCE      => Recalcproof_Decision::SKIP,
			self::EXEMPT_LOST             => Recalcproof_Decision::SKIP,
			self::COUPON_UNREADABLE       => Recalcproof_Decision::SKIP,
			self::LINE_MISSING            => Recalcproof_Decision::SKIP,
			self::NO_CHANGE               => Recalcproof_Decision::SKIP,
			self::PINNED                  => Recalcproof_Decision::SKIP,
			self::RETAIN                  => Recalcproof_Decision::SKIP,
			self::EXCLUDED                => Recalcproof_Decision::SKIP,
			self::CAP_ABS                 => Recalcproof_Decision::PARK,
			self::CAP_PCT                 => Recalcproof_Decision::PARK,
			self::CAP_DAILY               => Recalcproof_Decision::PARK,
			self::NOTICE_REQUIRED         => Recalcproof_Decision::SKIP,
			self::CAPPED_TO_QUOTE         => Recalcproof_Decision::APPLIED,
			self::EXCEPTION               => Recalcproof_Decision::ERROR,
			self::TIMEOUT                 => Recalcproof_Decision::ERROR,
			self::MEMORY                  => Recalcproof_Decision::ERROR,
			self::NO_RUNTIME              => Recalcproof_Decision::ERROR,
			self::WRITE_VERIFY            => Recalcproof_Decision::ERROR,
			self::PARTIAL                 => Recalcproof_Decision::ERROR,
			self::OK                      => Recalcproof_Decision::APPLIED,
		);
	}

	public static function exists( string $code ): bool {
		return array_key_exists( $code, self::all() );
	}
}
