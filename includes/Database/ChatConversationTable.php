<?php
/**
 * Schema definition for the AI merchandiser chat conversation table
 * (wp_mbawoo_reports_chat_conversation).
 *
 * One row per conversation. The companion table
 * wp_mbawoo_reports_chat_message holds the per-turn messages.
 *
 * Columns:
 *   id              BIGINT UNSIGNED  Surrogate primary key.
 *   user_id         BIGINT UNSIGNED  WP user id of the conversation owner.
 *   title           VARCHAR(255)     Display label shown in the sidebar.
 *   created_at      DATETIME         UTC timestamp.
 *   last_message_at DATETIME         UTC timestamp; powers "recent" sort.
 *   tokens_used     INT UNSIGNED     Running token total for the conversation.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class ChatConversationTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_chat_conversation (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			title VARCHAR(255) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_message_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			tokens_used INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			KEY user_last (user_id, last_message_at)
		) {$charset_collate};";
	}
}
