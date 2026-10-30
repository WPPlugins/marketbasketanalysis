<?php
/**
 * Schema definition for the FBT recommendation impression table
 * (wp_mbawoo_reports_recommendation_impression).
 *
 * One row per exposure of the Frequently Bought Together widget while
 * an fbt_recs experiment is running. Written by the storefront
 * impression beacon (Rest\ExperimentImpressionController) on every
 * split exposure, deduped per (experiment, session, trigger) within a
 * 24h window so a PDP refresh or back-button replay does not inflate
 * the arm's impression count.
 *
 * Mirrors the Shopify `RecommendationImpression` Prisma model at
 * packages/shopify/app/services/experiments/tracking.server.ts.
 *
 * Columns:
 *   impression_id           BIGINT UNSIGNED Surrogate primary key.
 *   store_id                INT UNSIGNED    Multisite scope (0 on single store).
 *   experiment_id           BIGINT UNSIGNED Running experiment this exposure belongs to.
 *   session_id              VARCHAR(128)    Storefront session we bucketed on.
 *   trigger_product_id      BIGINT UNSIGNED PDP anchor product.
 *   arm_id                  VARCHAR(16)     "treatment" or "control".
 *   recommended_product_ids TEXT            JSON array of surfaced product ids.
 *   impressed_at            DATETIME        UTC timestamp.
 *
 * Indexes:
 *   exp_arm_impressed   — per-arm impression-count aggregation.
 *   exp_session_trigger — dedup lookup + conversion join.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class RecommendationImpressionTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_recommendation_impression (
			impression_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			store_id INT UNSIGNED NOT NULL DEFAULT 0,
			experiment_id BIGINT UNSIGNED NOT NULL,
			session_id VARCHAR(128) NOT NULL,
			trigger_product_id BIGINT UNSIGNED NOT NULL,
			arm_id VARCHAR(16) NOT NULL,
			recommended_product_ids TEXT NULL,
			impressed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (impression_id),
			KEY exp_arm_impressed (experiment_id, arm_id, impressed_at),
			KEY exp_session_trigger (experiment_id, session_id, trigger_product_id, impressed_at)
		) {$charset_collate};";
	}
}
