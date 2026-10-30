<?php
/**
 * Anthropic Claude implementation of LlmClientInterface.
 *
 * Calls the messages API at https://api.anthropic.com/v1/messages
 * using the merchant's own API key from settings. We never see the
 * key; it lives in wp_options on the merchant's server and is sent
 * over TLS direct to Anthropic for each request.
 *
 * Why this lives here and not behind our hosted backend: see the
 * architecture decision recorded in CLAUDE.md / docs. Short version:
 * merchant owns the data flow, owns the cost, owns the relationship
 * with Anthropic. We ship the plugin; they ship the bill.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Ai;

defined( 'ABSPATH' ) || exit;

final class ClaudeClient implements LlmClientInterface {

	use LlmRetry;

	private const PROVIDER_LABEL          = 'Anthropic';
	private const ENDPOINT                = 'https://api.anthropic.com/v1/messages';
	private const API_VERSION             = '2023-06-01';
	private const DEFAULT_MODEL           = 'claude-haiku-4-5';
	private const DEFAULT_MAX_TOKENS      = 4096;
	private const REQUEST_TIMEOUT_SECONDS = 120;

	public function is_configured(): bool {
		return $this->resolve_api_key() !== '';
	}

	public function send_prompt( string $user_prompt, ?string $system_prompt = null ): string {
		$api_key = $this->resolve_api_key();
		if ( $api_key === '' ) {
			throw new \RuntimeException(
				'Anthropic API key is not configured. Set it in MBA Settings > AI Catalog Pairing.'
			);
		}

		$model = trim( (string) get_option( 'mbawoo_ai_anthropic_model', self::DEFAULT_MODEL ) );
		if ( $model === '' ) {
			$model = self::DEFAULT_MODEL;
		}

		$max_tokens = (int) get_option( 'mbawoo_ai_max_tokens', self::DEFAULT_MAX_TOKENS );
		if ( $max_tokens <= 0 ) {
			$max_tokens = self::DEFAULT_MAX_TOKENS;
		}

		$payload = array(
			'model'      => $model,
			'max_tokens' => $max_tokens,
			'messages'   => array(
				array(
					'role'    => 'user',
					'content' => $user_prompt,
				),
			),
		);
		if ( $system_prompt !== null && trim( $system_prompt ) !== '' ) {
			$payload['system'] = $system_prompt;
		}

		$body_json = wp_json_encode( $payload, JSON_THROW_ON_ERROR );

		// Retry/backoff lives in LlmRetry: it gives a 429 a higher budget,
		// honors Retry-After, and raises LlmRateLimitException once the 429
		// budget is spent (never a raw HTTP-body error). The response here
		// is guaranteed 2xx.
		$response = $this->request_with_retry(
			self::PROVIDER_LABEL,
			static function () use ( $api_key, $body_json ) {
				return wp_remote_post(
					self::ENDPOINT,
					array(
						'timeout' => self::REQUEST_TIMEOUT_SECONDS,
						'headers' => array(
							'x-api-key'         => $api_key,
							'anthropic-version' => self::API_VERSION,
							'content-type'      => 'application/json',
						),
						'body'    => $body_json,
					)
				);
			}
		);

		$body = (string) wp_remote_retrieve_body( $response );

		try {
			$decoded = json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			throw new \RuntimeException( 'Anthropic API returned malformed JSON: ' . esc_html( $e->getMessage() ) );
		}

		if ( ! is_array( $decoded ) || ! isset( $decoded['content'] ) || ! is_array( $decoded['content'] ) ) {
			throw new \RuntimeException( 'Anthropic API response is missing content field.' );
		}

		$text = '';
		foreach ( $decoded['content'] as $block ) {
			if ( is_array( $block ) && ( $block['type'] ?? '' ) === 'text' ) {
				$text .= (string) ( $block['text'] ?? '' );
			}
		}

		if ( $text === '' ) {
			throw new \RuntimeException( 'Anthropic API response contained no text content.' );
		}

		return $text;
	}

	private function resolve_api_key(): string {
		return trim( (string) get_option( 'mbawoo_ai_anthropic_api_key', '' ) );
	}
}
