<?php
/**
 * Picks an LlmClientInterface implementation based on the merchant's
 * configured provider. Same name => class registry pattern the
 * Magento module uses, kept simple for WC (no DI container).
 *
 * Provider is read from `mbawoo_ai_provider` option. Defaults to
 * "anthropic" so existing installs keep working without touching
 * settings.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Ai;

defined( 'ABSPATH' ) || exit;

final class AiClientFactory {

	public const DEFAULT_PROVIDER = 'anthropic';

	/**
	 * @return string[] Lowercase provider names this factory can construct.
	 */
	public static function supported_providers(): array {
		return array( 'anthropic', 'openai' );
	}

	/**
	 * Canonical "is the merchant's BYO LLM key configured?" check.
	 *
	 * Builds the merchant-selected provider's client and asks it whether
	 * its API key is set. This is the single source of truth admin
	 * surfaces (Weekly Plan, onboarding) use to decide whether to show
	 * the LLM-key setup walkthrough: it reads the same provider option +
	 * the same per-provider key option the runtime path uses, so the UI
	 * never disagrees with what build_plan() would actually do.
	 *
	 * An unknown / unconstructable provider counts as "not configured"
	 * rather than raising, since the only sensible UI response is the
	 * same setup walkthrough.
	 */
	public function is_configured(): bool {
		try {
			return $this->create()->is_configured();
		} catch ( \Throwable $_e ) {
			return false;
		}
	}

	/**
	 * The client an AI feature uses, chosen in this order:
	 *
	 *   1. the merchant's own provider key, when one is set. Their own key
	 *      always wins: no call goes to MBA's servers;
	 *   2. MBA's managed AI, when MBA Plus is connected and the merchant
	 *      switched it on (ManagedAiClient::is_available());
	 *   3. otherwise the own-key client, unconfigured, so callers see
	 *      is_configured() === false and skip the feature.
	 *
	 * The managed client answers the three managed tasks (pairings, sense
	 * check, bundle copy) through its own methods. It does not take a free
	 * prompt, so the prompt-only features keep calling create().
	 */
	public function select(): LlmClientInterface {
		try {
			$own = $this->create();
		} catch ( \Throwable $e ) {
			$own = new ClaudeClient();
		}
		if ( $own->is_configured() ) {
			return $own;
		}
		if ( ManagedAiClient::is_available() ) {
			return new ManagedAiClient();
		}
		return $own;
	}

	/** True when any AI is usable: the merchant's own key, or managed AI. */
	public function ai_available(): bool {
		try {
			return $this->select()->is_configured();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Build the merchant-selected provider's client.
	 *
	 * @throws \RuntimeException When the provider name is unknown.
	 */
	public function create(): LlmClientInterface {
		$name = strtolower( trim( (string) get_option( 'mbawoo_ai_provider', self::DEFAULT_PROVIDER ) ) );
		if ( $name === '' ) {
			$name = self::DEFAULT_PROVIDER;
		}
		return match ( $name ) {
			'anthropic' => new ClaudeClient(),
			'openai'    => new OpenAiClient(),
			default     => throw new \RuntimeException(
				sprintf(
					'Unknown AI provider "%s". Supported: %s',
					esc_html( $name ),
					esc_html( implode( ', ', self::supported_providers() ) )
				)
			),
		};
	}
}
