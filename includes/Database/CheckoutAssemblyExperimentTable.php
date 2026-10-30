<?php
/**
 * Schema definition for the checkout A/B experiment toggle table
 * (wp_mbawoo_reports_checkout_assembly_experiment) -- #10 Phase 3 follow-up.
 *
 * Singleton per WC store (store_id == 0 on a single-store install).
 * Holds the on/off flag + traffic-split percent the experiment
 * harness consults on every assemble call.
 *
 * Columns:
 *   store_id           INT UNSIGNED  Primary key (always 0 on single-store WC).
 *   enabled            TINYINT(1)    1 = bucket traffic, 0 = always treatment.
 *   traffic_split_pct  TINYINT       0..100 percent of traffic in treatment.
 *   updated_at         DATETIME      Last admin save (UTC).
 *   created_at         DATETIME      First admin save (UTC).
 *
 * Loaded from MarketBasketAnalysis\WooCommerce\Setup\Activator::create_tables() so re-activation
 * + the runtime dbDelta upgrade path both pick the schema up.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class CheckoutAssemblyExperimentTable {

	/**
	 * Build the CREATE TABLE statement. Kept as a static method (no
	 * constructor / state) so Activator can call it without owning an
	 * instance.
	 */
	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_checkout_assembly_experiment (
			store_id INT UNSIGNED NOT NULL DEFAULT 0,
			enabled TINYINT(1) NOT NULL DEFAULT 0,
			traffic_split_pct TINYINT NOT NULL DEFAULT 50,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (store_id)
		) {$charset_collate};";
	}
}
