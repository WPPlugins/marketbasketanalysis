<?php
/**
 * Schema for wp_mbawoo_reports_enrichment_event.
 *
 * Token-budget audit log for the catalog enrichment subsystem. One row
 * per LLM call (or budget short-circuit) so the admin dashboard can
 * sum the month-to-date spend + the monthly cap enforcer can compute
 * the rolling total.
 *
 * Ported from packages/shopify/app/services/catalog/budget.server.ts.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class EnrichmentEventTable {

	public const TABLE_SUFFIX = 'mbawoo_reports_enrichment_event';

	public static function table_name( string $prefix ): string {
		return $prefix . self::TABLE_SUFFIX;
	}

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		$table = self::table_name( $prefix );
		return "CREATE TABLE {$table} (
            event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            product_id BIGINT UNSIGNED NOT NULL,
            field_type VARCHAR(32) NOT NULL,
            tokens_in INT UNSIGNED NOT NULL DEFAULT 0,
            tokens_out INT UNSIGNED NOT NULL DEFAULT 0,
            from_cache TINYINT(1) NOT NULL DEFAULT 0,
            model VARCHAR(64) NOT NULL DEFAULT '',
            outcome VARCHAR(32) NOT NULL DEFAULT 'ok',
            generated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (event_id),
            KEY generated_at (generated_at),
            KEY product_field (product_id, field_type)
        ) {$charset_collate};";
	}
}
