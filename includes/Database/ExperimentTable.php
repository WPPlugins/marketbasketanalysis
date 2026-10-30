<?php
/**
 * Schema definition for the merchant-run experiments table
 * (wp_mbawoo_reports_experiment).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

/**
 * One row per merchant-defined A/B experiment. This is the named
 * "Experiments" product layer on top of the per-feature measurement
 * engines already in the plugin (checkout assembly, rationale). The
 * FBT recommendations widget is the one surface this table also DRIVES
 * (the split is decided at render time off the running row); the other
 * surfaces are measurement-only and configured on their own pages.
 *
 * Mirrors the Shopify `Experiment` Prisma model at
 * packages/shopify/app/services/experiments/experiments.server.ts.
 *
 * Columns:
 *   experiment_id     BIGINT UNSIGNED  Surrogate primary key.
 *   store_id          INT UNSIGNED     Multisite scope (0 on single store).
 *   name              VARCHAR(191)     Merchant-chosen label.
 *   surface           VARCHAR(32)      fbt_recs | checkout_bundle | rationale.
 *   hypothesis        TEXT             Free-text "what we expect" note.
 *   goal_metric       VARCHAR(32)      conversion_rate | aov | revenue.
 *   control_arm       VARCHAR(64)      Human label for the control arm.
 *   treatment_arm     VARCHAR(64)      Human label for the treatment arm.
 *   traffic_split_pct TINYINT UNSIGNED 0..100 percent of traffic in treatment.
 *   status            VARCHAR(16)      draft | running | paused | stopped.
 *   created_at        DATETIME         Row creation (UTC).
 *   started_at        DATETIME NULL    First start, analytics window floor.
 *   stopped_at        DATETIME NULL    Stop time, analytics window ceiling.
 *
 * Indexes:
 *   store_surface_status — find the one running experiment per surface.
 *
 * Loaded from MarketBasketAnalysis\WooCommerce\Setup\Activator::create_tables() so re-activation +
 * the runtime dbDelta upgrade path both pick the schema up.
 */
final class ExperimentTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_experiment (
			experiment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			store_id INT UNSIGNED NOT NULL DEFAULT 0,
			name VARCHAR(191) NOT NULL DEFAULT '',
			surface VARCHAR(32) NOT NULL DEFAULT 'fbt_recs',
			hypothesis TEXT NULL,
			goal_metric VARCHAR(32) NOT NULL DEFAULT 'conversion_rate',
			control_arm VARCHAR(64) NOT NULL DEFAULT 'control',
			treatment_arm VARCHAR(64) NOT NULL DEFAULT 'treatment',
			traffic_split_pct TINYINT UNSIGNED NOT NULL DEFAULT 50,
			status VARCHAR(16) NOT NULL DEFAULT 'draft',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			started_at DATETIME NULL,
			stopped_at DATETIME NULL,
			PRIMARY KEY (experiment_id),
			KEY store_surface_status (store_id, surface, status)
		) {$charset_collate};";
	}
}
