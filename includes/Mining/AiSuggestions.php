<?php
/**
 * The two AI steps of a mining run: pairings for products with no order
 * evidence, and the sense check of the top order-based pairs.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

use MarketBasketAnalysis\WooCommerce\Ai\AiClientFactory;
use MarketBasketAnalysis\WooCommerce\Ai\LlmClientInterface;
use MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient;
use MarketBasketAnalysis\WooCommerce\Cost\CostResolver;
use MarketBasketAnalysis\WooCommerce\Diagnostics\DiagnosticEvents;
use MarketBasketAnalysis\WooCommerce\Repository\RuleRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Both steps run inside JobRunner::run() and NEVER fail the job: every
 * public method catches everything and returns a count. A 402 (Plus
 * required), 429 (this month's budget is spent) or 503 (AI unavailable)
 * from the managed backend ends the step quietly, records why in
 * OPT_STATUS for the Settings screen, and leaves the order-based results
 * exactly as they are.
 *
 * WHICH CLIENT. AiClientFactory::select(): the merchant's own key when one
 * is set, else MBA's managed AI when Plus is connected and the merchant
 * opted in, else nothing.
 *
 *   - Managed AI runs both steps on every completed analysis.
 *   - The merchant's own key runs the sense check on every completed
 *     analysis (one small request), and the pairings only when the run was
 *     started as an AI pairing run (the `ai_catalog` engine), because a
 *     whole-catalog prompt is the merchant's own spend.
 *
 * PAIRINGS (add_pairs). Only for products that lack order evidence: the
 * products of the catalog that appear in none of this run's order-based
 * rules. What is sent is catalog text only (id, name, first category,
 * price, and cost when set), never a customer or an order row. Requests
 * carry at most ManagedAiClient::MAX_PRODUCTS_PER_REQUEST products.
 *
 * A run does not pay for the same suggestion twice: the AI rows of the
 * previous completed run are carried into this one for every product that
 * still lacks order evidence, and only the products with no carried
 * suggestion are sent. When the backend answers `remaining > 0` (it
 * stopped before covering every target), this run stops asking; the
 * uncovered products have no suggestion, so the next scheduled run sends
 * them. Products the backend did cover are remembered for COVERED_TTL in
 * OPT_COVERED, so a product the AI found nothing for is not sent again on
 * every run.
 *
 * AI rows are stored as what they are (AiCatalogEngine::rule_row()):
 * source `ai`, support 0, lift 0, the model's confidence, the reason.
 *
 * SENSE CHECK (sense_check). The top SENSE_CHECK_PAIRS order-based pairs of
 * the finished run, each unordered pair once, are sent with the two
 * product names and categories and the number of orders that held both.
 * The verdict (`makes_sense` or `check`) and its reason are stored on the
 * pair's rule rows. Nothing is hidden or re-ranked by it.
 */
final class AiSuggestions {

	/** Last outcome of an AI step, for the Settings screen: array{code:string, at:int, resets_on?:string}. */
	public const OPT_STATUS = 'mbawoo_ai_last_status';

	/** Products the managed backend has covered: product id => unix time. */
	public const OPT_COVERED = 'mbawoo_ai_pairing_covered';

	public const STATUS_OK = 'ok';

	/** How long a covered product is left alone before it is sent again. */
	private const COVERED_TTL = 30 * DAY_IN_SECONDS;

	/** Order-based pairs the sense check covers. */
	public const SENSE_CHECK_PAIRS = 100;

	/** Suggestions asked for per product. */
	private const MAX_PAIRS_PER_TARGET = 3;

	/** Requests one run sends at most, so a huge catalog cannot hold a job open. */
	private const MAX_REQUESTS_PER_RUN = 4;

	/** AI rows one run stores at most. */
	private const MAX_AI_RULES = 500;

	private AiClientFactory $factory;

	private DiagnosticEvents $diagnostics;

	/** @var callable|null Returns the catalog; replaced in tests. */
	private $catalog_provider;

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly RuleRepository $rules,
		?AiClientFactory $factory = null,
		?DiagnosticEvents $diagnostics = null,
		?callable $catalog_provider = null
	) {
		$this->factory          = $factory ?? new AiClientFactory();
		$this->diagnostics      = $diagnostics ?? new DiagnosticEvents( $wpdb );
		$this->catalog_provider = $catalog_provider;
	}

	/**
	 * Add AI suggestions to a run for the products that lack order
	 * evidence. Returns the number of AI rows stored (carried plus new).
	 * Never throws.
	 *
	 * @param bool $explicit True when the merchant started this run as an AI pairing run.
	 */
	public function add_pairs( int $job_id, MiningConfig $cfg, bool $explicit = false ): int {
		try {
			$client = $this->factory->select();
			if ( ! $client->is_configured() ) {
				if ( $explicit ) {
					$this->note( $job_id, 'ai_not_set_up', "AI pairing was requested, but no AI is set up. Connect MBA Plus and switch on MBA's AI, or add your own AI key, in Settings.", DiagnosticEvents::LEVEL_WARN );
				}
				return 0;
			}
			$managed = $client instanceof ManagedAiClient;
			if ( ! $managed && ! $explicit ) {
				return 0;
			}

			$catalog = $this->catalog();
			if ( $catalog === array() ) {
				return 0;
			}
			$in_catalog = array();
			foreach ( $catalog as $product ) {
				$in_catalog[ (int) $product['id'] ] = true;
			}

			$evidence = $this->order_evidence( $job_id );
			$stored   = 0;
			$seen     = array();

			// Carry the previous run's suggestions for products that still
			// have no order evidence.
			$carried = array();
			foreach ( $this->previous_ai_rules( $job_id ) as $row ) {
				$a   = (int) $row['antecedent_single_id'];
				$b   = (int) $row['consequent_id'];
				$key = self::pair_key( $a, $b );
				if ( $a <= 0 || $b <= 0 || isset( $seen[ $key ] ) || isset( $evidence['pairs'][ $key ] ) ) {
					continue;
				}
				if ( isset( $evidence['products'][ $a ] ) || ! isset( $in_catalog[ $a ], $in_catalog[ $b ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$carried[]    = AiCatalogEngine::rule_row( $a, $b, (float) $row['confidence'], (string) ( $row['ai_reason'] ?? '' ) );
			}
			$carried = array_slice( $carried, 0, self::MAX_AI_RULES );
			if ( $carried !== array() ) {
				$stored += $this->rules->insert_for_job( $job_id, $carried );
			}
			$has_suggestion = array();
			foreach ( $carried as $rule ) {
				$has_suggestion[ (int) $rule['antecedent'][0] ] = true;
			}

			// The products to ask about: no order evidence, no carried
			// suggestion, not covered recently.
			$covered = $this->covered_map();
			$targets = array();
			foreach ( $catalog as $product ) {
				$id = (int) $product['id'];
				if ( isset( $evidence['products'][ $id ] ) || isset( $has_suggestion[ $id ] ) || isset( $covered[ $id ] ) ) {
					continue;
				}
				$targets[] = $id;
			}
			if ( $targets === array() ) {
				$this->set_status( self::STATUS_OK );
				return $stored;
			}

			$pairs = $managed
				? $this->managed_pairs( $client, $catalog, $targets, $job_id, $evidence['products'] )
				: $this->own_key_pairs( $client, $cfg, $targets );

			$new          = array();
			$target_index = array_fill_keys( $targets, true );
			foreach ( $pairs as $pair ) {
				$a = (int) $pair['a_id'];
				$b = (int) $pair['b_id'];
				if ( $a <= 0 || $b <= 0 || $a === $b || ! isset( $in_catalog[ $a ], $in_catalog[ $b ] ) ) {
					continue;
				}
				// The product that needed the suggestion goes first.
				if ( ! isset( $target_index[ $a ] ) && isset( $target_index[ $b ] ) ) {
					list( $a, $b ) = array( $b, $a );
				}
				$key = self::pair_key( $a, $b );
				if ( isset( $seen[ $key ] ) || isset( $evidence['pairs'][ $key ] ) || (float) $pair['confidence'] <= 0.0 ) {
					continue;
				}
				$seen[ $key ] = true;
				$new[]        = AiCatalogEngine::rule_row( $a, $b, (float) $pair['confidence'], (string) $pair['reason'] );
				if ( count( $new ) + count( $carried ) >= self::MAX_AI_RULES ) {
					break;
				}
			}
			if ( $new !== array() ) {
				$stored += $this->rules->insert_for_job( $job_id, $new );
			}

			$this->note(
				$job_id,
				'ai_pairs_added',
				sprintf( 'AI suggested %d pairs for products with no order evidence (%d carried from the previous run).', count( $new ), count( $carried ) ),
				DiagnosticEvents::LEVEL_INFO
			);
			return $stored;
		} catch ( \Throwable $e ) {
			$this->note( $job_id, 'ai_pairs_failed', 'AI pairing did not finish. The analysis is not affected.', DiagnosticEvents::LEVEL_WARN );
			return 0;
		}
	}

	/**
	 * Sense-check the top order-based pairs of a finished run. Returns the
	 * number of pairs that received a verdict. Never throws.
	 */
	public function sense_check( int $job_id, int $transactions ): int {
		try {
			$client = $this->factory->select();
			if ( ! $client->is_configured() ) {
				return 0;
			}
			$pairs = $this->top_order_pairs( $job_id, $transactions );
			if ( $pairs === array() ) {
				return 0;
			}

			if ( $client instanceof ManagedAiClient ) {
				$result = $client->sense_check( $pairs );
				if ( ! $result['ok'] ) {
					$this->set_status( (string) ( $result['error'] ?? ManagedAiClient::ERROR_TRANSPORT ), (string) ( $result['resets_on'] ?? '' ) );
					return 0;
				}
				$verdicts = $result['verdicts'] ?? array();
			} else {
				$verdicts = $this->own_key_verdicts( $client, $pairs );
			}

			$updated = 0;
			foreach ( $verdicts as $verdict ) {
				$value = PairSource::normalise_verdict( (string) $verdict['verdict'] );
				if ( $value === '' ) {
					continue;
				}
				$changed = $this->wpdb->query(
					$this->wpdb->prepare(
						'UPDATE %i SET ai_verdict = %s, ai_reason = %s
						WHERE job_id = %d AND source = %s
						AND ( ( antecedent_single_id = %d AND consequent_id = %d ) OR ( antecedent_single_id = %d AND consequent_id = %d ) )',
						$this->wpdb->prefix . 'mbawoo_rules',
						$value,
						(string) $verdict['reason'],
						$job_id,
						PairSource::ORDERS,
						(int) $verdict['a_id'],
						(int) $verdict['b_id'],
						(int) $verdict['b_id'],
						(int) $verdict['a_id']
					)
				);
				if ( false !== $changed ) {
					++$updated;
				}
			}
			$this->set_status( self::STATUS_OK );
			$this->note( $job_id, 'ai_sense_check', sprintf( 'AI sense-checked %d order-based pairs.', $updated ), DiagnosticEvents::LEVEL_INFO );
			return $updated;
		} catch ( \Throwable $e ) {
			$this->note( $job_id, 'ai_sense_check_failed', 'The AI sense check did not finish. The analysis is not affected.', DiagnosticEvents::LEVEL_WARN );
			return 0;
		}
	}

	/**
	 * Ask the managed backend, a request at a time, stopping at the first
	 * error or the first `remaining > 0`.
	 *
	 * @param array<int, array{id:int, title:string, type?:string, price:float, cost?:float}> $catalog
	 * @param int[]                                                                             $targets
	 * @param array<int, mixed>                                                                 $established Product id => anything, for products with order evidence.
	 * @return array<int, array{a_id:int, b_id:int, confidence:float, reason:string}>
	 */
	private function managed_pairs( ManagedAiClient $client, array $catalog, array $targets, int $job_id, array $established = array() ): array {
		$pairs    = array();
		$requests = 0;

		foreach ( self::pairing_requests( $catalog, $targets, $established ) as $request ) {
			if ( $requests >= self::MAX_REQUESTS_PER_RUN ) {
				break; // The next scheduled run continues with what is left.
			}
			++$requests;

			$result = $client->pairings( $request['products'], $request['targets'], self::MAX_PAIRS_PER_TARGET );
			if ( ! $result['ok'] ) {
				$error = (string) ( $result['error'] ?? ManagedAiClient::ERROR_TRANSPORT );
				$this->set_status( $error, (string) ( $result['resets_on'] ?? '' ) );
				$this->note( $job_id, 'ai_pairs_stopped', sprintf( 'AI pairing stopped (%s). The analysis is not affected; the next run tries again.', $error ), DiagnosticEvents::LEVEL_WARN );
				return $pairs;
			}
			foreach ( $result['pairs'] ?? array() as $pair ) {
				$pairs[] = $pair;
			}
			// The backend covers targets in the order sent.
			$this->remember_covered( array_slice( $request['targets'], 0, (int) ( $result['covered'] ?? 0 ) ) );
			if ( (int) ( $result['remaining'] ?? 0 ) > 0 ) {
				break; // It stopped early; the next scheduled run continues.
			}
		}
		$this->set_status( self::STATUS_OK );
		return $pairs;
	}

	/**
	 * Split the pairing work into requests of at most
	 * ManagedAiClient::MAX_PRODUCTS_PER_REQUEST products.
	 *
	 * The candidates are the WHOLE catalog, so a new product can pair with
	 * an established bestseller. A catalog that fits one request is sent
	 * whole, once. A larger one is sent as several requests, each carrying
	 * one share of the targets PLUS the established products (those with
	 * order evidence first, then the rest), so no target is confined to a
	 * slice of other new products.
	 *
	 * Pure: no WordPress calls.
	 *
	 * @param array<int, array{id:int, title:string, type?:string, price:float, cost?:float}> $catalog
	 * @param int[]                                                                             $targets
	 * @param array<int, mixed>                                                                 $established Product id => anything, for products with order evidence.
	 * @return array<int, array{products: array<int, array{id:int, title:string, type?:string, price:float, cost?:float}>, targets: int[]}>
	 */
	public static function pairing_requests( array $catalog, array $targets, array $established = array() ): array {
		$max = ManagedAiClient::MAX_PRODUCTS_PER_REQUEST;
		if ( $targets === array() || $catalog === array() ) {
			return array();
		}
		if ( count( $catalog ) <= $max ) {
			return array(
				array(
					'products' => array_values( $catalog ),
					'targets'  => array_values( $targets ),
				),
			);
		}

		$target_index = array_fill_keys( $targets, true );
		$by_id        = array();
		$proven       = array();
		$others       = array();
		foreach ( $catalog as $product ) {
			$id           = (int) $product['id'];
			$by_id[ $id ] = $product;
			if ( isset( $target_index[ $id ] ) ) {
				continue;
			}
			if ( isset( $established[ $id ] ) ) {
				$proven[] = $product;
			} else {
				$others[] = $product;
			}
		}
		$candidates = array_merge( $proven, $others );

		// Half of each request is targets, the rest is candidates.
		$share    = max( 1, intdiv( $max, 2 ) );
		$requests = array();
		foreach ( array_chunk( array_values( array_filter( $targets, static fn ( int $id ): bool => isset( $by_id[ $id ] ) ) ), $share ) as $chunk ) {
			$products = array();
			foreach ( $chunk as $id ) {
				$products[] = $by_id[ $id ];
			}
			$products   = array_merge( $products, array_slice( $candidates, 0, $max - count( $products ) ) );
			$requests[] = array(
				'products' => $products,
				'targets'  => $chunk,
			);
		}
		return $requests;
	}

	/**
	 * Pairings through the merchant's own provider key.
	 *
	 * @param int[] $targets
	 * @return array<int, array{a_id:int, b_id:int, confidence:float, reason:string}>
	 */
	private function own_key_pairs( LlmClientInterface $client, MiningConfig $cfg, array $targets ): array {
		return ( new AiCatalogEngine( $client, $this->diagnostics ) )->suggest( $cfg, $targets );
	}

	/**
	 * The sense check through the merchant's own provider key: one prompt.
	 *
	 * @param array<int, array{a:array{id:int, title:string, type?:string}, b:array{id:int, title:string, type?:string}, times_bought_together:int}> $pairs
	 * @return array<int, array{a_id:int, b_id:int, verdict:string, reason:string}>
	 */
	private function own_key_verdicts( LlmClientInterface $client, array $pairs ): array {
		$lines = array();
		foreach ( $pairs as $pair ) {
			$lines[] = sprintf(
				'a_id=%d "%s"%s | b_id=%d "%s"%s | bought together %d times',
				$pair['a']['id'],
				$pair['a']['title'],
				isset( $pair['a']['type'] ) ? ' (' . $pair['a']['type'] . ')' : '',
				$pair['b']['id'],
				$pair['b']['title'],
				isset( $pair['b']['type'] ) ? ' (' . $pair['b']['type'] . ')' : '',
				$pair['times_bought_together']
			);
		}
		$reply = $client->send_prompt(
			"These product pairs were bought together in a store's orders:\n" . implode( "\n", $lines )
			. "\n\nFor each pair, say whether recommending one product with the other makes sense to a shopper. "
			. 'Use "check" only when the pairing looks like a coincidence or would read as odd on a product page. '
			. "Reply with a single JSON object only, this shape:\n"
			. '{ "verdicts": [ { "a_id": <int>, "b_id": <int>, "verdict": "makes_sense" | "check", "reason": "<one short sentence>" } ] }',
			'You are a merchandising expert reviewing product pairings. Reply with a single JSON object, no markdown fences, no preamble.'
		);
		$cleaned = (string) preg_replace( '/\n?```\s*$/', '', (string) preg_replace( '/^```(?:json)?\s*\n?/', '', trim( $reply ) ) );
		$decoded = json_decode( $cleaned, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['verdicts'] ) || ! is_array( $decoded['verdicts'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $decoded['verdicts'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$out[] = array(
				'a_id'    => (int) ( $row['a_id'] ?? 0 ),
				'b_id'    => (int) ( $row['b_id'] ?? 0 ),
				'verdict' => (string) ( $row['verdict'] ?? '' ),
				'reason'  => trim( wp_strip_all_tags( (string) ( $row['reason'] ?? '' ) ) ),
			);
		}
		return $out;
	}

	/**
	 * The products and unordered pairs this run's order-based rules cover.
	 *
	 * @return array{products: array<int, true>, pairs: array<string, true>}
	 */
	private function order_evidence( int $job_id ): array {
		$rows     = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT antecedent_json, antecedent_single_id, consequent_id FROM %i WHERE job_id = %d AND source = %s',
				$this->wpdb->prefix . 'mbawoo_rules',
				$job_id,
				PairSource::ORDERS
			),
			ARRAY_A
		);
		$products = array();
		$pairs    = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$consequent              = (int) $row['consequent_id'];
			$products[ $consequent ] = true;
			$decoded                 = json_decode( (string) $row['antecedent_json'], true );
			foreach ( is_array( $decoded ) ? $decoded : array() as $id ) {
				$products[ (int) $id ] = true;
			}
			$single = (int) $row['antecedent_single_id'];
			if ( $single > 0 ) {
				$pairs[ self::pair_key( $single, $consequent ) ] = true;
			}
		}
		return array(
			'products' => $products,
			'pairs'    => $pairs,
		);
	}

	/**
	 * The AI rows of the latest completed run before this one.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function previous_ai_rules( int $job_id ): array {
		$previous = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT MAX(job_id) FROM %i WHERE status = %s AND job_id < %d',
				$this->wpdb->prefix . 'mbawoo_jobs',
				'done',
				$job_id
			)
		);
		if ( $previous <= 0 ) {
			return array();
		}
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT antecedent_single_id, consequent_id, confidence, ai_reason FROM %i WHERE job_id = %d AND source = %s ORDER BY confidence DESC, rule_id ASC',
				$this->wpdb->prefix . 'mbawoo_rules',
				$previous,
				PairSource::AI
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The top order-based pairs of a run, each unordered pair once, in the
	 * shape the sense check sends.
	 *
	 * @return array<int, array{a:array{id:int, title:string, type?:string}, b:array{id:int, title:string, type?:string}, times_bought_together:int}>
	 */
	private function top_order_pairs( int $job_id, int $transactions ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT r.antecedent_single_id, r.consequent_id, r.support
				FROM %i AS o
				INNER JOIN %i AS r ON r.rule_id = o.rule_id
				WHERE o.job_id = %d AND r.source = %s AND r.antecedent_single_id > 0
				ORDER BY o.estimated_profit DESC, o.score DESC, o.opportunity_id ASC
				LIMIT %d',
				$this->wpdb->prefix . 'mbawoo_opportunities',
				$this->wpdb->prefix . 'mbawoo_rules',
				$job_id,
				PairSource::ORDERS,
				self::SENSE_CHECK_PAIRS * 3
			),
			ARRAY_A
		);
		$out  = array();
		$seen = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$a   = (int) $row['antecedent_single_id'];
			$b   = (int) $row['consequent_id'];
			$key = self::pair_key( $a, $b );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$first        = $this->product_text( $a );
			$second       = $this->product_text( $b );
			if ( $first === null || $second === null ) {
				continue;
			}
			$out[] = array(
				'a'                     => $first,
				'b'                     => $second,
				'times_bought_together' => OpportunityProfit::times_bought_together( (float) $row['support'], $transactions ),
			);
			if ( count( $out ) >= self::SENSE_CHECK_PAIRS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Name and first category of one product; null when it no longer exists.
	 *
	 * @return array{id:int, title:string, type?:string}|null
	 */
	private function product_text( int $product_id ): ?array {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		$text = array(
			'id'    => $product_id,
			'title' => (string) $product->get_name(),
		);
		$type = self::first_category( $product_id );
		if ( $type !== '' ) {
			$text['type'] = $type;
		}
		return $text;
	}

	/**
	 * The catalog as catalog text: published, visible, purchasable
	 * products with id, name, first category, price, and cost when set.
	 *
	 * @return array<int, array{id:int, title:string, type?:string, price:float, cost?:float}>
	 */
	private function catalog(): array {
		if ( $this->catalog_provider !== null ) {
			return (array) call_user_func( $this->catalog_provider );
		}
		if ( ! function_exists( 'wc_get_products' ) ) {
			return array();
		}
		$limit   = ManagedAiClient::MAX_PRODUCTS_PER_REQUEST * self::MAX_REQUESTS_PER_RUN;
		$ids     = wc_get_products(
			array(
				'limit'      => $limit,
				'status'     => 'publish',
				'visibility' => 'visible',
				'orderby'    => 'date',
				'order'      => 'ASC',
				'return'     => 'ids',
			)
		);
		$ids     = array_map( 'intval', (array) $ids );
		$costs   = array();
		$catalog = array();
		try {
			$costs = ( new CostResolver( $this->wpdb ) )->get_costs( $ids );
		} catch ( \Throwable $e ) {
			$costs = array();
		}
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() ) {
				continue;
			}
			$row  = array(
				'id'    => $id,
				'title' => (string) $product->get_name(),
				'price' => (float) $product->get_price(),
			);
			$type = self::first_category( $id );
			if ( $type !== '' ) {
				$row['type'] = $type;
			}
			if ( isset( $costs[ $id ] ) && (float) $costs[ $id ] > 0.0 ) {
				$row['cost'] = (float) $costs[ $id ];
			}
			$catalog[] = $row;
		}
		return $catalog;
	}

	/** The name of a product's first category, or ''. */
	private static function first_category( int $product_id ): string {
		if ( ! function_exists( 'get_the_terms' ) ) {
			return '';
		}
		$terms = get_the_terms( $product_id, 'product_cat' );
		return is_array( $terms ) && $terms !== array() ? (string) $terms[0]->name : '';
	}

	/**
	 * Products covered within COVERED_TTL.
	 *
	 * @return array<int, int>
	 */
	private function covered_map(): array {
		$stored = get_option( self::OPT_COVERED, array() );
		$fresh  = array();
		$cutoff = time() - self::COVERED_TTL;
		foreach ( is_array( $stored ) ? $stored : array() as $id => $at ) {
			if ( (int) $at >= $cutoff ) {
				$fresh[ (int) $id ] = (int) $at;
			}
		}
		return $fresh;
	}

	/** @param int[] $product_ids Products the backend covered in this request. */
	private function remember_covered( array $product_ids ): void {
		if ( $product_ids === array() ) {
			return;
		}
		$map = $this->covered_map();
		foreach ( $product_ids as $id ) {
			$map[ (int) $id ] = time();
		}
		update_option( self::OPT_COVERED, $map, false );
	}

	/** Record the last outcome for the Settings screen. */
	private function set_status( string $code, string $resets_on = '' ): void {
		$status = array(
			'code' => $code,
			'at'   => time(),
		);
		if ( $resets_on !== '' ) {
			$status['resets_on'] = $resets_on;
		}
		update_option( self::OPT_STATUS, $status, false );
	}

	private function note( int $job_id, string $code, string $message, string $level ): void {
		$this->diagnostics->record_event(
			array(
				'category' => DiagnosticEvents::CATEGORY_LLM,
				'phase'    => 'mining',
				'level'    => $level,
				'code'     => $code,
				'message'  => $message,
				'job_id'   => $job_id,
			)
		);
	}

	/** One key for an unordered pair. */
	public static function pair_key( int $a, int $b ): string {
		return min( $a, $b ) . ':' . max( $a, $b );
	}
}
