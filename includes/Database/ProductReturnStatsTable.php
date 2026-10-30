<?php
/**
 * Schema for the per-product return-rate rollup table
 * (wp_mbawoo_reports_product_return_stats).
 *
 * Read parity with the Shopify app's `ProductReturnStats` Prisma model.
 * One row per product carrying the return-rate rollup the Returns
 * insights admin page ranks. The rollup is computed by
 * {@see \MarketBasketAnalysis\WooCommerce\Service\Returns\ReturnRateRollup} from the same
 * wc_order_product_lookup net-quantity signal the return-aware mining
 * engine reads (a negative net quantity across an order marks a returned
 * line), so no new tracking is introduced.
 *
 * Single-tenant (one store per WC install), so product_id alone is the
 * natural primary key.
 *
 * Columns:
 *   product_id    BIGINT UNSIGNED  Primary key (WC product id).
 *   returns_count INT UNSIGNED     Orders where the product's net qty < 0.
 *   orders_count  INT UNSIGNED     Orders containing the product.
 *   return_rate   DECIMAL(6,4)     returns_count / orders_count, 0..1.
 *   computed_at   DATETIME         When the rollup row was last written.
 *
 * Loaded from MarketBasketAnalysis\WooCommerce\Setup\Activator::create_tables() so re-activation and
 * the runtime dbDelta upgrade path both pick the schema up.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class ProductReturnStatsTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_product_return_stats (
			product_id BIGINT UNSIGNED NOT NULL,
			returns_count INT UNSIGNED NOT NULL DEFAULT 0,
			orders_count INT UNSIGNED NOT NULL DEFAULT 0,
			return_rate DECIMAL(6,4) NOT NULL DEFAULT 0.0000,
			computed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (product_id),
			KEY return_rate (return_rate),
			KEY orders_count (orders_count)
		) {$charset_collate};";
	}
}
