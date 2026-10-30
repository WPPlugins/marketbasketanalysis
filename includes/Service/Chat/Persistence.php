<?php
/**
 * AI merchandiser chat persistence.
 *
 * Three responsibilities:
 *   - create_conversation(user_id, title?)  -> new conversation row
 *   - append_message(conversation_id, role, content, token_count)
 *   - load_conversation(conversation_id, user_id) -> conversation + history
 *
 * Content shapes (JSON-encoded in `content`):
 *   user:      { text: string }
 *   assistant: { text: string, tool_calls?: ToolCallSpec[] }
 *   tool:      { tool_call_id, name, result }
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Chat;

defined( 'ABSPATH' ) || exit;

final class Persistence {

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Create a new conversation. Returns the inserted row id.
	 */
	public function create_conversation( int $user_id, string $title = '' ): int {
		$conversations = $this->wpdb->prefix . 'mbawoo_reports_chat_conversation';
		$now           = gmdate( 'Y-m-d H:i:s' );
		$title         = $title === '' ? 'New conversation' : $title;
		$ok            = $this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$conversations}
					(user_id, title, created_at, last_message_at, tokens_used)
				 VALUES (%d, %s, %s, %s, 0)",
				$user_id,
				$title,
				$now,
				$now
			)
		);
		if ( $ok === false ) {
			throw new \RuntimeException( 'create_conversation: DB error ' . esc_html( (string) $this->wpdb->last_error ) );
		}
		return (int) $this->wpdb->insert_id;
	}

	/**
	 * Append a message + bump the conversation's lastMessageAt / tokens.
	 *
	 * @param array<string,mixed> $content
	 */
	public function append_message(
		int $conversation_id,
		string $role,
		array $content,
		int $token_count
	): int {
		if ( ! in_array( $role, array( 'user', 'assistant', 'tool' ), true ) ) {
			throw new \InvalidArgumentException( 'role must be user|assistant|tool' );
		}
		$messages      = $this->wpdb->prefix . 'mbawoo_reports_chat_message';
		$conversations = $this->wpdb->prefix . 'mbawoo_reports_chat_conversation';

		$now    = gmdate( 'Y-m-d H:i:s' );
		$json   = wp_json_encode( $content );
		$json   = is_string( $json ) ? $json : '{}';
		$insert = $this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$messages}
					(conversation_id, role, content, token_count, created_at)
				 VALUES (%d, %s, %s, %d, %s)",
				$conversation_id,
				$role,
				$json,
				max( 0, $token_count ),
				$now
			)
		);
		if ( $insert === false ) {
			throw new \RuntimeException( 'append_message: DB error ' . esc_html( (string) $this->wpdb->last_error ) );
		}
		$message_id = (int) $this->wpdb->insert_id;

		// Best-effort bump; a partial failure here doesn't break the
		// stored message — the orchestrator catches + retries on the
		// next user turn.
		$this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$conversations}
				 SET last_message_at = %s,
				     tokens_used     = tokens_used + %d
				 WHERE id = %d",
				$now,
				max( 0, $token_count ),
				$conversation_id
			)
		);
		return $message_id;
	}

	/**
	 * Load a conversation + its full message history, owner-scoped.
	 *
	 * @return array{
	 *   id:int, user_id:int, title:string, created_at:string,
	 *   last_message_at:string, tokens_used:int,
	 *   messages:array<int, array{id:int, role:string, content:array<string,mixed>, token_count:int, created_at:string}>
	 * }|null
	 */
	public function load_conversation( int $conversation_id, int $user_id ): ?array {
		$conversations = $this->wpdb->prefix . 'mbawoo_reports_chat_conversation';
		$messages      = $this->wpdb->prefix . 'mbawoo_reports_chat_message';

		$conv = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$conversations} WHERE id = %d",
				$conversation_id
			),
			ARRAY_A
		);
		if ( ! is_array( $conv ) || (int) $conv['user_id'] !== $user_id ) {
			return null;
		}
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, role, content, token_count, created_at
				 FROM {$messages}
				 WHERE conversation_id = %d
				 ORDER BY created_at ASC, id ASC",
				$conversation_id
			),
			ARRAY_A
		);
		$msgs = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$msgs[] = array(
					'id'          => (int) $r['id'],
					'role'        => (string) $r['role'],
					'content'     => self::decode_content( (string) $r['content'] ),
					'token_count' => (int) $r['token_count'],
					'created_at'  => (string) $r['created_at'],
				);
			}
		}
		return array(
			'id'              => (int) $conv['id'],
			'user_id'         => (int) $conv['user_id'],
			'title'           => (string) $conv['title'],
			'created_at'      => (string) $conv['created_at'],
			'last_message_at' => (string) $conv['last_message_at'],
			'tokens_used'     => (int) $conv['tokens_used'],
			'messages'        => $msgs,
		);
	}

	/**
	 * Sidebar feed.
	 *
	 * @return array<int, array{id:int, title:string, last_message_at:string, tokens_used:int}>
	 */
	public function list_conversations( int $user_id, int $limit = 20 ): array {
		$limit = max( 1, min( 100, $limit ) );
		$table = $this->wpdb->prefix . 'mbawoo_reports_chat_conversation';
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, title, last_message_at, tokens_used
				 FROM {$table}
				 WHERE user_id = %d
				 ORDER BY last_message_at DESC
				 LIMIT %d",
				$user_id,
				$limit
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'id'              => (int) $r['id'],
				'title'           => (string) $r['title'],
				'last_message_at' => (string) $r['last_message_at'],
				'tokens_used'     => (int) $r['tokens_used'],
			);
		}
		return $out;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function decode_content( string $raw ): array {
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			return $decoded;
		}
		// Defensive: a corrupted row surfaces as { text: <raw> } so the
		// UI can still render a placeholder.
		return array( 'text' => $raw );
	}
}
