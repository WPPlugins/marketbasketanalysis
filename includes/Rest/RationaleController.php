<?php
/**
 * REST controller for GET /marketbasketanalysis/v1/rationale.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Rest;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Observability\Sentry;
use MarketBasketAnalysis\WooCommerce\Service\Rationale\Budget;
use MarketBasketAnalysis\WooCommerce\Service\Rationale\Cache;
use MarketBasketAnalysis\WooCommerce\Service\Rationale\Experiment;
use MarketBasketAnalysis\WooCommerce\Service\Rationale\FallbackLibrary;
use MarketBasketAnalysis\WooCommerce\Service\Rationale\Generator;
use MarketBasketAnalysis\WooCommerce\Service\Rationale\PromptBuilder;

/**
 * Ported from packages/shopify/app/routes/api.v1.rationale.tsx. Auth
 * shares the Bearer-token model in MarketBasketAnalysis\WooCommerce\Rest\RestApi::check_auth, so
 * MCP clients + storefront widgets present the same credential they
 * use for /recommendations and /substitutions.
 *
 * Wall-clock budget: 300ms end-to-end. The FBT widget calls this
 * once per recommended product when rendering, so the budget is the
 * SLA for the storefront, anything over and the widget will have
 * fallen back to the static "Frequently bought together" copy before
 * our response arrives.
 *
 * On WC we enforce the budget two ways:
 *
 *   1. The cache lookup runs first; cache hits return in single-digit
 *      ms regardless of budget.
 *   2. On cache miss, the LLM call uses wp_remote_post under the
 *      ClaudeClient/OpenAiClient implementations which accept a
 *      timeout option. We also wall-clock the whole handler and if
 *      we've blown the budget we still return a 200 with the
 *      fallback copy (NOT a 5xx) so the widget renders.
 *
 * Response (always 200):
 *   {
 *     sentence:    string,
 *     cached:      bool,
 *     fallback:    bool,
 *     ttl_seconds: int
 *   }
 *
 * Failure modes (all return 200 + fallback so the widget never blocks):
 *   - rule not found between A and B
 *   - rule support below MIN_SUPPORT_FOR_RATIONALE
 *   - LLM not configured
 *   - LLM timed out / errored
 *   - validation failed twice
 *   - 300ms budget exhausted before LLM call
 */
final class RationaleController {

	public const ROUTE = '/rationale';

	/**
	 * 300ms wall-clock budget for the whole handler, mirrors the
	 * Shopify BUDGET_MS constant. Cache hits beat this trivially; on
	 * cache miss the LLM call's own timeout sits well above this so we
	 * also check the budget ourselves before invoking the generator.
	 */
	private const BUDGET_MS = 300;

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		// Reuse RestApi::check_auth so the same Bearer-token rules
		// apply. We instantiate RestApi only for the permission
		// callback; the handler itself is fully self-contained.
		$auth = new RestApi();

		register_rest_route(
			RestApi::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $auth, 'check_auth' ),
				'args'                => array(
					'product_id'         => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => static fn ( $v ) => (int) $v,
					),
					'related_product_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => static fn ( $v ) => (int) $v,
					),
					'locale'             => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'session_id'         => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$started_ms = (int) ( microtime( true ) * 1000 );

		$product_a_id = (int) $request->get_param( 'product_id' );
		$product_b_id = (int) $request->get_param( 'related_product_id' );

		if ( $product_a_id <= 0 ) {
			return new \WP_REST_Response(
				array(
					'error'   => 'invalid_product_id',
					'message' => 'product_id must be a positive integer.',
				),
				400
			);
		}
		if ( $product_b_id <= 0 ) {
			return new \WP_REST_Response(
				array(
					'error'   => 'invalid_related_product_id',
					'message' => 'related_product_id must be a positive integer.',
				),
				400
			);
		}
		if ( $product_a_id === $product_b_id ) {
			return new \WP_REST_Response(
				array(
					'error'   => 'duplicate_ids',
					'message' => 'product_id and related_product_id must differ.',
				),
				400
			);
		}

		global $wpdb;
		$cache = new Cache( $wpdb );

		// Locale resolution: query param wins over Accept-Language.
		$query_locale = (string) ( $request->get_param( 'locale' ) ?? '' );
		$accept       = isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) )
			: '';
		$locale       = '' !== $query_locale
			? PromptBuilder::resolve_locale( $query_locale )
			: ( PromptBuilder::pick_locale_from_accept_language( $accept ) ?? PromptBuilder::DEFAULT_LOCALE );

		$session_id = (string) ( $request->get_param( 'session_id' ) ?? '' );
		$arm        = '' !== $session_id ? Experiment::assign_arm( $session_id ) : Experiment::ARM_TREATMENT;

		// 1. Cache lookup. Always cheap, always within budget.
		$hit = $cache->get( $product_a_id, $product_b_id, $locale );
		if ( is_array( $hit ) && ! $hit['merchant_blocked'] ) {
			return $this->ok_response(
				array(
					'sentence'    => $hit['sentence'],
					'cached'      => true,
					'fallback'    => (bool) $hit['was_fallback'],
					'ttl_seconds' => self::remaining_ttl_seconds( $hit['expires_at'] ),
					'locale'      => $locale,
					'arm'         => $arm,
				)
			);
		}
		if ( is_array( $hit ) && $hit['merchant_blocked'] ) {
			// Blocked pair -> deterministic localised library copy.
			$library_copy = FallbackLibrary::pick(
				$product_a_id,
				$product_b_id,
				(string) $product_a_id,
				(string) $product_b_id
			);
			return $this->ok_response(
				array(
					'sentence'    => $library_copy,
					'cached'      => true,
					'fallback'    => true,
					'ttl_seconds' => 0,
					'locale'      => $locale,
					'arm'         => $arm,
					'blocked'     => true,
				)
			);
		}

		// 2. Cache miss, look up the mined rule between A and B.
		$facts        = $this->load_rule_facts( $product_a_id, $product_b_id );
		$fallback_str = PromptBuilder::fallback_rationale( $locale );

		if ( $facts === null ) {
			// No mined rule for this pair, persist the fallback so we
			// don't re-do the lookup on every render for the next TTL
			// window.
			$written = $cache->put(
				$product_a_id,
				$product_b_id,
				$fallback_str,
				true,
				$locale
			);
			return $this->ok_response(
				array(
					'sentence'    => $written['sentence'],
					'cached'      => false,
					'fallback'    => true,
					'ttl_seconds' => Cache::TTL_SECONDS,
					'locale'      => $locale,
					'arm'         => $arm,
				)
			);
		}

		if ( (float) $facts['support'] < PromptBuilder::MIN_SUPPORT_FOR_RATIONALE ) {
			$written = $cache->put(
				$product_a_id,
				$product_b_id,
				$fallback_str,
				true,
				$locale,
				(float) $facts['confidence'],
				(float) $facts['lift']
			);
			return $this->ok_response(
				array(
					'sentence'    => $written['sentence'],
					'cached'      => false,
					'fallback'    => true,
					'ttl_seconds' => Cache::TTL_SECONDS,
					'locale'      => $locale,
					'arm'         => $arm,
				)
			);
		}

		// Budget check before the LLM call.
		if ( ( (int) ( microtime( true ) * 1000 ) - $started_ms ) >= self::BUDGET_MS ) {
			return $this->ok_response(
				array(
					'sentence'    => $fallback_str,
					'cached'      => false,
					'fallback'    => true,
					'ttl_seconds' => 0,
					'locale'      => $locale,
					'arm'         => $arm,
				)
			);
		}

		// Per-site monthly token budget. If exhausted, short-circuit to
		// the deterministic fallback library and cache it so we don't
		// re-pay the budget round-trip for the rest of the month.
		$budget = new Budget( $wpdb );
		if ( $budget->is_budget_exceeded() ) {
			$lib_copy = FallbackLibrary::pick(
				$product_a_id,
				$product_b_id,
				(string) $facts['product_a_title'],
				(string) $facts['product_b_title']
			);
			$written  = $cache->put(
				$product_a_id,
				$product_b_id,
				$lib_copy,
				true,
				$locale,
				(float) $facts['confidence'],
				(float) $facts['lift']
			);
			return $this->ok_response(
				array(
					'sentence'        => $written['sentence'],
					'cached'          => false,
					'fallback'        => true,
					'ttl_seconds'     => Cache::TTL_SECONDS,
					'locale'          => $locale,
					'arm'             => $arm,
					'budget_exceeded' => true,
				)
			);
		}

		// 3. LLM call (Generator returns the fallback string on any
		// internal error, so this can't throw).
		try {
			$result = ( new Generator() )->generate( $facts, $locale );
		} catch ( \Throwable $e ) {
			$this->log_warning( 'unexpected_generator_error: ' . $e->getMessage() );
			Sentry::capture_exception(
				$e,
				array(
					'tags' => array(
						'subsystem' => 'rest',
						'endpoint'  => 'rationale',
						'stage'     => 'generator',
					),
				)
			);
			return $this->ok_response(
				array(
					'sentence'    => $fallback_str,
					'cached'      => false,
					'fallback'    => true,
					'ttl_seconds' => 0,
					'locale'      => $locale,
					'arm'         => $arm,
				)
			);
		}

		// 4. Cache write (always, even for fallback, so we don't
		// re-attempt for the same pair until the TTL expires).
		$written = $cache->put(
			$product_a_id,
			$product_b_id,
			$result['sentence'],
			(bool) $result['fallback'],
			$locale,
			(float) $facts['confidence'],
			(float) $facts['lift']
		);

		// Fire-and-forget token usage record.
		$budget->record_usage(
			$product_a_id,
			$product_b_id,
			Budget::approximate_tokens( PromptBuilder::user_prompt( $facts, $locale ) ),
			Budget::approximate_tokens( (string) $result['sentence'] ),
			'approx',
			false
		);

		return $this->ok_response(
			array(
				'sentence'    => $written['sentence'],
				'cached'      => false,
				'fallback'    => (bool) $result['fallback'],
				'ttl_seconds' => Cache::TTL_SECONDS,
				'locale'      => $locale,
				'arm'         => $arm,
			)
		);
	}

	/**
	 * Resolve the latest mined rule between (A, B) and convert it
	 * into the facts payload PromptBuilder + Generator expect. Returns
	 * null when there's no current rule (no done job, no rule for the
	 * pair, or the rule's antecedent doesn't contain A).
	 *
	 * Mirrors the Shopify loadRuleFacts() path but operates against
	 * the wp_mbawoo_jobs / wp_mbawoo_rules schema (no compact ItemMap
	 * indirection; WC stores product_ids directly in
	 * antecedent_json / consequent_id).
	 *
	 * @return array{
	 *   product_a_title: string,
	 *   product_b_title: string,
	 *   product_a_category: ?string,
	 *   product_b_category: ?string,
	 *   support: float,
	 *   confidence: float,
	 *   lift: float,
	 *   pair_order_count: int,
	 *   antecedent_order_count: int
	 * }|null
	 */
	private function load_rule_facts( int $product_a_id, int $product_b_id ): ?array {
		global $wpdb;

		$jobs_table  = $wpdb->prefix . 'mbawoo_jobs';
		$rules_table = $wpdb->prefix . 'mbawoo_rules';

		$latest_job_id = (int) $wpdb->get_var(
			"SELECT job_id FROM {$jobs_table} WHERE status = 'done' ORDER BY finished_at DESC LIMIT 1"
		);
		if ( $latest_job_id === 0 ) {
			return null;
		}

		$needle_a_only = (string) wp_json_encode( array( $product_a_id ) );
		$row           = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT support, confidence, lift
				 FROM {$rules_table}
				 WHERE job_id = %d
				   AND consequent_id = %d
				   AND JSON_CONTAINS(antecedent_json, %s)
				 ORDER BY confidence DESC, lift DESC
				 LIMIT 1",
				$latest_job_id,
				$product_b_id,
				(string) $product_a_id
			),
			ARRAY_A
		);

		// Single-antecedent rule lookup is the common case but we
		// don't constrain to single-item, JSON_CONTAINS matches when
		// product_a_id appears anywhere in the antecedent array.
		// For multi-item antecedents we still describe the pair (A
		// -> B) which is faithful even if A was mined alongside
		// other items.
		if ( ! is_array( $row ) ) {
			// Try the strict single-antecedent match as a final
			// fallback. Useful when JSON_CONTAINS isn't available
			// (rare on managed MySQL < 5.7).
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT support, confidence, lift
					 FROM {$rules_table}
					 WHERE job_id = %d
					   AND consequent_id = %d
					   AND antecedent_json = %s
					 ORDER BY confidence DESC, lift DESC
					 LIMIT 1",
					$latest_job_id,
					$product_b_id,
					$needle_a_only
				),
				ARRAY_A
			);
			if ( ! is_array( $row ) ) {
				return null;
			}
		}

		$product_a = wc_get_product( $product_a_id );
		$product_b = wc_get_product( $product_b_id );
		if ( ! $product_a || ! $product_b ) {
			return null;
		}

		$confidence        = (float) $row['confidence'];
		$pair_orders       = $this->estimate_pair_orders( $latest_job_id, (float) $row['support'] );
		$antecedent_orders = $confidence > 0.0
			? (int) round( $pair_orders / $confidence )
			: $pair_orders;

		return array(
			'product_a_title'        => trim( (string) $product_a->get_name() ) !== ''
				? (string) $product_a->get_name()
				: 'Product ' . $product_a_id,
			'product_b_title'        => trim( (string) $product_b->get_name() ) !== ''
				? (string) $product_b->get_name()
				: 'Product ' . $product_b_id,
			'product_a_category'     => $this->first_category_name( $product_a ),
			'product_b_category'     => $this->first_category_name( $product_b ),
			'support'                => (float) $row['support'],
			'confidence'             => $confidence,
			'lift'                   => (float) $row['lift'],
			'pair_order_count'       => $pair_orders,
			'antecedent_order_count' => $antecedent_orders,
		);
	}

	/**
	 * The rules table doesn't carry an explicit pair-orders count
	 * column (unlike Shopify's Rule.orderCount). We derive it from the
	 * job's transactions_analyzed (the mined-window basket count) and
	 * the rule's support: pair_orders = round(support * total).
	 */
	private function estimate_pair_orders( int $job_id, float $support ): int {
		global $wpdb;
		$jobs_table = $wpdb->prefix . 'mbawoo_jobs';
		$total      = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT transactions_analyzed FROM {$jobs_table} WHERE job_id = %d LIMIT 1",
				$job_id
			)
		);
		if ( $total <= 0 ) {
			return 0;
		}
		return (int) round( $support * $total );
	}

	private function first_category_name( \WC_Product $product ): ?string {
		$term_ids = (array) $product->get_category_ids();
		if ( $term_ids === array() ) {
			return null;
		}
		$term = get_term( (int) $term_ids[0], 'product_cat' );
		if ( ! ( $term instanceof \WP_Term ) ) {
			return null;
		}
		$name = trim( (string) $term->name );
		return $name === '' ? null : $name;
	}

	private static function remaining_ttl_seconds( string $expires_at ): int {
		$expires_ts = strtotime( $expires_at . ' UTC' );
		if ( $expires_ts === false ) {
			return 0;
		}
		return max( 0, $expires_ts - time() );
	}

	/**
	 * @param array{
	 *   sentence: string,
	 *   cached: bool,
	 *   fallback: bool,
	 *   ttl_seconds: int
	 * } $payload
	 */
	private function ok_response( array $payload ): \WP_REST_Response {
		$response = new \WP_REST_Response( $payload, 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	private function log_warning( string $message ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$logger = wc_get_logger();
		if ( $logger === null ) {
			return;
		}
		$logger->warning( '[mba.rationale] ' . $message, array( 'source' => 'mbawoo-rationale' ) );
	}
}
