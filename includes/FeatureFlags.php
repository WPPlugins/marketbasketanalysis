<?php
/**
 * Compile-time feature flags. Two states only: core, or off in code.
 *
 * This is the WooCommerce mirror of the BigCommerce build's
 * `packages/bigcommerce/app/services/featureFlags.ts`: plain const
 * booleans with no runtime lookups, no option reads, and no service
 * dependencies, so the admin menu, Plugin::boot() and a scheduled task
 * all read a flag without any wiring or a database round-trip. The flag
 * names match the other platforms (docs/FOCUS-2026-11.md).
 *
 * Off means fully off: Plugin::boot() does not wire the surface, so it
 * has no menu entry, no admin-post handler, no storefront output and no
 * outbound call; a stale link to its admin page lands on Home
 * (AdminMenu::redirect_retired_page()); its scheduled task returns at
 * its first line. The classes, tables and data stay in place, so
 * flipping a flag to `true` restores the surface with no other change.
 *
 * Callers read the accessor methods rather than the constants so static
 * analysis does not treat a gated branch as unreachable.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class FeatureFlags {

	/**
	 * Bundle forecasts (parity with BigCommerce #226). Flip to `true` to
	 * re-enable the Insights "MBA: Forecasts" submenu entry and the
	 * ForecastsPage render.
	 */
	public const FORECASTS_ENABLED = false;

	/**
	 * Pricing intelligence (parity with BigCommerce #225). Flip to `true`
	 * to re-enable the Insights "MBA: Pricing Intelligence" submenu entry
	 * and the PricingPage render.
	 */
	public const PRICING_INTELLIGENCE_ENABLED = false;

	/**
	 * Recommendation rationale queue (parity with BigCommerce #228). Flip
	 * to `true` to re-enable the "MBA: Rationale Queue" submenu entry and
	 * the RationaleQueuePage render.
	 */
	public const RATIONALE_QUEUE_ENABLED = false;

	/**
	 * Rationale analytics (parity with BigCommerce #229). Flip to `true`
	 * to re-enable the Insights "MBA: Rationale Analytics" submenu entry
	 * and the RationaleAnalyticsPage render.
	 */
	public const RATIONALE_ANALYTICS_ENABLED = false;

	/** B2B companies, company attribution and quotes. */
	public const B2B_ENABLED = false;

	/**
	 * Post-purchase offers on the order-received (thank-you) page. On since
	 * 2026-11-12. The surface is opt-in per store: it renders only when the
	 * merchant switches it on in Settings (off by default).
	 */
	public const POST_PURCHASE_ENABLED = true;

	/** In-checkout bundle suggestion (hosted checkout assembly, full build only). */
	public const CHECKOUT_SUGGESTION_ENABLED = false;

	/** Substitutions page and list. */
	public const SUBSTITUTIONS_ENABLED = false;

	/** Weekly Plan page (Home lists the top opportunities; the weekly summary email stays). */
	public const WEEKLY_PLAN_PAGE_ENABLED = false;

	/** Autonomous agent, its approval queue and its scheduled tick. */
	public const AUTONOMOUS_AGENT_ENABLED = false;

	/** AI merchandiser chat. */
	public const CHAT_ENABLED = false;

	/** Offer builder (no WooCommerce surface yet; kept for name parity). */
	public const OFFER_BUILDER_ENABLED = false;

	/** Experiments, A/B tests and checkout A/B. */
	public const EXPERIMENTS_ENABLED = false;

	/** Drift alerts page, drift recording and the drift alert email. */
	public const DRIFT_ALERTS_ENABLED = false;

	/** Catalog enrichment (and its scheduled scan) and catalog hygiene. */
	public const CATALOG_TOOLS_ENABLED = false;

	/** Returns insights and subscription insights. */
	public const INSIGHTS_EXTRAS_ENABLED = false;

	/** Personalization API (no WooCommerce surface is wired; kept for name parity). */
	public const PERSONALIZATION_ENABLED = false;

	/** Product feeds (Google, Meta, TikTok). */
	public const FEEDS_ENABLED = false;

	/** Every connector (Notion, Slack, Linear, Salesforce, HubSpot) and the Notion sync task. */
	public const INTEGRATIONS_ENABLED = false;

	/** Partner admin and partner billing (no WooCommerce surface yet; kept for name parity). */
	public const PARTNER_ENABLED = false;

	/** The onboarding day 3 and day 7 emails (the day 1 install email stays). */
	public const LIFECYCLE_EMAILS_ENABLED = false;

	/** Request a feature page (the support email covers it). */
	public const FEATURE_REQUEST_ENABLED = false;

	public static function forecasts_enabled(): bool {
		return self::FORECASTS_ENABLED;
	}

	public static function pricing_intelligence_enabled(): bool {
		return self::PRICING_INTELLIGENCE_ENABLED;
	}

	public static function rationale_queue_enabled(): bool {
		return self::RATIONALE_QUEUE_ENABLED;
	}

	public static function rationale_analytics_enabled(): bool {
		return self::RATIONALE_ANALYTICS_ENABLED;
	}

	public static function b2b_enabled(): bool {
		return self::B2B_ENABLED;
	}

	public static function post_purchase_enabled(): bool {
		return self::POST_PURCHASE_ENABLED;
	}

	public static function checkout_suggestion_enabled(): bool {
		return self::CHECKOUT_SUGGESTION_ENABLED;
	}

	public static function substitutions_enabled(): bool {
		return self::SUBSTITUTIONS_ENABLED;
	}

	public static function weekly_plan_page_enabled(): bool {
		return self::WEEKLY_PLAN_PAGE_ENABLED;
	}

	public static function autonomous_agent_enabled(): bool {
		return self::AUTONOMOUS_AGENT_ENABLED;
	}

	public static function chat_enabled(): bool {
		return self::CHAT_ENABLED;
	}

	public static function offer_builder_enabled(): bool {
		return self::OFFER_BUILDER_ENABLED;
	}

	public static function experiments_enabled(): bool {
		return self::EXPERIMENTS_ENABLED;
	}

	public static function drift_alerts_enabled(): bool {
		return self::DRIFT_ALERTS_ENABLED;
	}

	public static function catalog_tools_enabled(): bool {
		return self::CATALOG_TOOLS_ENABLED;
	}

	public static function insights_extras_enabled(): bool {
		return self::INSIGHTS_EXTRAS_ENABLED;
	}

	public static function personalization_enabled(): bool {
		return self::PERSONALIZATION_ENABLED;
	}

	public static function feeds_enabled(): bool {
		return self::FEEDS_ENABLED;
	}

	public static function integrations_enabled(): bool {
		return self::INTEGRATIONS_ENABLED;
	}

	public static function partner_enabled(): bool {
		return self::PARTNER_ENABLED;
	}

	public static function lifecycle_emails_enabled(): bool {
		return self::LIFECYCLE_EMAILS_ENABLED;
	}

	public static function feature_request_enabled(): bool {
		return self::FEATURE_REQUEST_ENABLED;
	}
}
