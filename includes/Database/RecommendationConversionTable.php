<?php
/**
 * Schema definition for the FBT recommendation conversion table
 * (wp_mbawoo_reports_recommendation_conversion).
 *
 * One row per ordered line item that joined back to a
 * RecommendationImpression for the same session + experiment. Written
 * by the woocommerce_thankyou hook (Service\Experiment\Conversion).
 * (experiment_id, order_id, converted_product_id) is unique so a
 * duplicate hook fire never double-attributes.
 *
 * Mirrors the Shopify `RecommendationConversion` Prisma model at
 * packages/shopify/app/services/experiments/tracking.server.ts.
 *
 * Columns:
 *   conversion_id        BIGINT UNSIGNED Surrogate primary key.
 *   store_id             INT UNSIGNED    Multisite scope (0 on single store).
 *   experiment_id        BIGINT UNSIGNED Experiment the impression belonged to.
 *   session_id           VARCHAR(128)    Session id we bucketed on.
 *   trigger_product_id   BIGINT UNSIGNED PDP anchor product from the impression.
 *   converted_product_id BIGINT UNSIGNED Purchased product that matched.
 *   order_id             BIGINT UNSIGNED WC order post id.
 *   arm_id               VARCHAR(16)     "treatment" or "control".
 *   line_item_value      DECIMAL(12,2)   Matched line total (price * qty).
 *   converted_at         DATETIME        UTC timestamp.
 *
 * Indexes:
 *   uniq_exp_order_product — idempotency on hook replay.
 *   exp_arm_converted      — per-arm conversion-rate aggregation.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class RecommendationConversionTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_recommendation_conversion (
			conversion_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			store_id INT UNSIGNED NOT NULL DEFAULT 0,
			experiment_id BIGINT UNSIGNED NOT NULL,
			session_id VARCHAR(128) NOT NULL,
			trigger_product_id BIGINT UNSIGNED NOT NULL,
			converted_product_id BIGINT UNSIGNED NOT NULL,
			order_id BIGINT UNSIGNED NOT NULL,
			arm_id VARCHAR(16) NOT NULL,
			line_item_value DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			converted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (conversion_id),
			UNIQUE KEY uniq_exp_order_product (experiment_id, order_id, converted_product_id),
			KEY exp_arm_converted (experiment_id, arm_id, converted_at)
		) {$charset_collate};";
	}
}
