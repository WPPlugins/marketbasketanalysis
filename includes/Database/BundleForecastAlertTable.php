<?php
/**
 * Schema definition for the bundle forecast alert table
 * (wp_mbawoo_reports_bundle_forecast_alert) — #19 Phase 3.
 *
 * One row per stockout-risk alert emitted by the Forecaster. Read
 * by the admin Forecasts page to surface the warning banner.
 *
 * Columns:
 *   alert_id           BIGINT UNSIGNED   Surrogate primary key.
 *   store_id           INT UNSIGNED      Per-multisite scope.
 *   bundle_id          VARCHAR(255)      Bundle the alert is about.
 *   alerted_at         DATETIME          When the alert was raised.
 *   projected_demand   DECIMAL(12,2)     Sum of point forecasts in window.
 *   current_inventory  INT               On-hand inventory at alert time.
 *   suggested_action   VARCHAR(32)       "reorder" | "expedite" | "review".
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class BundleForecastAlertTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_bundle_forecast_alert (
			alert_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			store_id INT UNSIGNED NOT NULL DEFAULT 0,
			bundle_id VARCHAR(255) NOT NULL,
			alerted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			projected_demand DECIMAL(12,2) NOT NULL,
			current_inventory INT NOT NULL,
			suggested_action VARCHAR(32) NOT NULL,
			PRIMARY KEY (alert_id),
			KEY store_alerted (store_id, alerted_at),
			KEY store_bundle_alerted (store_id, bundle_id, alerted_at)
		) {$charset_collate};";
	}
}
