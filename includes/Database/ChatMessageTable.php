<?php
/**
 * Schema definition for the AI merchandiser chat message table
 * (wp_mbawoo_reports_chat_message).
 *
 * One row per turn. Content shapes (JSON-encoded in `content`):
 *   user:      { text: string }
 *   assistant: { text: string, tool_calls?: ToolCallSpec[] }
 *   tool:      { tool_call_id, name, result }
 *
 * Columns:
 *   id              BIGINT UNSIGNED  Surrogate primary key.
 *   conversation_id BIGINT UNSIGNED  FK to wp_mbawoo_reports_chat_conversation.id.
 *   role            VARCHAR(16)      user | assistant | tool.
 *   content         LONGTEXT         JSON-encoded content shape.
 *   token_count     INT UNSIGNED     Tokens consumed by this turn.
 *   created_at      DATETIME         UTC timestamp.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class ChatMessageTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_chat_message (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			conversation_id BIGINT UNSIGNED NOT NULL,
			role VARCHAR(16) NOT NULL DEFAULT 'user',
			content LONGTEXT NOT NULL,
			token_count INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY conversation_created (conversation_id, created_at)
		) {$charset_collate};";
	}
}
