<?php
/**
 * Schema definition for the autonomous-agent approval queue table
 * (wp_mbawoo_reports_agent_approval).
 *
 * Each row is a draft action the autonomous-merchandising agent
 * produced during a planner pass. The merchant approves or rejects
 * each row from the admin queue; "approved" rows are executed by the
 * normal weekly-plan action dispatcher; "rejected" rows are kept for
 * audit only.
 *
 * Columns:
 *   approval_id    BIGINT UNSIGNED  surrogate primary key
 *   plan_id        VARCHAR(64)      planner run identifier
 *   action_index   TINYINT UNSIGNED ordinal within the plan
 *   action_type    VARCHAR(64)      typed action key (cross_sell, bundle, ...)
 *   headline       VARCHAR(512)     human-readable summary
 *   rationale      TEXT             LLM rationale
 *   priority       VARCHAR(16)      low|medium|high
 *   payload_json   LONGTEXT         opaque executor payload
 *   status         VARCHAR(16)      queued|approved|rejected|expired
 *   autonomy_level VARCHAR(16)      manual|assisted|autonomous
 *   created_at     DATETIME         row creation timestamp
 *   decided_at     DATETIME NULL    when status moved away from queued
 *   decided_by     BIGINT NULL      WP user id that approved/rejected
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class AgentApprovalTable {

	public const TABLE_SUFFIX = 'mbawoo_reports_agent_approval';

	public const STATUS_QUEUED   = 'queued';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_REJECTED = 'rejected';
	public const STATUS_EXPIRED  = 'expired';

	public static function table_name( string $prefix ): string {
		return $prefix . self::TABLE_SUFFIX;
	}

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		$table = self::table_name( $prefix );
		return "CREATE TABLE {$table} (
            approval_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            plan_id VARCHAR(64) NOT NULL DEFAULT '',
            action_index TINYINT UNSIGNED NOT NULL DEFAULT 0,
            action_type VARCHAR(64) NOT NULL DEFAULT '',
            headline VARCHAR(512) NOT NULL DEFAULT '',
            rationale TEXT NULL,
            priority VARCHAR(16) NOT NULL DEFAULT 'medium',
            payload_json LONGTEXT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'queued',
            autonomy_level VARCHAR(16) NOT NULL DEFAULT 'assisted',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            decided_at DATETIME NULL,
            decided_by BIGINT UNSIGNED NULL,
            PRIMARY KEY (approval_id),
            KEY status_created (status, created_at),
            KEY plan_action (plan_id, action_index)
        ) {$charset_collate};";
	}
}
