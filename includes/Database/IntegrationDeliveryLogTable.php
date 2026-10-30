<?php
/**
 * Schema definition for the connector delivery-log table
 * (wp_mbawoo_reports_integration_delivery_log).
 *
 * One row per outbound message / inbound webhook resolution. Used
 * by the Slack + Linear delivery wrappers + webhook receivers and
 * surfaced on the admin status page.
 *
 * Columns:
 *   delivery_id      BIGINT UNSIGNED  surrogate PK
 *   provider         VARCHAR(32)
 *   store_id         INT UNSIGNED     0 on single-store WC
 *   weekly_plan_id   VARCHAR(64) NULL deliveries that are part of a weekly plan
 *   action_index     SMALLINT UNSIGNED NULL ordinal within the plan
 *   status           VARCHAR(16)      sent|error|delivered|completed
 *   external_ref     VARCHAR(255)     provider message id (slack ts, linear issue id)
 *   error_message    VARCHAR(512) NULL
 *   payload_summary  VARCHAR(512) NULL safe-to-log copy
 *   delivered_at     DATETIME
 *   completed_at     DATETIME NULL    set when the linked action lands in done state
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class IntegrationDeliveryLogTable {

	public const TABLE_SUFFIX = 'mbawoo_reports_integration_delivery_log';

	public static function table_name( string $prefix ): string {
		return $prefix . self::TABLE_SUFFIX;
	}

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		$table = self::table_name( $prefix );
		return "CREATE TABLE {$table} (
            delivery_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            provider VARCHAR(32) NOT NULL,
            store_id INT UNSIGNED NOT NULL DEFAULT 0,
            weekly_plan_id VARCHAR(64) NULL,
            action_index SMALLINT UNSIGNED NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'sent',
            external_ref VARCHAR(255) NOT NULL DEFAULT '',
            error_message VARCHAR(512) NULL,
            payload_summary VARCHAR(512) NULL,
            delivered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME NULL,
            PRIMARY KEY (delivery_id),
            KEY provider_store (provider, store_id),
            KEY provider_ref (provider, external_ref)
        ) {$charset_collate};";
	}
}
