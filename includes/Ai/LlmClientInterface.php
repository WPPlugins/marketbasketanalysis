<?php
/**
 * Provider-agnostic single-turn LLM client contract.
 *
 * Implementations wrap one upstream provider (Anthropic, OpenAI,
 * future Gemini/Ollama/etc.) and expose:
 *
 *   - is_configured(): bool — true when this provider has a usable
 *     API key set. Lets callers / factories check before dispatching
 *     a request that would otherwise throw.
 *
 *   - send_prompt(user, system): string — single-turn request,
 *     returns the model's reply as a plain string. Throws on
 *     misconfiguration or transport failure so callers can render
 *     a clean error.
 *
 * Designed for job-runner contexts (no admin session). Caller is
 * responsible for batching prompts to fit each provider's context
 * window.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Ai;

defined( 'ABSPATH' ) || exit;

interface LlmClientInterface {

	public function is_configured(): bool;

	/**
	 * @throws \RuntimeException     When the request fails or the
	 *                               response is malformed.
	 * @throws LlmRateLimitException When the provider keeps returning
	 *                               HTTP 429 after the retry budget is
	 *                               spent (a subtype of RuntimeException,
	 *                               so existing catches still hold).
	 */
	public function send_prompt( string $user_prompt, ?string $system_prompt = null ): string;

	/**
	 * Register an observer invoked before each 429 backoff wait, so a
	 * caller (the mining path) can surface a live rate-limit diagnostic.
	 * Pass null to clear. The observer receives one assoc array:
	 * { provider, status, attempt, max_attempts, wait_seconds }.
	 */
	public function set_retry_notifier( ?callable $notifier ): void;
}
