<?php
/**
 * Schema definition for the chat usage event table
 * (wp_mbawoo_reports_chat_usage_event).
 *
 * One row per LLM round-trip. Feeds the per-shop monthly token cap +
 * the admin "current month usage" panel.
 *
 * Columns:
 *   id              BIGINT UNSIGNED Surrogate primary key.
 *   conversation_id BIGINT UNSIGNED FK to wp_mbawoo_reports_chat_conversation.id.
 *   tokens_in       INT UNSIGNED    Prompt tokens.
 *   tokens_out      INT UNSIGNED    Completion tokens.
 *   model           VARCHAR(64)     Model id from the provider.
 *   completed_at    DATETIME        UTC timestamp.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class ChatUsageEventTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_chat_usage_event (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			conversation_id BIGINT UNSIGNED NOT NULL,
			tokens_in INT UNSIGNED NOT NULL DEFAULT 0,
			tokens_out INT UNSIGNED NOT NULL DEFAULT 0,
			model VARCHAR(64) NOT NULL DEFAULT '',
			completed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY completed_at (completed_at)
		) {$charset_collate};";
	}
}
