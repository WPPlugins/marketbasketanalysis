<?php
/**
 * Pro license validation. Single source of truth for "is this site
 * entitled to Pro features?"
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Pro;

defined( 'ABSPATH' ) || exit;

/**
 * License key entered in admin → validated against the MBA license
 * endpoint → status cached in a transient for 12 hours. Re-validates
 * automatically on cache expiry; the merchant doesn't have to do
 * anything to keep it fresh.
 *
 * Failure modes are tolerant: if the validation endpoint is
 * temporarily unreachable, we serve the last-known-good status from
 * the persistent option (not the transient) for up to 7 days. A
 * network glitch shouldn't break Pro features. After 7 days of
 * failed validations we revert to free-tier behavior.
 *
 * --- Stale-license window (max 8 days) ---
 *
 * Practical worst case for a revoked license: the merchant's last
 * successful validation persisted STATUS_ACTIVE; the transient lives
 * 12 hours; the grace window then keeps STATUS_ACTIVE alive for up
 * to 7 more days while our validation endpoint is unreachable. Total
 * upper bound from revocation to free-tier downgrade: ~8 days.
 *
 * This is intentional. See current_status() for the trade-off
 * rationale.
 *
 * --- Support runbook hint ---
 *
 * If a paying customer reports their plugin still treats their
 * license as inactive (or vice versa), check the validation logs
 * for any 5xx errors in the last 7 days at the license endpoint.
 * A blip there is the most common cause of stale state.
 */
final class LicenseGate {

	public const STATUS_NONE    = 'none';      // No key entered
	public const STATUS_ACTIVE  = 'active';    // Validated key, license valid
	public const STATUS_INVALID = 'invalid';   // Key was rejected by endpoint
	public const STATUS_UNKNOWN = 'unknown';   // Network error, fall back to last-known-good

	private const TRANSIENT_KEY     = 'mbawoo_license_status';
	private const PERSISTENT_KEY    = 'mbawoo_license_status_persistent';
	private const PERSISTENT_TS_KEY = 'mbawoo_license_status_persistent_ts';
	private const GRACE_PERIOD_SECS = 7 * DAY_IN_SECONDS;
	private const CACHE_TTL_SECS    = 12 * HOUR_IN_SECONDS;

	/**
	 * True iff the site is entitled to Pro features right now.
	 * Lightweight call — most checks hit the transient cache.
	 *
	 * This is now a thin pro-or-better shim over the tier resolver, so the
	 * dozens of existing `is_active()` gates keep working unchanged while
	 * the richer three-tier vocabulary (Free / Pro / Enterprise) lives in
	 * {@see TierGate}. "Pro or better" means an Enterprise site also passes
	 * every Pro gate, which is the correct entitlement.
	 *
	 * --- Activation sources, in priority order (resolved in TierGate) ---
	 *
	 * 1. A validated license key (the historical path: merchant pastes
	 *    a key into Settings → MBA Pro license), via {@see has_active_license()}.
	 * 2. The persisted `mbawoo_tier` option written by the subscription webhook (full build)
	 *    when the subscription's line items map to a pro-or-better Price
	 *    ID. This is the seamless-upgrade path: pay on hosted
	 *    checkout → webhook fires → `mbawoo_tier` flips → the next request
	 *    sees Pro without the merchant copying a key out of their receipt.
	 *
	 * License key takes priority because it's the explicit, audited
	 * entitlement: a merchant who entered a key did so deliberately
	 * and we should honor it even if the subscription-side state is
	 * temporarily out of sync (webhook lag, cancel-then-rebuy flicker,
	 * the merchant having both a manual license AND a subscription).
	 */
	public function is_active(): bool {
		return ( new TierGate() )->meets_tier( TierGate::TIER_PRO );
	}

	/**
	 * True iff this site holds an explicitly-validated Pro license key.
	 *
	 * Distinct from {@see is_active()}: this checks ONLY the key-entry
	 * path, never the subscription-derived tier. {@see TierGate} calls it to
	 * decide whether a pasted key should lift a site to at least Pro,
	 * which keeps the two classes free of a circular read (TierGate asks
	 * "is the key active?", is_active() asks TierGate "do we meet Pro?").
	 *
	 * Honours the same stale-license grace window as the historical
	 * is_active() path: a key that last validated active keeps unlocking
	 * Pro for up to the grace period when the validation endpoint is
	 * unreachable. See current_status() for the trade-off rationale.
	 */
	public function has_active_license(): bool {
		return $this->current_status() === self::STATUS_ACTIVE;
	}

	/**
	 * Read the cached status, refreshing if expired.
	 *
	 * --- Grace-period intent ---
	 *
	 * When the cache misses and `validate_remote()` can't reach the
	 * license server, `fallback_status()` returns STATUS_ACTIVE for
	 * up to 7 days past the last successful validation. That means
	 * a revoked license can keep unlocking HUI / Pro
	 * notifications for ~8 days (12h transient TTL + 7d grace) after
	 * revocation, *if* our validation endpoint is unreachable that
	 * whole time. The HUI engine in JobRunner sees STATUS_ACTIVE and
	 * runs as normal.
	 *
	 * Trade-off: we prefer false-positive Pro access (8 days of free
	 * Pro for a revoked license, only when our endpoint is down) to
	 * false-negative Pro lockout (paying customer locked out by a
	 * transient network blip). Lockout angers paying customers a lot
	 * more than 8 days of free use angers us — and a healthy
	 * endpoint hits the active path on the very next validation tick
	 * anyway. See the class docblock for the support runbook hint.
	 */
	public function current_status(): string {
		$key = $this->stored_license_key();
		if ( $key === '' ) {
			return self::STATUS_NONE;
		}

		$cached = get_transient( self::TRANSIENT_KEY );
		if ( is_string( $cached ) && $cached !== '' ) {
			return $cached;
		}

		// Cache miss — re-validate.
		return $this->validate_remote( $key );
	}

	/**
	 * Force a remote re-validation. Called after the merchant saves
	 * a new key, and on cache miss inside `current_status()`.
	 */
	public function validate_remote( string $key ): string {
		$key = trim( $key );
		if ( $key === '' ) {
			$this->store_status( self::STATUS_NONE );
			return self::STATUS_NONE;
		}

		$response = wp_remote_post(
			$this->endpoint(),
			array(
				'timeout' => 5,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'license_key' => $key,
						'site_url'    => site_url(),
						'plugin'      => 'marketbasketanalysis-woocommerce',
						'version'     => MBAWOO_VERSION,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			// Network failure — fall back to last-known-good if
			// inside the 7-day grace period. Don't punish the
			// merchant for a transient DNS/firewall hiccup.
			return $this->fallback_status();
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code === 200 && is_array( $data ) && ( $data['valid'] ?? false ) === true ) {
			// The response may name the Plus step, its order allowance and
			// its managed AI budget (plan_step, order_allowance,
			// ai_monthly_budget_usd). All three are optional: a backend that
			// predates the steps sends none, and a paid licence with no
			// step is Plus Unlimited. See PlanSteps.
			PlanSteps::store_entitlement( PlanSteps::entitlement_from_licence( $data ) );
			$this->store_status( self::STATUS_ACTIVE );
			return self::STATUS_ACTIVE;
		}

		if ( $code === 403 || $code === 401 ) {
			// Explicit rejection — don't apply the grace period.
			PlanSteps::clear_entitlement();
			$this->store_status( self::STATUS_INVALID );
			return self::STATUS_INVALID;
		}

		return $this->fallback_status();
	}

	private function stored_license_key(): string {
		return trim( (string) get_option( 'mbawoo_pro_license_key', '' ) );
	}

	private function store_status( string $status ): void {
		set_transient( self::TRANSIENT_KEY, $status, self::CACHE_TTL_SECS );

		// Mirror to a persistent option so we can fall back to it
		// when the endpoint is unreachable. Only mirror "active" or
		// "invalid" — we don't want to persist "unknown" as the
		// last-known state.
		if ( in_array( $status, array( self::STATUS_ACTIVE, self::STATUS_INVALID, self::STATUS_NONE ), true ) ) {
			update_option( self::PERSISTENT_KEY, $status );
			update_option( self::PERSISTENT_TS_KEY, time() );
		}
	}

	private function fallback_status(): string {
		$persistent_status = (string) get_option( self::PERSISTENT_KEY, self::STATUS_UNKNOWN );
		$persistent_ts     = (int) get_option( self::PERSISTENT_TS_KEY, 0 );

		// If the last-known-good is "active" and we're inside the
		// grace window, keep serving Pro features.
		if (
			$persistent_status === self::STATUS_ACTIVE
			&& $persistent_ts > 0
			&& ( time() - $persistent_ts ) <= self::GRACE_PERIOD_SECS
		) {
			set_transient( self::TRANSIENT_KEY, self::STATUS_ACTIVE, HOUR_IN_SECONDS );
			return self::STATUS_ACTIVE;
		}

		// Outside grace window or last-known was invalid — fall back.
		set_transient( self::TRANSIENT_KEY, self::STATUS_UNKNOWN, HOUR_IN_SECONDS );
		return self::STATUS_UNKNOWN;
	}

	private function endpoint(): string {
		// Overridable via filter so staging / self-hosted setups can
		// point at their own license server.
		return (string) apply_filters(
			'mbawoo_license_endpoint',
			'https://app.marketbasketanalysis.com/api/v1/license/validate'
		);
	}
}
