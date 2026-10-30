<?php
/**
 * Raised when an LLM provider keeps returning HTTP 429 (Too Many
 * Requests) after the retry/backoff budget in LlmRetry is spent.
 *
 * A distinct type so callers can tell a transient provider throttle
 * apart from a genuine misconfiguration (bad key, wrong model). The
 * mining path (AiCatalogEngine / JobRunner) maps this to a clear
 * "waiting on the rate limit, this is expected" state instead of the
 * misleading "check your API key" message a bare RuntimeException would
 * carry, and it never leaks the raw 429 response body onto the Jobs
 * page.
 *
 * Matches the BigCommerce build's treatment of a spent rate-limit
 * budget: a customer-facing, self-explaining terminal state rather than
 * a raw HTTP error.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Ai;

defined( 'ABSPATH' ) || exit;

final class LlmRateLimitException extends \RuntimeException {

	/**
	 * @param string $provider_label Human-readable provider name (e.g. "Anthropic").
	 * @param int    $attempts       How many 429 responses were seen before giving up.
	 */
	public function __construct(
		private readonly string $provider_label,
		private readonly int $attempts,
		string $message = ''
	) {
		if ( $message === '' ) {
			$message = sprintf(
				'The %s rate limit is still throttling after %d automatic retries. Wait a few minutes, then run the analysis again.',
				esc_html( $provider_label ),
				$attempts
			);
		}
		parent::__construct( $message );
	}

	public function provider_label(): string {
		return $this->provider_label;
	}

	public function attempts(): int {
		return $this->attempts;
	}
}
