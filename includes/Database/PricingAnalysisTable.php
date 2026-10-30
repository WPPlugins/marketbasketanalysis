<?php
/**
 * Schema definition for the cached pricing analysis table
 * (wp_mbawoo_reports_pricing_analysis).
 *
 * One row per (product_id) per analysis run. Holds the elasticity +
 * optimal price + projected revenue lift output of
 * {@see \MarketBasketAnalysis\WooCommerce\Service\Pricing\Engine::analyze_shop()}. The admin
 * Pricing Intelligence dashboard reads from this table; the weekly
 * plan generator reads from this table to surface AdjustPrice
 * action cards.
 *
 * Columns:
 *   product_id       VARCHAR(64)   Catalog product id (string for
 *                                  Shopify-compat round trips).
 *   product_sku      VARCHAR(100)  Merchant SKU.
 *   current_price    DECIMAL(12,4) Current shelf price.
 *   suggested_price  DECIMAL(12,4) Suggested optimal price.
 *   confidence       DECIMAL(4,3)  In [0, 1].
 *   elasticity       DECIMAL(8,4)  In [-10, 0].
 *   direction        VARCHAR(8)    raise | lower | hold.
 *   expected_lift    DECIMAL(14,4) Projected 30-day revenue uplift.
 *   reason           VARCHAR(32)   elasticity | competitor_below |
 *                                  competitor_above.
 *   competitor_median DECIMAL(12,4) Median competitor price, nullable.
 *   updated_at       DATETIME      Timestamp of the analysis run.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class PricingAnalysisTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_pricing_analysis (
			product_id VARCHAR(64) NOT NULL,
			product_sku VARCHAR(100) NOT NULL DEFAULT '',
			current_price DECIMAL(12,4) NOT NULL DEFAULT 0,
			suggested_price DECIMAL(12,4) NOT NULL DEFAULT 0,
			confidence DECIMAL(4,3) NOT NULL DEFAULT 0,
			elasticity DECIMAL(8,4) NOT NULL DEFAULT 0,
			direction VARCHAR(8) NOT NULL DEFAULT 'hold',
			expected_lift DECIMAL(14,4) NOT NULL DEFAULT 0,
			reason VARCHAR(32) NOT NULL DEFAULT 'elasticity',
			competitor_median DECIMAL(12,4) NULL DEFAULT NULL,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (product_id),
			KEY direction (direction),
			KEY updated_at (updated_at)
		) {$charset_collate};";
	}
}
