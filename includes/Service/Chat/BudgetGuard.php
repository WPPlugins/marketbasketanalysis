<?php
/**
 * Per-shop monthly chat-token budget. Mirrors the rationale-budget
 * pattern: the orchestrator queries this before each LLM call, and
 * short-circuits to a "budget reached" reply once the month's usage
 * reaches the budget.
 *
 * The budget protects the merchant's own AI provider bill (the chat runs
 * on their own Anthropic / OpenAI key). The merchant sets it under MBA
 * Settings, AI (OPT_MONTHLY_TOKEN_BUDGET); 0 means no monthly limit.
 *
 * Each conversation also has a hard cap (CONVERSATION_TOKEN_CAP) to
 * keep a single thread from running away. Per-conversation cap is
 * enforced in the orchestrator via the conversations.tokens_used
 * column.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Chat;

defined( 'ABSPATH' ) || exit;

final class BudgetGuard {

	/** Merchant-set monthly token budget for the assistant chat (0 = no limit). */
	public const OPT_MONTHLY_TOKEN_BUDGET = 'mbawoo_chat_monthly_token_budget';

	/** Budget a fresh install starts with. */
	public const DEFAULT_MONTHLY_TOKEN_BUDGET = 200000;

	public const CONVERSATION_TOKEN_CAP = 50000;

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * The month's token budget, from the merchant's setting. A budget of 0
	 * (or less) means no monthly limit.
	 */
	public function monthly_budget(): int {
		$budget = function_exists( 'get_option' )
			? (int) get_option( self::OPT_MONTHLY_TOKEN_BUDGET, self::DEFAULT_MONTHLY_TOKEN_BUDGET )
			: self::DEFAULT_MONTHLY_TOKEN_BUDGET;
		return $budget > 0 ? $budget : PHP_INT_MAX;
	}

	public function monthly_usage( ?int $now_ts = null ): int {
		$now_ts = $now_ts ?? time();
		$start  = gmdate( 'Y-m-01 00:00:00', $now_ts );
		$table  = $this->wpdb->prefix . 'mbawoo_reports_chat_usage_event';
		$row    = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT COALESCE(SUM(tokens_in + tokens_out), 0) AS total
				 FROM {$table}
				 WHERE completed_at >= %s",
				$start
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return 0;
		}
		return (int) $row['total'];
	}

	public function is_monthly_budget_exceeded( ?int $now_ts = null ): bool {
		return $this->monthly_usage( $now_ts ) >= $this->monthly_budget();
	}

	/**
	 * Best-effort recording of an LLM round-trip. Failures here MUST
	 * NOT propagate up — chat reply latency is more important than the
	 * audit row.
	 */
	public function record_usage(
		int $conversation_id,
		int $tokens_in,
		int $tokens_out,
		string $model
	): void {
		$table = $this->wpdb->prefix . 'mbawoo_reports_chat_usage_event';
		$this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$table}
					(conversation_id, tokens_in, tokens_out, model, completed_at)
				 VALUES (%d, %d, %d, %s, %s)",
				$conversation_id,
				max( 0, $tokens_in ),
				max( 0, $tokens_out ),
				$model,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
	}

	/** Rough approximation: ~4 chars/token. */
	public static function approximate_tokens( string $text ): int {
		if ( $text === '' ) {
			return 0;
		}
		return (int) ceil( strlen( $text ) / 4 );
	}
}
