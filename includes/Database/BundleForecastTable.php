<?php
/**
 * Schema definition for the bundle forecast cache table
 * (wp_mbawoo_reports_bundle_forecast) — #19 Phase 3.
 *
 * One row per (store_id, bundle_id, forecasted_at). The Forecaster
 * service writes a new row on every cache miss; reads pick the most
 * recent row for the (store_id, bundle_id) pair and check
 * forecasted_at against the 24h TTL.
 *
 * Columns:
 *   forecast_id        BIGINT UNSIGNED   Surrogate primary key.
 *   store_id           INT UNSIGNED      Per-multisite scope (0 on single site).
 *   bundle_id          VARCHAR(255)      Opaque "{ruleId}::{productAId}::{productBId}".
 *   algorithm          VARCHAR(32)       "holt_winters" | "arima" | "simple_exp".
 *   forecasted_at      DATETIME          When the forecast was computed.
 *   horizon_days       INT UNSIGNED      Forecast horizon (1..365).
 *   forecast_json      LONGTEXT          Serialized ForecastResult.
 *   input_series_json  LONGTEXT          Serialized input series (last 365 days).
 *   expires_at         DATETIME          forecasted_at + 24h; speeds the
 *                                         "is fresh?" check.
 *   backtest_mape      DECIMAL(10,4) NULL Filled by Backtester::run_for_bundle.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class BundleForecastTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_bundle_forecast (
			forecast_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			store_id INT UNSIGNED NOT NULL DEFAULT 0,
			bundle_id VARCHAR(255) NOT NULL,
			algorithm VARCHAR(32) NOT NULL,
			forecasted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			horizon_days INT UNSIGNED NOT NULL,
			forecast_json LONGTEXT NOT NULL,
			input_series_json LONGTEXT NOT NULL,
			expires_at DATETIME NOT NULL,
			backtest_mape DECIMAL(10,4) NULL,
			PRIMARY KEY (forecast_id),
			KEY store_bundle_at (store_id, bundle_id, forecasted_at),
			KEY store_expires (store_id, expires_at)
		) {$charset_collate};";
	}
}
