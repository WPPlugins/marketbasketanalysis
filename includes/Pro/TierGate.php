<?php
/**
 * Per-site tier resolver. Single source of truth for "which plan is
 * this site on right now?" and "does it meet a required tier?".
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Pro;

defined( 'ABSPATH' ) || exit;

/**
 * The published plan is two plans, Free and Plus. Plus is sold in three
 * steps that differ only in order allowance and managed AI budget (see
 * {@see PlanSteps}). The internal tier keys are older than that and stay:
 *   - free       the Free plan
 *   - pro        the Plus plan (any step)
 *   - enterprise an internal value kept for stored options and the subscription
 *                mapping; it is never shown to a merchant as a plan and
 *                displays as Plus
 *
 * Source of truth for the persisted tier is the `mbawoo_tier` site option,
 * written by the subscription webhook (full build) when a
 * subscription's line items map to a recognised Price ID. This class is the
 * reader. It mirrors the BigCommerce per-store tier service
 * (app/services/tier/tier.server.ts): same tier vocabulary, same ranking,
 * same "default to free, never throw" posture, ported to WooCommerce option
 * idioms (one store per install, so there is no storeHash key here).
 *
 * --- Activation sources, in priority order ---
 *
 * 1. A validated Pro license key (the historical, explicit path: the
 *    merchant pasted a key into Settings). When the key validates this
 *    site is treated as Pro regardless of the subscription-derived tier, because
 *    a key entry is a deliberate, audited entitlement.
 * 2. The persisted `mbawoo_tier` option written by the subscription webhook (full build). This
 *    is the seamless-upgrade path: pay on hosted checkout, the
 *    webhook fires, `mbawoo_tier` flips to "pro" or "enterprise", and the
 *    next request sees the new tier with no copy-paste.
 *
 * The full build's legacy binary billing flag still flips on for any
 * pro-or-better subscription (the webhook keeps writing it), so older code
 * paths and the stale-license grace window in LicenseGate keep working
 * without change. This resolver simply reads the richer `mbawoo_tier` value
 * when it is present.
 */
final class TierGate {

	/**
	 * Internal tier keys, stable across the codebase and the option store.
	 *
	 * "free" is the persisted default. The presentation layer maps these to
	 * the published plan names one-to-one (Free / Pro / Enterprise), so the
	 * stored key and the published name share a spelling.
	 */
	public const TIER_FREE       = 'free';
	public const TIER_PRO        = 'pro';
	public const TIER_ENTERPRISE = 'enterprise';

	/**
	 * The persisted tier option. Default "free". Written by the billing
	 * webhook; seeded in the Activator so a fresh install reads a real
	 * value rather than a defaulted miss.
	 */
	public const OPTION_TIER = 'mbawoo_tier';


	/**
	 * Tier ranking. A higher number meets every lower requirement, so a
	 * single meets_tier( current, pro ) call gates a Pro surface and an
	 * Enterprise site also passes it.
	 *
	 * @var array<string, int>
	 */
	private const TIER_RANK = array(
		self::TIER_FREE       => 0,
		self::TIER_PRO        => 1,
		self::TIER_ENTERPRISE => 2,
	);

	/**
	 * Read the tier for this site. Never throws, never writes; defaults to
	 * "free". Order of precedence matches the class docblock: a validated
	 * Pro license key resolves to at least Pro, otherwise the persisted
	 * `mbawoo_tier` value (subscription-derived) wins.
	 */
	public function current_tier(): string {
		$persisted = self::normalise_tier( (string) get_option( self::OPTION_TIER, self::TIER_FREE ) );


		// An explicit, validated license key always entitles at least Pro.
		// If the persisted tier is already Enterprise we keep it (the key
		// must never downgrade a higher subscription-derived tier).
		if ( ( new LicenseGate() )->has_active_license() ) {
			return self::max_tier( $persisted, self::TIER_PRO );
		}

		return $persisted;
	}

	/**
	 * True when the current tier meets (equals or exceeds) the required
	 * tier. The one call every Pro-or-better surface uses.
	 */
	public function meets_tier( string $required ): bool {
		return self::rank_of( $this->current_tier() ) >= self::rank_of( self::normalise_tier( $required ) );
	}

	/**
	 * Coerce an arbitrary stored string into a known tier key.
	 *
	 * Back-compat: the legacy "starter" key (used before the rename to
	 * "free") and any unrecognised value coerce to "free", so the shared
	 * hosted backend and any old persisted option keep validating. This
	 * mirrors normaliseTier() in the BigCommerce tier service.
	 */
	public static function normalise_tier( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		if ( $raw === self::TIER_PRO ) {
			return self::TIER_PRO;
		}
		if ( $raw === self::TIER_ENTERPRISE ) {
			return self::TIER_ENTERPRISE;
		}
		// "free", "starter" (legacy), and anything unknown all map to free.
		return self::TIER_FREE;
	}

	/**
	 * The human-facing plan name for a tier key: Free or Plus. Centralised
	 * here so admin surfaces never hand-spell the labels.
	 */
	public static function display_name( string $tier ): string {
		switch ( self::normalise_tier( $tier ) ) {
			case self::TIER_PRO:
			case self::TIER_ENTERPRISE:
				// Two plans only: every paid tier presents as Plus.
				return __( 'Plus', 'marketbasketanalysis' );
			default:
				return __( 'Free', 'marketbasketanalysis' );
		}
	}

	/** Numeric rank for a normalised tier key. */
	private static function rank_of( string $tier ): int {
		return self::TIER_RANK[ $tier ] ?? 0;
	}

	/** Return whichever of two tier keys ranks higher. */
	private static function max_tier( string $a, string $b ): string {
		$a = self::normalise_tier( $a );
		$b = self::normalise_tier( $b );
		return self::rank_of( $a ) >= self::rank_of( $b ) ? $a : $b;
	}
}
