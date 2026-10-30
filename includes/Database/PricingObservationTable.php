<?php
/**
 * Schema definition for the competitor price observations table
 * (wp_mbawoo_reports_pricing_observation).
 *
 * One row per logged competitor price. The merchant manually adds
 * observations through the Pricing Intelligence admin page; a future
 * scraper / partner-API ingestion lands as another writer.
 *
 * Columns:
 *   id             BIGINT UNSIGNED  Surrogate primary key.
 *   product_sku    VARCHAR(100)     SKU on the merchant's catalog.
 *   competitor     VARCHAR(120)     Competitor display name.
 *   price_usd      DECIMAL(12,4)    Observed price (USD).
 *   observed_at    DATETIME         UTC timestamp of observation.
 *   recorded_by    VARCHAR(64)      WP user id of the operator.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class PricingObservationTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_pricing_observation (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			product_sku VARCHAR(100) NOT NULL,
			competitor VARCHAR(120) NOT NULL,
			price_usd DECIMAL(12,4) NOT NULL,
			observed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			recorded_by VARCHAR(64) NOT NULL DEFAULT '0',
			PRIMARY KEY (id),
			KEY sku_observed (product_sku, observed_at),
			KEY observed_at (observed_at)
		) {$charset_collate};";
	}
}
