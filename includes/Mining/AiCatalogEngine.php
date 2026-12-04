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
 * the plugin adds no cost of its own. (Plus stores with managed AI switched
 * on go through Mining\AiSuggestions and Ai\ManagedAiClient instead.)
 *
 * NO MADE-UP STATISTICS. A pair this engine returns is an AI suggestion,
 * not an observation, so its rule row says so: source `ai`, support 0 and
 * lift 0 (no order ever held the pair), the model's own confidence, and
 * the one-sentence reason. Earlier versions derived a support and a lift
 * from the confidence so the rows looked like order data; that is gone.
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
				. 'in MBA Settings > AI.'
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

		$parsed = $this->request_pairs( $catalog, $cfg );
		$rules  = $this->build_rules( $catalog, $cfg, $parsed );

		return new EngineRuleResult(
			$rules,
			new MiningMetrics(
				0, // transactions_analyzed: none, this engine reads no orders.
				count( $catalog ),
				count( $parsed ),
				count( $rules )
			)
		);
	}

	/**
	 * Ask the merchant's own provider for pairings and return them as
	 * suggestions (no rule rows). With $target_ids, only pairs that touch
	 * one of those products are returned, the target first.
	 *
	 * @param int[] $target_ids Products that need a pairing; empty for the whole catalog slice.
	 * @return list<array{a_id: int, b_id: int, confidence: float, reason: string}>
	 *
	 * @throws \RuntimeException When no key is configured or the provider call fails.
	 */
	public function suggest( MiningConfig $cfg, array $target_ids = array() ): array {
		if ( ! $this->llm->is_configured() ) {
			throw new \RuntimeException( 'AI catalog engine: no API key configured.' );
		}
		$catalog = $this->build_catalog_slice();
		if ( $catalog === array() ) {
			return array();
		}
		$this->llm->set_retry_notifier(
			function ( array $info ) use ( $cfg ): void {
				$this->record_rate_limited( $cfg->job_id(), $info );
			}
		);

		$valid = array();
		foreach ( $catalog as $p ) {
			$valid[ $p['id'] ] = true;
		}
		$targets = array_fill_keys( array_map( 'intval', $target_ids ), true );

		$out = array();
		foreach ( $this->request_pairs( $catalog, $cfg ) as $pair ) {
			if ( ! isset( $valid[ $pair['a_id'] ], $valid[ $pair['b_id'] ] ) || $pair['confidence'] <= 0.0 ) {
				continue;
			}
			if ( $targets !== array() ) {
				if ( ! isset( $targets[ $pair['a_id'] ] ) && ! isset( $targets[ $pair['b_id'] ] ) ) {
					continue;
				}
				if ( ! isset( $targets[ $pair['a_id'] ] ) ) {
					list( $pair['a_id'], $pair['b_id'] ) = array( $pair['b_id'], $pair['a_id'] );
				}
			}
			$out[] = $pair;
		}
		return $out;
	}

	/**
	 * One provider round trip: prompt, reply, parsed pairs.
	 *
	 * @param array<int, array{id: int, sku: string, name: string, price: float, category: string}> $catalog
	 * @return list<array{a_id: int, b_id: int, confidence: float, reason: string}>
	 */
	private function request_pairs( array $catalog, MiningConfig $cfg ): array {
		return $this->parse_response(
			$this->llm->send_prompt(
				$this->build_user_prompt( $catalog, $cfg ),
				$this->system_prompt()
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
	 * @return list<array{a_id: int, b_id: int, confidence: float, reason: string}>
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
				'reason'     => trim( wp_strip_all_tags( (string) ( $row['rationale'] ?? ( $row['reason'] ?? '' ) ) ) ),
			);
		}
		return $pairs;
	}

	/**
	 * Turn the suggestions into rule rows that say what they are: source
	 * `ai`, no support and no lift (no order held the pair), the model's
	 * own confidence, and its reason. The mining thresholds for support
	 * and lift do not apply; they measure orders.
	 *
	 * @param array<int, array{id: int, sku: string, name: string, price: float, category: string}> $catalog
	 * @param list<array{a_id: int, b_id: int, confidence: float, reason: string}> $pairs
	 * @return list<array{antecedent: int[], consequent_id: int, support: float, confidence: float, lift: float, revenue_score: float, source: string, ai_reason: string}>
	 */
	private function build_rules( array $catalog, MiningConfig $cfg, array $pairs ): array {
		$valid_ids = array();
		foreach ( $catalog as $p ) {
			$valid_ids[ $p['id'] ] = true;
		}

		$rules = array();
		foreach ( $pairs as $pair ) {
			if ( ! isset( $valid_ids[ $pair['a_id'] ], $valid_ids[ $pair['b_id'] ] ) ) {
				continue;
			}
			if ( $pair['confidence'] <= 0.0 ) {
				continue;
			}
			$rules[] = self::rule_row( $pair['a_id'], $pair['b_id'], $pair['confidence'], $pair['reason'] );

			if ( count( $rules ) >= $cfg->max_rules() ) {
				break;
			}
		}

		return $rules;
	}

	/**
	 * The one shape an AI suggestion is stored in.
	 *
	 * @return array{antecedent: int[], consequent_id: int, support: float, confidence: float, lift: float, revenue_score: float, source: string, ai_reason: string}
	 */
	public static function rule_row( int $a_id, int $b_id, float $confidence, string $reason ): array {
		return array(
			'antecedent'    => array( $a_id ),
			'consequent_id' => $b_id,
			'support'       => 0.0,
			'confidence'    => max( 0.0, min( 1.0, $confidence ) ),
			'lift'          => 0.0,
			'revenue_score' => 0.0,
			'source'        => PairSource::AI,
			'ai_reason'     => $reason,
		);
	}
}
