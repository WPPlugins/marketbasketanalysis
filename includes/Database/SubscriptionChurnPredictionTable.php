<?php
/**
 * Schema for wp_mbawoo_reports_subscription_churn_prediction.
 *
 * Tier 3 — cached per-subscription churn risk predictions. The
 * ChurnPredictor service writes a row per (site_id, subscription_id)
 * on cache miss and the SubscriptionInsightsPage admin dashboard reads
 * the freshest rows ordered by risk_score DESC.
 *
 * Cache TTL is 6h, enforced in application code (compare predicted_at
 * to NOW() - 6h). expires_at is denormalized so the upgrader / cron
 * can purge stale rows with a single index scan.
 *
 * Columns:
 *   prediction_id     BIGINT UNSIGNED   Surrogate PK.
 *   site_id           INT UNSIGNED      Per-multisite scope (0 single site).
 *   subscription_id   BIGINT UNSIGNED   WC_Subscription post id.
 *   customer_id       BIGINT UNSIGNED   WC customer / WP user id.
 *   risk_score        DECIMAL(5,4)      Blend in [0.0000, 1.0000].
 *   factors_json      LONGTEXT          Serialized ChurnFactors.
 *   predicted_at      DATETIME          When the score was computed.
 *   expires_at        DATETIME          predicted_at + 6h.
 *
 * Uniqueness: one freshest row per (site_id, subscription_id). The
 * predictor uses INSERT ... ON DUPLICATE KEY UPDATE against this
 * unique index so a single subscription's prediction stays one row,
 * not a history log.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class SubscriptionChurnPredictionTable {

	public const TABLE_SUFFIX = 'mbawoo_reports_subscription_churn_prediction';

	/** 6 hours, in seconds. Mirrored from Shopify port. */
	public const CACHE_TTL_SECONDS = 6 * 60 * 60;

	public static function table_name( string $prefix ): string {
		return $prefix . self::TABLE_SUFFIX;
	}

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		$table = self::table_name( $prefix );
		return "CREATE TABLE {$table} (
            prediction_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            site_id INT UNSIGNED NOT NULL DEFAULT 0,
            subscription_id BIGINT UNSIGNED NOT NULL,
            customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            risk_score DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
            factors_json LONGTEXT NOT NULL,
            predicted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL,
            PRIMARY KEY (prediction_id),
            UNIQUE KEY site_subscription (site_id, subscription_id),
            KEY site_risk (site_id, risk_score),
            KEY expires_at (expires_at)
        ) {$charset_collate};";
	}
}
