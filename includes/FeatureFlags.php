<?php
/**
 * Compile-time feature flags for locally-surfaced, archived features.
 *
 * This is the WooCommerce mirror of the BigCommerce build's
 * `packages/bigcommerce/app/services/featureFlags.ts` and the
 * OroCommerce `Service/FeatureFlags.php`: plain const booleans with no
 * runtime lookups, no option reads, and no service dependencies, so the
 * admin menu builder and a page class both read a flag without any
 * wiring or a database round-trip.
 *
 * These gate four intelligence surfaces BigCommerce archived from its
 * nav. Flipping a flag back to `true` fully restores the surface: the
 * submenu entry reappears and the page stops showing the neutral
 * "not available" screen. The underlying page classes, services,
 * tables, and cron code stay in place (dormant), so no other change is
 * needed to bring a feature back.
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
}
