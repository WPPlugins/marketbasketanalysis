<?php
/**
 * AI catalog engine. Solves the cold-start problem: produces
 * association rules from catalog metadata alone, no order history
 * required.
 *
 * Architecture: sends a bounded slice of the catalog to the
 * merchant-configured LLM provider (Anthropic or OpenAI) via the
 * merchant's own API key. The plugin builds the prompt + parses
 * the response locally; we never see the merchant's catalog or
 * the LLM response. Same shape as the Magento module's
 * AiCatalogPairsEngine since the cross-platform unification.
 *
 * Bring-your-own-key: the merchant pays their AI provider directly and
 * the plugin adds no cost of its own.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

use MarketBasketAnalysis\WooCommerce\Diagnostics\DiagnosticEvents;
use MarketBasketAnalysis\WooCommerce\Ai\AiClientFactory;
use MarketBasketAnalysis\WooCommerce\Ai\LlmClientInterface;
use MarketBasketAnalysis\WooCommerce\Mining\EngineInterface;
use MarketBasketAnalysis\WooCommerce\Mining\EngineRuleResult;
use MarketBasketAnalysis\WooCommerce\Mining\MiningConfig;
use MarketBasketAnalysis\WooCommerce\Mining\MiningMetrics;

defined( 'ABSPATH' ) || exit;

final class AiCatalogEngine implements EngineInterface {

	private const ENGINE_NAME      = 'ai_catalog';
	private const MAX_CATALOG_SIZE = 500;

	/**
	 * Optional diagnostic sink. When present, a provider rate-limit pause
	 * inside the LLM call records a live `rate_limited` event (scoped to the
	 * running job) so the onboarding run feed can surface the "waiting on the
	 * rate limit, this is expected" message instead of going silent. Null in
	 * a bare DI construction; from_settings() wires the live store.
	 */
	private ?DiagnosticEvents $diagnostics;

	public function __construct(
		private readonly LlmClientInterface $llm,
		?DiagnosticEvents $diagnostics = null
	) {
		$this->diagnostics = $diagnostics;
	}

	/**
	 * Convenience constructor that picks the provider from settings
	 * via AiClientFactory. The DI-style constructor above is preferred
	 * in tests and for callers that already have a client built.
	 */
	public static function from_settings(): self {
		global $wpdb;
		return new self(
			( new AiClientFactory() )->create(),
			$wpdb instanceof \wpdb ? new DiagnosticEvents( $wpdb ) : null
		);
	}

	public function name(): string {
		return self::ENGINE_NAME;
	}

	/**
	 * @param array<int, int[]> $transactions  Ignored — this engine
	 *                                         doesn't read order history.
	 */
	public function mine( MiningConfig $cfg, array $transactions ): EngineRuleResult {
		if ( ! $this->llm->is_configured() ) {
			throw new \RuntimeException(
				'AI catalog engine: no API key configured. Set your Anthropic or OpenAI key '
				. 'in MBA Settings > AI Catalog Pairing.'
			);
		}

		$catalog = $this->build_catalog_slice();
		if ( $catalog === array() ) {
			return new EngineRuleResult( array(), new MiningMetrics( 0, 0, 0, 0 ) );
		}

		// Surface a provider rate-limit pause live in the run feed. The
		// LLM client (LlmRetry) fires this before each 429 backoff wait; it
		// rides the throttle out on its own, so the terminal outcome is
		// unchanged unless the whole 429 budget is spent.
		$this->llm->set_retry_notifier(
			function ( array $info ) use ( $cfg ): void {
				$this->record_rate_limited( $cfg->job_id(), $info );
			}
		);

		$response_text = $this->llm->send_prompt(
			$this->build_user_prompt( $catalog, $cfg ),
			$this->system_prompt()
		);

		$parsed = $this->parse_response( $response_text );

		$rules = $this->build_rules( $catalog, $cfg, $parsed );

		return new EngineRuleResult(
			$rules,
			new MiningMetrics(
				0, // transactions_analyzed — N/A for catalog-only mining
				count( $catalog ),
				count( $parsed ),
				count( $rules )
			)
		);
	}

	/**
	 * Record the live `rate_limited` diagnostic for a 429 backoff pause,
	 * scoped to the running job so the onboarding run feed surfaces it. No-op
	 * without a diagnostic sink (a bare DI construction). Best-effort:
	 * record_event never throws, so this can never break the mining call.
	 *
	 * @param array{provider?:string, attempt?:int, max_attempts?:int, wait_seconds?:int} $info
	 */
	private function record_rate_limited( int $job_id, array $info ): void {
		if ( $this->diagnostics === null ) {
			return;
		}
		$this->diagnostics->record_event(
			array(
				'category' => DiagnosticEvents::CATEGORY_LLM,
				'phase'    => 'mining',
				'level'    => DiagnosticEvents::LEVEL_WARN,
				'code'     => 'rate_limited',
				'message'  => "Waiting on the AI provider's rate limit. This is expected, it pauses and resumes on its own.",
				'job_id'   => $job_id,
				'detail'   => array(
					'provider'     => (string) ( $info['provider'] ?? '' ),
					'attempt'      => (int) ( $info['attempt'] ?? 0 ),
					'max_attempts' => (int) ( $info['max_attempts'] ?? 0 ),
					'wait_seconds' => (int) ( $info['wait_seconds'] ?? 0 ),
				),
			)
		);
	}

	/**
	 * @return array<int, array{id: int, sku: string, name: string, price: float, category: string}>
	 */
	private function build_catalog_slice(): array {
		// Visible, purchasable products only, oldest-first so the
		// catalog slice is stable across re-runs.
		$ids = wc_get_products(
			array(
				'limit'      => self::MAX_CATALOG_SIZE,
				'status'     => 'publish',
				'visibility' => 'visible',
				'orderby'    => 'date',
				'order'      => 'ASC',
				'return'     => 'ids',
			)
		);

		$catalog = array();
		foreach ( (array) $ids as $id ) {
			$product = wc_get_product( (int) $id );
			if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() ) {
				continue;
			}
			$cat_objs = get_the_terms( $product->get_id(), 'product_cat' );
			$category = '';
			if ( is_array( $cat_objs ) && $cat_objs !== array() ) {
				$category = (string) $cat_objs[0]->name;
			}
			$catalog[] = array(
				'id'       => $product->get_id(),
				'sku'      => (string) $product->get_sku(),
				'name'     => $product->get_name(),
				'price'    => (float) $product->get_price(),
				'category' => $category,
			);
		}
		return $catalog;
	}

	private function system_prompt(): string {
		return 'You are a merchandising expert identifying natural complement pairs from a catalog. '
			. 'Be conservative — only include pairs with a clear cross-use-case story. '
			. 'Reply with a single JSON object, no markdown fences, no preamble.';
	}

	/**
	 * @param array<int, array{id: int, sku: string, name: string, price: float, category: string}> $catalog
	 */
	private function build_user_prompt( array $catalog, MiningConfig $cfg ): string {
		$lines = array();
		foreach ( $catalog as $i => $p ) {
			$line = sprintf(
				'%d. id=%d sku=%s name="%s"',
				$i + 1,
				$p['id'],
				$p['sku'],
				$p['name']
			);
			if ( $p['category'] !== '' ) {
				$line .= sprintf( ' cat="%s"', $p['category'] );
			}
			if ( $p['price'] > 0 ) {
				$line .= sprintf( ' price=%.2f', $p['price'] );
			}
			$lines[] = $line;
		}

		// Cap pairs requested at max_rules; the model returns ≤ what
		// we ask. Anything above 200 wastes tokens.
		$requested_pairs = max( 10, min( 200, $cfg->max_rules() ) );

		return sprintf(
			"Catalog (%d products):\n%s\n\n"
			. 'Identify up to %d natural complement PAIRS — products a customer '
			. 'buying one of them would plausibly want to buy alongside. Skip obvious '
			. 'same-category substitutes (e.g. two camera bodies). Prefer pairs where '
			. "the products serve different roles in the same use case.\n\n"
			. "Reply with a single JSON object only, this shape:\n"
			. '{ "pairs": [ { "a_id": <int>, "b_id": <int>, "confidence": <0..1>, "rationale": "<short>" } ] }' . "\n\n"
			. 'Use the id values from the catalog above, not the line numbers.',
			count( $catalog ),
			implode( "\n", $lines ),
			$requested_pairs
		);
	}

	/**
	 * Decode the model's JSON reply. Tolerates the occasional
	 * markdown-fenced response despite the system prompt asking
	 * for raw JSON.
	 *
	 * @return list<array{a_id: int, b_id: int, confidence: float}>
	 */
	private function parse_response( string $response_text ): array {
		$cleaned = trim( $response_text );
		$cleaned = preg_replace( '/^```(?:json)?\s*\n?/', '', $cleaned );
		$cleaned = preg_replace( '/\n?```\s*$/', '', (string) $cleaned );

		try {
			$decoded = json_decode( (string) $cleaned, true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			throw new \RuntimeException(
				sprintf(
					'AI catalog engine: LLM returned non-JSON output. First 200 chars: %s',
					esc_html( substr( (string) $cleaned, 0, 200 ) )
				)
			);
		}

		if ( ! is_array( $decoded ) || ! isset( $decoded['pairs'] ) || ! is_array( $decoded['pairs'] ) ) {
			return array();
		}

		$pairs = array();
		foreach ( $decoded['pairs'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$a = (int) ( $row['a_id'] ?? 0 );
			$b = (int) ( $row['b_id'] ?? 0 );
			$c = (float) ( $row['confidence'] ?? 0.0 );
			if ( $a <= 0 || $b <= 0 || $a === $b ) {
				continue;
			}
			$pairs[] = array(
				'a_id'       => $a,
				'b_id'       => $b,
				'confidence' => max( 0.0, min( 1.0, $c ) ),
			);
		}
		return $pairs;
	}

	/**
	 * Synthesize rule rows in the same shape the deterministic
	 * engines emit. Support / lift are derived from the LLM's
	 * confidence so the downstream scorer can rank these rules
	 * alongside the real-data engines without special-casing.
	 *
	 * @param array<int, array{id: int, sku: string, name: string, price: float, category: string}> $catalog
	 * @param list<array{a_id: int, b_id: int, confidence: float}> $pairs
	 * @return list<array{antecedent: int[], consequent_id: int, support: float, confidence: float, lift: float}>
	 */
	private function build_rules( array $catalog, MiningConfig $cfg, array $pairs ): array {
		$valid_ids = array();
		foreach ( $catalog as $p ) {
			$valid_ids[ $p['id'] ] = true;
		}
		$catalog_size = count( $catalog );

		$rules = array();
		foreach ( $pairs as $pair ) {
			if ( ! isset( $valid_ids[ $pair['a_id'] ], $valid_ids[ $pair['b_id'] ] ) ) {
				continue;
			}
			$confidence = $pair['confidence'];
			if ( $confidence <= 0.0 || $confidence < $cfg->min_confidence() ) {
				continue;
			}

			// Synthesize support + lift that compose sensibly with
			// the deterministic engines when both run on the same
			// store. Support ≈ confidence × (1/4 of fake transactions);
			// lift ranges 1..5 based on confidence.
			$fake_txn_count = $catalog_size * 4;
			$support_count  = max( 2, (int) round( ( $confidence * $fake_txn_count ) / 4 ) );
			$support        = $support_count / $fake_txn_count;
			$lift           = 1.0 + $confidence * 4.0;

			if ( $lift < $cfg->min_lift() ) {
				continue;
			}

			$rules[] = array(
				'antecedent'    => array( $pair['a_id'] ),
				'consequent_id' => $pair['b_id'],
				'support'       => $support,
				'confidence'    => $confidence,
				'lift'          => $lift,
				// AI catalog rules have no revenue grounding (no
				// order history). Leave at 0 so the Opportunities
				// scorer falls back to confidence×lift, the only
				// meaningful signal on this engine.
				'revenue_score' => 0.0,
			);

			if ( count( $rules ) >= $cfg->max_rules() ) {
				break;
			}
		}

		return $rules;
	}
}
