<?php
/**
 * OpenAI implementation of LlmClientInterface.
 *
 * Calls the Chat Completions API at
 * https://api.openai.com/v1/chat/completions using the merchant's
 * own API key. Same merchant-owns-the-key architecture as
 * ClaudeClient; merchant picks provider in MBA Settings.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Ai;

defined( 'ABSPATH' ) || exit;

final class OpenAiClient implements LlmClientInterface {

	use LlmRetry;

	private const PROVIDER_LABEL          = 'OpenAI';
	private const ENDPOINT                = 'https://api.openai.com/v1/chat/completions';
	private const DEFAULT_MODEL           = 'gpt-4o-mini';
	private const DEFAULT_MAX_TOKENS      = 4096;
	private const REQUEST_TIMEOUT_SECONDS = 120;

	public function is_configured(): bool {
		return $this->resolve_api_key() !== '';
	}

	public function send_prompt( string $user_prompt, ?string $system_prompt = null ): string {
		$api_key = $this->resolve_api_key();
		if ( $api_key === '' ) {
			throw new \RuntimeException(
				'OpenAI API key is not configured. Set it in MBA Settings > AI Catalog Pairing.'
			);
		}

		$model = trim( (string) get_option( 'mbawoo_ai_openai_model', self::DEFAULT_MODEL ) );
		if ( $model === '' ) {
			$model = self::DEFAULT_MODEL;
		}

		$max_tokens = (int) get_option( 'mbawoo_ai_max_tokens', self::DEFAULT_MAX_TOKENS );
		if ( $max_tokens <= 0 ) {
			$max_tokens = self::DEFAULT_MAX_TOKENS;
		}

		$messages = array();
		if ( $system_prompt !== null && trim( $system_prompt ) !== '' ) {
			$messages[] = array(
				'role'    => 'system',
				'content' => $system_prompt,
			);
		}
		$messages[] = array(
			'role'    => 'user',
			'content' => $user_prompt,
		);

		$payload = array(
			'model'      => $model,
			'max_tokens' => $max_tokens,
			'messages'   => $messages,
		);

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
							'Authorization' => 'Bearer ' . $api_key,
							'Content-Type'  => 'application/json',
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
			throw new \RuntimeException( 'OpenAI API returned malformed JSON: ' . esc_html( $e->getMessage() ) );
		}

		// OpenAI shape: choices[0].message.content
		$text = (string) ( $decoded['choices'][0]['message']['content'] ?? '' );
		if ( $text === '' ) {
			throw new \RuntimeException( 'OpenAI API response contained no text content.' );
		}

		return $text;
	}

	private function resolve_api_key(): string {
		return trim( (string) get_option( 'mbawoo_ai_openai_api_key', '' ) );
	}
}
