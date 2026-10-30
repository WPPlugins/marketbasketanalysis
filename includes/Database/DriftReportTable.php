<?php
/**
 * Schema for the mining drift-report table
 * (wp_mbawoo_reports_drift_report).
 *
 * Replaces the transient-only stopgap that {@see \MarketBasketAnalysis\WooCommerce\Service\Mining\DriftAutoTrigger}
 * documents ("WC has no mbawoo_drift_report custom table yet... A follow-up
 * will replace the transient with a real table"). One row per recorded
 * comparison between the local FP-growth result and the hosted HUI result
 * on the same mining dataset, mirroring the Shopify app's `DriftReport` /
 * `DriftAlert` Prisma models.
 *
 * Two surfaces read this one table:
 *   - the Drift alerts admin page lists rows whose divergence exceeds the
 *     20% alert threshold (DriftAutoTrigger::DRIFT_ALERT_THRESHOLD);
 *   - the Hosted mining page's "Latest drift report" card reads the most
 *     recent row regardless of divergence.
 *
 * Columns:
 *   id                BIGINT UNSIGNED  Primary key (autoincrement).
 *   shared_itemsets   INT UNSIGNED     Itemsets present in both engines.
 *   local_only        INT UNSIGNED     Itemsets only the local engine found.
 *   hosted_only       INT UNSIGNED     Itemsets only the hosted engine found.
 *   top_k_difference  INT UNSIGNED     Shared itemsets whose rank swapped.
 *   divergence_total  DECIMAL(6,4)     Normalized 0..1 divergence score.
 *   rule_summary      VARCHAR(255)     Human-readable breakdown line.
 *   recorded_at       DATETIME         When the comparison was recorded.
 *
 * Loaded from MarketBasketAnalysis\WooCommerce\Setup\Activator::create_tables() so re-activation and
 * the runtime dbDelta upgrade path both pick the schema up.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class DriftReportTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_drift_report (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			shared_itemsets INT UNSIGNED NOT NULL DEFAULT 0,
			local_only INT UNSIGNED NOT NULL DEFAULT 0,
			hosted_only INT UNSIGNED NOT NULL DEFAULT 0,
			top_k_difference INT UNSIGNED NOT NULL DEFAULT 0,
			divergence_total DECIMAL(6,4) NOT NULL DEFAULT 0.0000,
			rule_summary VARCHAR(255) NOT NULL DEFAULT '',
			recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY recorded_at (recorded_at),
			KEY divergence_total (divergence_total)
		) {$charset_collate};";
	}
}
