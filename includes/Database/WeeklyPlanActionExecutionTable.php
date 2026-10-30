<?php
/**
 * Schema definition for the typed weekly-plan action execution
 * audit table (wp_mbawoo_reports_weekly_plan_action_execution).
 *
 * One row per "Execute" click in the weekly plan admin UI. Holds the
 * dispatched action type, payload + executor return (`notes` JSON),
 * and the rolling 14-day attribution accumulator
 * (`revenue_delta_14d`) used by AttributionTracker to credit
 * line-item revenue to the action.
 *
 * Columns:
 *   id                 BIGINT UNSIGNED  Surrogate primary key.
 *   action_type        VARCHAR(48)      Matches PromptBuilder::VALID_ACTION_TYPES.
 *   outcome_status     VARCHAR(16)      pending | succeeded | failed.
 *   executed_at        DATETIME         UTC timestamp of the Execute click.
 *   executed_by        VARCHAR(64)      WP user id of the operator.
 *   notes              LONGTEXT         JSON: { headline, payload, detail, url }.
 *   revenue_delta_14d  DECIMAL(14,4)    Nullable; cumulative attributed revenue.
 *
 * Indexes:
 *   - executed_at: AttributionTracker reads pending rows by window.
 *   - status_executed: dashboard "last 7 days" rollup.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class WeeklyPlanActionExecutionTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_weekly_plan_action_execution (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			action_type VARCHAR(48) NOT NULL,
			outcome_status VARCHAR(16) NOT NULL DEFAULT 'pending',
			executed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			executed_by VARCHAR(64) NOT NULL DEFAULT '0',
			notes LONGTEXT NULL,
			revenue_delta_14d DECIMAL(14,4) NULL DEFAULT NULL,
			PRIMARY KEY (id),
			KEY executed_at (executed_at),
			KEY status_executed (outcome_status, executed_at),
			KEY action_type (action_type)
		) {$charset_collate};";
	}
}
