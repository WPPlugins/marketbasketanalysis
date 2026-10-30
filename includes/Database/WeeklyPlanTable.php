<?php
/**
 * Schema definition for the weekly-plan cache table
 * (wp_mbawoo_reports_weekly_plan).
 *
 * Singleton-style cache, one row per store (store_id is the natural
 * PK). WooCommerce installs only ever have one store, so store_id is
 * always 0 in practice; we keep the column so future multisite work
 * can extend the key without a schema migration.
 *
 * Columns:
 *   store_id      INT UNSIGNED  Primary key (always 0 on single-store WC).
 *   plan_json     LONGTEXT      JSON-encoded WeeklyPlan structure.
 *   generated_at  DATETIME      UTC timestamp the row was written.
 *   is_fallback   TINYINT(1)    1 if the cached plan is the hardcoded
 *                                fallback (LLM unconfigured / errored).
 *
 * Loaded from MarketBasketAnalysis\WooCommerce\Setup\Activator::create_tables() so re-activation +
 * the runtime dbDelta upgrade path both pick the schema up.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class WeeklyPlanTable {

	/**
	 * Build the CREATE TABLE statement. Kept as a static method (no
	 * constructor / state) so Activator can call it without owning an
	 * instance.
	 */
	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_weekly_plan (
			store_id INT UNSIGNED NOT NULL DEFAULT 0,
			plan_json LONGTEXT NOT NULL,
			generated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			is_fallback TINYINT(1) NOT NULL DEFAULT 0,
			PRIMARY KEY (store_id),
			KEY generated_at (generated_at)
		) {$charset_collate};";
	}
}
