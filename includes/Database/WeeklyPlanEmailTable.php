<?php
/**
 * Schema for the weekly-plan email log table
 * (wp_mbawoo_reports_weekly_plan_email).
 *
 * Idempotency + audit log for the daily weekly-plan email job. Every
 * send attempt (success, error, skipped-no-recipient, skipped-no-mailer)
 * writes a row so the 7-day debounce guard can short-circuit the next
 * fire from re-sending. Schema mirrors the BC Prisma model
 * (packages/bigcommerce/prisma/schema.prisma WeeklyPlanEmail) and the
 * Shopify model that preceded it.
 *
 * Columns:
 *   email_id         BIGINT auto-inc PK.
 *   sent_at          DATETIME UTC; KEY for the lastSent lookup.
 *   plan_snapshot_json LONGTEXT; JSON-encoded plan written at send
 *                       time so we can debug what we actually emailed.
 *   delivery_status  VARCHAR(32) - one of:
 *                       sent | error | skipped_no_recipient | skipped_no_mailer
 *
 * The WC plugin is single-store, so we don't carry a shop column;
 * the singleton scope is implicit.
 *
 * Loaded from MarketBasketAnalysis\WooCommerce\Setup\Activator::create_tables() so re-activation +
 * the runtime dbDelta upgrade path both pick the schema up.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class WeeklyPlanEmailTable {

	/**
	 * Build the CREATE TABLE statement for dbDelta.
	 */
	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_weekly_plan_email (
			email_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			plan_snapshot_json LONGTEXT NOT NULL,
			delivery_status VARCHAR(32) NOT NULL DEFAULT 'sent',
			PRIMARY KEY (email_id),
			KEY sent_at (sent_at),
			KEY delivery_status (delivery_status)
		) {$charset_collate};";
	}
}
