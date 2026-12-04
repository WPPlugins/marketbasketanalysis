<?php
/**
 * AI-generated merchant-facing copy for a WooCommerce bundle.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Mining;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Observability\Logger;
use MarketBasketAnalysis\WooCommerce\Ai\AiClientFactory;
use MarketBasketAnalysis\WooCommerce\Ai\LlmClientInterface;
use MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient;

/**
 * WooCommerce port of
 * packages/bigcommerce/app/services/ai/bundleCopy.server.ts (itself a
 * port of the Shopify generateBundleCopy.server.ts), adapted to the WC
 * build:
 *
 *   - the merchant brings their own LLM key (the same key the catalog
 *     enricher + weekly plan use), read through the existing
 *     Ai\AiClientFactory / Ai\ClaudeClient. There is no hosted
 *     AI path: the merchant pays their provider directly.
 *   - the WooCommerce bundle artifact is a BundleProposal (a NAME plus an
 *     admin-facing description) the merchant approves before it goes live,
 *     so this returns a `name` + `description` pair, matching the BC route.
 *
 * Gating: this gates purely on whether the store has a usable BYO LLM
 * key (AiClientFactory::is_configured), the same way the BC weekly-plan
 * generator + the catalog enricher do. ai_catalog and the AI bundle copy
 * are bring-your-own-key features, so key presence IS the only gate.
 *
 * Best-effort: generate() returns null on any failure (no key / malformed
 * response / transport error) so the caller falls back to its templated
 * copy without breaking the proposal flow. templated() is pure +
 * deterministic, so the editable copy form always has something to show
 * even with no AI key.
 *
 * No PII: the prompt carries only product titles, which the caller has
 * already resolved through wc_get_product(). No customer data is sent.
 */
final class BundleCopyGenerator {

	/** Column-width caps the BundleProposal name / description respect. */
	private const NAME_MAX_CHARS        = 120;
	private const DESCRIPTION_MAX_CHARS = 2000;

	/** Max product titles to send to the model, so the prompt stays small. */
	private const MAX_TITLES = 8;

	private readonly Logger $logger;

	/**
	 * The factory is injected so a test can hand in a stub; defaults to the
	 * real merchant-provider factory, which reads the configured provider +
	 * its BYO key from options. The logger is the same injectable
	 * wc_get_logger() wrapper the rest of the plugin uses (matches the
	 * Cron\Dispatcher + Rationale\Budget injection pattern).
	 */
	public function __construct(
		private readonly AiClientFactory $factory = new AiClientFactory(),
		?Logger $logger = null
	) {
		$this->logger = $logger ?? new Logger();
	}

	/**
	 * Deterministic templated copy, used as the default-filled fallback when
	 * no BYO LLM key is configured (or the merchant wants a starting point
	 * before regenerating). Pure: the name mirrors the "Bundle: A + B"
	 * proposed_name the promoter templates, and the description is a plain
	 * one-liner. Returns null only when no titles are supplied (nothing to
	 * describe).
	 *
	 * @param string[] $titles Product titles, already resolved + non-empty.
	 * @return array{name:string, description:string}|null
	 */
	public function templated( array $titles ): ?array {
		$clean = $this->clean_titles( $titles );
		if ( $clean === array() ) {
			return null;
		}
		$joined      = implode( ' + ', array_slice( $clean, 0, 3 ) );
		$name        = $this->clip( 'Bundle: ' . $joined, self::NAME_MAX_CHARS );
		$description = $this->clip(
			sprintf(
				/* translators: %s: comma-separated product titles in the bundle */
				__( '%s together, offered as one bundle so customers get the full set in a single add to cart.', 'marketbasketanalysis' ),
				implode( ', ', $clean )
			),
			self::DESCRIPTION_MAX_CHARS
		);
		return array(
			'name'        => $name,
			'description' => $description,
		);
	}

	/**
	 * Generate bundle copy with the merchant's BYO LLM provider. Returns the
	 * {name, description} pair, or null when no key is configured or the call
	 * fails / returns malformed JSON, so the caller falls back to templated().
	 *
	 * @param string[] $titles Product titles, already resolved + non-empty.
	 * @return array{name:string, description:string}|null
	 */
	public function generate( array $titles ): ?array {
		$clean = $this->clean_titles( $titles );
		if ( $clean === array() ) {
			return null;
		}

		$client = $this->configured_client();
		if ( $client === null ) {
			return null;
		}

		// MBA's managed AI (Plus, opted in, no own key) writes the copy on
		// the hosted backend from the product names alone. Any failure
		// (budget spent, unavailable) falls back to the templated copy.
		if ( $client instanceof ManagedAiClient ) {
			$result = $client->bundle_copy( $clean );
			$name   = $this->clip( trim( (string) ( $result['name'] ?? '' ) ), self::NAME_MAX_CHARS );
			if ( ! $result['ok'] || $name === '' ) {
				return null;
			}
			return array(
				'name'        => $name,
				'description' => $this->clip( trim( (string) ( $result['description'] ?? '' ) ), self::DESCRIPTION_MAX_CHARS ),
			);
		}

		$lines = array();
		foreach ( $clean as $title ) {
			$lines[] = '- ' . $title;
		}

		$user_prompt =
			"Products in the bundle:\n" .
			implode( "\n", $lines ) .
			"\n\nGenerate marketing copy for a single bundle offering all of " .
			'the above together. Return JSON only with these keys: name ' .
			'(~6 words, headline-style; no quotes or trademark symbols), ' .
			'description (1-2 sentences saying what the bundle is for and why ' .
			'the items work together). Plain text, no markdown.';

		$system_prompt =
			'You are an ecommerce merchandiser writing concise, ' .
			'conversion-focused bundle copy for a WooCommerce store. Reply ' .
			'with a single JSON object only. No preamble, no markdown fences.';

		try {
			$response = $client->send_prompt( $user_prompt, $system_prompt );
		} catch ( \Throwable $e ) {
			$this->logger->warning( '[bundle-copy] AI call failed: ' . $e->getMessage() );
			return null;
		}

		return $this->shape_response( $response );
	}

	/**
	 * Resolve product titles for a set of WooCommerce product ids, preferring
	 * the product name and falling back to the SKU. Unresolved ids are
	 * dropped, so the generator + the templated fallback see the same titles
	 * the proposal card renders. Order is preserved.
	 *
	 * @param int[] $product_ids
	 * @return string[]
	 */
	public static function resolve_titles( array $product_ids ): array {
		$titles = array();
		foreach ( $product_ids as $id ) {
			$pid = (int) $id;
			if ( $pid <= 0 ) {
				continue;
			}
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
			if ( ! ( $product instanceof \WC_Product ) ) {
				continue;
			}
			$title = trim( (string) $product->get_name() );
			if ( $title === '' ) {
				$title = trim( (string) $product->get_sku() );
			}
			if ( $title !== '' ) {
				$titles[] = $title;
			}
		}
		return $titles;
	}

	/**
	 * Build the merchant-selected provider's client, but only when it has a
	 * usable BYO key. Returns null otherwise (no key => fall back to
	 * templated copy). An unconstructable provider also resolves to null.
	 */
	private function configured_client(): ?LlmClientInterface {
		try {
			// The merchant's own key when set, else managed AI when available.
			$client = $this->factory->select();
		} catch ( \Throwable $e ) {
			return null;
		}
		return $client->is_configured() ? $client : null;
	}

	/**
	 * Parse the model's reply into the {name, description} pair. Strips
	 * optional ```json fences the model sometimes adds, requires a non-empty
	 * name, and clips both fields to the proposal column widths. Returns null
	 * on malformed JSON or an empty name.
	 *
	 * @return array{name:string, description:string}|null
	 */
	private function shape_response( string $raw ): ?array {
		$cleaned = trim( $raw );
		$cleaned = (string) preg_replace( '/^```(?:json)?\s*|\s*```$/m', '', $cleaned );

		$parsed = json_decode( $cleaned, true );
		if ( ! is_array( $parsed ) ) {
			$this->logger->warning( '[bundle-copy] malformed JSON from AI: ' . substr( $raw, 0, 200 ) );
			return null;
		}

		$name = $this->clip( trim( (string) ( $parsed['name'] ?? '' ) ), self::NAME_MAX_CHARS );
		if ( $name === '' ) {
			return null;
		}
		return array(
			'name'        => $name,
			'description' => $this->clip( trim( (string) ( $parsed['description'] ?? '' ) ), self::DESCRIPTION_MAX_CHARS ),
		);
	}

	/**
	 * Trim, drop empties, cap the count. Shared by templated() + generate()
	 * so both work off the same title list.
	 *
	 * @param string[] $titles
	 * @return string[]
	 */
	private function clean_titles( array $titles ): array {
		$out = array();
		foreach ( $titles as $title ) {
			$trimmed = trim( (string) $title );
			if ( $trimmed !== '' ) {
				$out[] = $trimmed;
			}
			if ( count( $out ) >= self::MAX_TITLES ) {
				break;
			}
		}
		return $out;
	}

	/** Clip a string to a max length, preserving multibyte, with an ellipsis. */
	private function clip( string $value, int $max ): string {
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
		if ( $len <= $max ) {
			return $value;
		}
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max - 1 ) : substr( $value, 0, $max - 1 );
		return $cut . '…';
	}
}
