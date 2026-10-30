<?php
/**
 * AI merchandiser chat orchestrator — tool-calling loop driving the
 * LLM. Ported from packages/shopify/app/services/chat/orchestrator.server.ts.
 *
 * Public surface:
 *   handle_user_message(user_id, conversation_id, user_message)
 *     -> array{messages:array<int,array<string,mixed>>, finished:bool, reason?:string}
 *
 * Same JSON-shim tool-calling protocol as the Shopify port: each LLM
 * turn must respond with ONE JSON object, either:
 *
 *   {"tool_call": {"name": "...", "input": {...}}}
 *
 * to invoke a tool, or:
 *
 *   {"text": "..."}
 *
 * to give the user the final answer. Anything else is treated as a
 * final answer (defensive fallback so a misbehaving LLM doesn't loop).
 *
 * Caps:
 *   - MAX_TOOL_CALLS_PER_USER_MESSAGE bounds spend per user message.
 *   - Per-conversation cap (CONVERSATION_TOKEN_CAP) bounds thread-level
 *     spend.
 *   - Per-shop monthly cap bounds shop-wide spend; on overrun the
 *     orchestrator short-circuits to a "budget exhausted" reply without
 *     calling the LLM.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Chat;

use MarketBasketAnalysis\WooCommerce\Ai\LlmClientInterface;
use MarketBasketAnalysis\WooCommerce\Service\Chat\Tools\ToolRegistry;

defined( 'ABSPATH' ) || exit;

final class Orchestrator {

	public const MAX_TOOL_CALLS_PER_USER_MESSAGE = 5;
	public const MAX_LLM_TURNS                   = 6;

	public const SYSTEM_PROMPT = <<<'TXT'
You are an AI merchandiser for the MBA WooCommerce plugin.
You have access to the shop's mining + recommendation + forecast + opportunity data via tools.
Be concise, factual, cite tool outputs. Format your final answer with Markdown.

You must respond on every turn with exactly ONE JSON object on a single line, no prose around it.
- To call a tool, respond with: {"tool_call": {"name": "<tool_name>", "input": { ... }}}
- To give the final answer, respond with: {"text": "<your markdown answer>"}

Rules:
- Only call tools listed in the provided catalog. Invalid tool names return an error.
- After each tool result, decide whether to call another tool or finalize.
- Maximum 5 tool calls per user message; further calls will be rejected.
- Prefer fewer, well-targeted tool calls.
TXT;

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly Persistence $persistence,
		private readonly BudgetGuard $budget,
		private readonly ToolRegistry $tools,
		private readonly ?LlmClientInterface $llm = null
	) {}

	/**
	 * Handle one user message, persist every turn, and return the final
	 * transcript (user message + tool turns + assistant text).
	 *
	 * @return array{messages:array<int,array<string,mixed>>, finished:bool, reason?:string}
	 */
	public function handle_user_message(
		int $user_id,
		int $conversation_id,
		string $user_message
	): array {
		// 1. Budget guard.
		if ( $this->budget->is_monthly_budget_exceeded() ) {
			$reply = __( 'This store has reached the monthly token budget set for the AI assistant. An admin can raise it under MBA Settings, AI, or it resets next month.', 'marketbasketanalysis' );
			$this->persistence->append_message(
				$conversation_id,
				'user',
				array( 'text' => $user_message ),
				BudgetGuard::approximate_tokens( $user_message )
			);
			$assistant_id = $this->persistence->append_message(
				$conversation_id,
				'assistant',
				array( 'text' => $reply ),
				BudgetGuard::approximate_tokens( $reply )
			);
			return array(
				'messages' => array(
					array(
						'role'    => 'assistant',
						'id'      => $assistant_id,
						'content' => array( 'text' => $reply ),
					),
				),
				'finished' => true,
				'reason'   => 'budget_exhausted',
			);
		}

		// 2. Persist the user message.
		$this->persistence->append_message(
			$conversation_id,
			'user',
			array( 'text' => $user_message ),
			BudgetGuard::approximate_tokens( $user_message )
		);

		// 3. Run the tool-calling loop.
		$transcript = $this->build_transcript( $user_id, $conversation_id );
		$messages   = array();
		$tool_count = 0;

		for ( $turn = 0; $turn < self::MAX_LLM_TURNS; $turn++ ) {
			$llm_text = $this->llm_turn( $transcript );
			if ( $llm_text === null ) {
				$fallback   = 'The AI assistant is not configured. Add an API key under Settings to enable chat.';
				$msg_id     = $this->persistence->append_message(
					$conversation_id,
					'assistant',
					array( 'text' => $fallback ),
					BudgetGuard::approximate_tokens( $fallback )
				);
				$messages[] = array(
					'role'    => 'assistant',
					'id'      => $msg_id,
					'content' => array( 'text' => $fallback ),
				);
				return array(
					'messages' => $messages,
					'finished' => true,
					'reason'   => 'no_llm_configured',
				);
			}

			$parsed = self::parse_llm_envelope( $llm_text );
			if ( isset( $parsed['tool_call'] ) ) {
				if ( $tool_count >= self::MAX_TOOL_CALLS_PER_USER_MESSAGE ) {
					$reply      = 'I hit the tool-call cap for this turn. Here is what I have so far.';
					$msg_id     = $this->persistence->append_message(
						$conversation_id,
						'assistant',
						array( 'text' => $reply ),
						BudgetGuard::approximate_tokens( $reply )
					);
					$messages[] = array(
						'role'    => 'assistant',
						'id'      => $msg_id,
						'content' => array( 'text' => $reply ),
					);
					return array(
						'messages' => $messages,
						'finished' => true,
						'reason'   => 'tool_cap',
					);
				}

				++$tool_count;
				$tc          = $parsed['tool_call'];
				$tool_name   = (string) ( $tc['name'] ?? '' );
				$tool_input  = is_array( $tc['input'] ?? null ) ? $tc['input'] : array();
				$tool_result = $this->tools->dispatch( $tool_name, $tool_input );

				$call_id    = 'call_' . $turn;
				$msg_id     = $this->persistence->append_message(
					$conversation_id,
					'tool',
					array(
						'tool_call_id' => $call_id,
						'name'         => $tool_name,
						'result'       => $tool_result,
					),
					BudgetGuard::approximate_tokens( (string) wp_json_encode( $tool_result ) )
				);
				$messages[] = array(
					'role'    => 'tool',
					'id'      => $msg_id,
					'content' => array(
						'tool_call_id' => $call_id,
						'name'         => $tool_name,
						'result'       => $tool_result,
					),
				);
				// Feed the tool result back into the LLM transcript so
				// the next turn can use it.
				$transcript[] = array(
					'role'    => 'assistant',
					'content' => $llm_text,
				);
				$transcript[] = array(
					'role'    => 'user',
					'content' => 'Tool ' . $tool_name . ' returned: ' . (string) wp_json_encode( $tool_result ),
				);
				continue;
			}

			// Final text response.
			$reply      = isset( $parsed['text'] ) && is_string( $parsed['text'] )
				? $parsed['text']
				: $llm_text;
			$msg_id     = $this->persistence->append_message(
				$conversation_id,
				'assistant',
				array( 'text' => $reply ),
				BudgetGuard::approximate_tokens( $reply )
			);
			$messages[] = array(
				'role'    => 'assistant',
				'id'      => $msg_id,
				'content' => array( 'text' => $reply ),
			);
			return array(
				'messages' => $messages,
				'finished' => true,
			);
		}

		$final      = 'I exhausted my turn budget without producing a final answer. Try a more specific question.';
		$msg_id     = $this->persistence->append_message(
			$conversation_id,
			'assistant',
			array( 'text' => $final ),
			BudgetGuard::approximate_tokens( $final )
		);
		$messages[] = array(
			'role'    => 'assistant',
			'id'      => $msg_id,
			'content' => array( 'text' => $final ),
		);
		return array(
			'messages' => $messages,
			'finished' => true,
			'reason'   => 'turn_budget',
		);
	}

	/**
	 * Build the transcript prefix the LLM sees on the first turn:
	 * system prompt + tool catalog hint + prior conversation messages.
	 *
	 * @return array<int, array{role:string, content:string}>
	 */
	private function build_transcript( int $user_id, int $conversation_id ): array {
		$catalog = $this->tools->catalog();
		$intro   = self::SYSTEM_PROMPT . "\n\nAvailable tools:\n" . (string) wp_json_encode( $catalog );

		$transcript = array(
			array(
				'role'    => 'system',
				'content' => $intro,
			),
		);
		$conv       = $this->persistence->load_conversation( $conversation_id, $user_id );
		if ( $conv === null ) {
			return $transcript;
		}
		foreach ( $conv['messages'] as $m ) {
			$content = $m['content'];
			if ( isset( $content['text'] ) && is_string( $content['text'] ) ) {
				$transcript[] = array(
					'role'    => $m['role'] === 'assistant' ? 'assistant' : 'user',
					'content' => $content['text'],
				);
				continue;
			}
			if ( $m['role'] === 'tool' ) {
				$transcript[] = array(
					'role'    => 'user',
					'content' => 'Tool ' . ( $content['name'] ?? '' ) . ' returned: ' . (string) wp_json_encode( $content['result'] ?? null ),
				);
			}
		}
		return $transcript;
	}

	/**
	 * Run one LLM turn given the current transcript. Returns null when
	 * no LLM client is configured (the orchestrator then surfaces a
	 * "not configured" reply).
	 *
	 * @param array<int, array{role:string, content:string}> $transcript
	 */
	private function llm_turn( array $transcript ): ?string {
		if ( $this->llm === null || ! $this->llm->is_configured() ) {
			return null;
		}
		// Split out the system role; everything else feeds the user
		// prompt as a serialized transcript.
		$system_prompt = null;
		$user_prompt   = '';
		foreach ( $transcript as $t ) {
			if ( $t['role'] === 'system' ) {
				$system_prompt = ( $system_prompt ?? '' ) . $t['content'] . "\n";
				continue;
			}
			$user_prompt .= '<' . $t['role'] . '>' . $t['content'] . "\n";
		}
		try {
			$response = $this->llm->send_prompt( $user_prompt, $system_prompt );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! is_string( $response ) || $response === '' ) {
			return null;
		}
		return trim( $response );
	}

	/**
	 * Decode one LLM envelope. Supports the JSON-shim tool-call shape +
	 * the {"text": "..."} final shape; anything else is wrapped as a
	 * final-text envelope so a misbehaving model doesn't crash the loop.
	 *
	 * @return array<string,mixed>
	 */
	public static function parse_llm_envelope( string $raw ): array {
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array( 'text' => $raw );
		}
		if ( isset( $decoded['tool_call'] ) && is_array( $decoded['tool_call'] ) ) {
			return array( 'tool_call' => $decoded['tool_call'] );
		}
		if ( isset( $decoded['text'] ) && is_string( $decoded['text'] ) ) {
			return array( 'text' => $decoded['text'] );
		}
		return array( 'text' => $raw );
	}
}
