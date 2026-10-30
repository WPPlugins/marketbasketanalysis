<?php
/**
 * Retry + backoff for the single-turn LLM HTTP clients (ClaudeClient,
 * OpenAiClient).
 *
 * The only outbound call a mining run makes is the ai_catalog cold-start
 * engine reaching the merchant's own LLM provider. Providers throttle
 * with HTTP 429 (Too Many Requests) under load, and a bare non-2xx used
 * to fail the whole job with a "check your API key" message that blamed
 * the key for a transient throttle. This trait wraps the request in a
 * bounded retry loop that:
 *
 *   - gives a 429 a HIGHER attempt budget than other errors, since a
 *     throttle clears on its own where a 500 or a transport error may
 *     not;
 *   - honors the provider's Retry-After header (seconds or HTTP-date),
 *     capped so a long reset can never hang a worker past reason;
 *   - notifies an optional observer on each 429 wait, so the mining path
 *     can surface a live "waiting on the rate limit, this is expected"
 *     diagnostic instead of going silent;
 *   - raises LlmRateLimitException (not a bare RuntimeException) once the
 *     429 budget is spent, so callers can render a rate-limit-specific
 *     terminal state and keep the raw 429 body off the Jobs page.
 *
 * Mirrors the BigCommerce build, which gives 429 a higher retry budget,
 * honors the reset, and degrades rather than surfacing a raw HTTP error.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Ai;

defined( 'ABSPATH' ) || exit;

trait LlmRetry {

	/**
	 * Observer invoked before each 429 backoff wait. Receives one assoc
	 * array (provider, status, attempt, max_attempts, wait_seconds). Set by
	 * the mining path so a rate-limit pause shows up live in the run feed.
	 *
	 * @var callable|null
	 */
	private $retry_notifier = null;

	public function set_retry_notifier( ?callable $notifier ): void {
		$this->retry_notifier = $notifier;
	}

	/**
	 * Run the request through the retry loop and return the successful
	 * (2xx) response array. $do_request performs one attempt and returns
	 * the wp_remote_* result (an array on an HTTP response, a WP_Error on
	 * transport failure).
	 *
	 * @param string   $provider_label Human-readable provider name for messages.
	 * @param callable $do_request     fn(): array<string, mixed>|\WP_Error
	 *
	 * @return array<string, mixed> The successful response.
	 *
	 * @throws LlmRateLimitException When the 429 budget is spent.
	 * @throws \RuntimeException     On a terminal transport / HTTP error.
	 */
	protected function request_with_retry( string $provider_label, callable $do_request ): array {
		$rate_limit_hits = 0;
		$transient_hits  = 0;

		while ( true ) {
			$response = $do_request();

			if ( is_wp_error( $response ) ) {
				++$transient_hits;
				if ( $transient_hits >= LlmRetryPolicy::MAX_TRANSIENT_ATTEMPTS ) {
					throw new \RuntimeException(
						sprintf(
							'%s API transport error: %s',
							esc_html( $provider_label ),
							esc_html( $response->get_error_message() )
						)
					);
				}
				$this->pause( $this->backoff_seconds( $transient_hits ) );
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			if ( $code >= 200 && $code < 300 ) {
				/** @var array<string, mixed> $response */
				return $response;
			}

			if ( 429 === $code ) {
				++$rate_limit_hits;
				if ( $rate_limit_hits >= LlmRetryPolicy::MAX_RATE_LIMIT_ATTEMPTS ) {
					// Structured exception data (provider label, attempt count),
					// not output; callers escape the message where it is displayed.
					$rate_limited = new LlmRateLimitException( $provider_label, $rate_limit_hits );
					throw $rate_limited;
				}
				$wait = $this->rate_limit_wait_seconds( $response, $rate_limit_hits );
				$this->notify_retry(
					array(
						'provider'     => $provider_label,
						'status'       => 429,
						'attempt'      => $rate_limit_hits,
						'max_attempts' => LlmRetryPolicy::MAX_RATE_LIMIT_ATTEMPTS,
						'wait_seconds' => $wait,
					)
				);
				$this->pause( $wait );
				continue;
			}

			if ( $code >= 500 ) {
				++$transient_hits;
				if ( $transient_hits >= LlmRetryPolicy::MAX_TRANSIENT_ATTEMPTS ) {
					throw new \RuntimeException( esc_html( $this->http_error_message( $provider_label, $code, $response ) ) );
				}
				$this->pause( $this->backoff_seconds( $transient_hits ) );
				continue;
			}

			// Other 4xx (401, 400, 404, ...): a real misconfiguration, not a
			// transient blip, so retrying would only burn the merchant's quota.
			// Fail immediately with the check-key hint.
			throw new \RuntimeException( esc_html( $this->http_error_message( $provider_label, $code, $response ) ) );
		}
	}

	/**
	 * Wait for a 429, honoring the provider's Retry-After header (seconds
	 * or an HTTP-date) when present, otherwise exponential backoff. Capped
	 * at MAX_WAIT_SECONDS either way.
	 *
	 * @param array<string, mixed> $response
	 */
	private function rate_limit_wait_seconds( array $response, int $attempt ): int {
		$header = wp_remote_retrieve_header( $response, 'retry-after' );
		if ( is_array( $header ) ) {
			$header = $header[0] ?? '';
		}
		$header  = trim( (string) $header );
		$seconds = 0;

		if ( $header !== '' && is_numeric( $header ) ) {
			$seconds = (int) $header;
		} elseif ( $header !== '' ) {
			$timestamp = strtotime( $header );
			if ( $timestamp !== false ) {
				$seconds = max( 0, $timestamp - time() );
			}
		}

		if ( $seconds <= 0 ) {
			$seconds = $this->backoff_seconds( $attempt );
		}

		return (int) min( $seconds, LlmRetryPolicy::MAX_WAIT_SECONDS );
	}

	/** Exponential backoff for attempt N (1-based), capped at MAX_WAIT_SECONDS. */
	private function backoff_seconds( int $attempt ): int {
		$factor  = 2 ** max( 0, $attempt - 1 );
		$seconds = LlmRetryPolicy::BACKOFF_BASE_SECONDS * $factor;
		return (int) min( $seconds, LlmRetryPolicy::MAX_WAIT_SECONDS );
	}

	/**
	 * @param array<string, mixed> $response
	 */
	private function http_error_message( string $provider_label, int $code, array $response ): string {
		$body = (string) wp_remote_retrieve_body( $response );
		return sprintf(
			'%s API returned HTTP %d. Check the API key and model name. First 200 chars of body: %s',
			$provider_label,
			$code,
			substr( $body, 0, 200 )
		);
	}

	/** Sleep for the backoff wait. Filterable so hosts + the unit suite can shrink it. */
	protected function pause( int $seconds ): void {
		/**
		 * Filter the backoff wait, in whole seconds, before an LLM retry.
		 * Operators on latency-sensitive hosts can shrink it; the unit suite
		 * sets it to 0 so the retry path runs without real sleeps.
		 *
		 * @param int $seconds Computed wait (Retry-After honored, capped).
		 */
		$seconds = (int) apply_filters( 'mbawoo_llm_retry_wait_seconds', $seconds );
		if ( $seconds > 0 ) {
			sleep( $seconds );
		}
	}

	/**
	 * Fire the retry observer, if one is set. Best-effort: an observer that
	 * throws must never break the request it is observing.
	 *
	 * @param array{provider:string, status:int, attempt:int, max_attempts:int, wait_seconds:int} $info
	 */
	private function notify_retry( array $info ): void {
		if ( $this->retry_notifier === null ) {
			return;
		}
		try {
			( $this->retry_notifier )( $info );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
