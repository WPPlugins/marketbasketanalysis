<?php
/**
 * Schema definition for the B2B company resolution cache
 * (wp_mbawoo_reports_b2b_company_cache).
 *
 * One row per WP customer. Cached for 24h to avoid re-querying the
 * active B2B plugin's group / role API on every recommendation +
 * weekly-plan request.
 *
 * Columns:
 *   customer_id  BIGINT UNSIGNED  WP user id (primary key).
 *   plugin       VARCHAR(32)      "b2bking" | "wcb2b" | "wholesale_suite"
 *   group_id     VARCHAR(64)      Plugin-specific group / role id.
 *   resolved_at  INT UNSIGNED     Unix timestamp the row was written.
 *
 * Loaded from MarketBasketAnalysis\WooCommerce\Setup\Activator::create_tables() so re-activation +
 * the runtime dbDelta upgrade path both pick the schema up.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class B2BCompanyCacheTable {

	/**
	 * Build the CREATE TABLE statement. Kept as a static method (no
	 * constructor / state) so Activator can call it without owning an
	 * instance.
	 */
	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_b2b_company_cache (
			customer_id BIGINT UNSIGNED NOT NULL,
			plugin VARCHAR(32) NOT NULL DEFAULT '',
			group_id VARCHAR(64) NOT NULL DEFAULT '',
			resolved_at INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (customer_id),
			KEY plugin_group (plugin, group_id),
			KEY resolved_at (resolved_at)
		) {$charset_collate};";
	}
}
