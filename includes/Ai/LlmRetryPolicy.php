<?php
/**
 * Tuning constants for the LLM client retry/backoff loop (LlmRetry).
 *
 * These live on a class rather than inside the trait because trait
 * constants are only supported on PHP 8.2+, and the plugin targets PHP
 * 8.1. Keeping them here is single-sourced and 8.1-safe.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Ai;

defined( 'ABSPATH' ) || exit;

final class LlmRetryPolicy {

	/** How many 429 responses to ride out before giving up (higher budget). */
	public const MAX_RATE_LIMIT_ATTEMPTS = 5;

	/** How many transport / 5xx errors to ride out before giving up. */
	public const MAX_TRANSIENT_ATTEMPTS = 3;

	/** Exponential-backoff base, in seconds, when no Retry-After is given. */
	public const BACKOFF_BASE_SECONDS = 2;

	/** Hard ceiling on any single wait, so a huge Retry-After cannot hang a worker. */
	public const MAX_WAIT_SECONDS = 60;
}
