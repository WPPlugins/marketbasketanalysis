<?php
/**
 * Resolves recommendations for a given product or product set. Reads
 * the most-recent "done" job's opportunities and surfaces both:
 *
 *   1. Single-antecedent rules (a → b) for a product page, via
 *      for_product(): seeks on the indexed antecedent_single_id column.
 *   2. Multi-item kit rules (a + b → c) for a cart / product set, via
 *      resolve_multi_item(): matches rules whose FULL antecedent_json
 *      set is a subset of the supplied product set, then surfaces the
 *      consequent. These are the genuine FP-Growth bundle rules the
 *      engine already mines (stored with antecedent_single_id = 0,
 *      itemset size >= 3), which the single-antecedent path can never
 *      read, so the cart-drawer + "complete the kit" surfaces would
 *      otherwise leave them dead rows.
 *
 * The multi-item path mirrors the BigCommerce reference
 * (getMergedRecommendations' multi-item branch in
 * app/services/recommendations/recommendations.server.ts): a bundle rule
 * fires only when the shopper already has EVERY one of its antecedent
 * products, and the consequent is never one already in the set.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Frontend;

defined( 'ABSPATH' ) || exit;

final class RecommendationsResolver {

	/**
	 * Server-side recommendation cache TTL. 5 minutes, matching the
	 * feed routes' max-age=300 — short enough that operator overrides
	 * surface within minutes, long enough to absorb PDP traffic bursts.
	 * The latest-done job_id is folded into the cache key, so a fresh
	 * mining job produces a brand-new keyspace and stale entries are
	 * never read again (they age out on their own).
	 */
	private const CACHE_TTL = 300;

	/**
	 * Option holding a monotonically-increasing cache generation salt.
	 * Folded into every recommendation cache key so a single
	 * delete/bump invalidates ALL warm single-product entries at once
	 * (transients can't be wildcard-deleted portably). Bumped by
	 * flush_recommendation_cache() on mining completion and on
	 * operator-override saves, so a suppression/pin/dismiss is never
	 * masked by a warm cache for up to the TTL.
	 */
	private const GEN_OPTION = 'mbawoo_recs_gen';

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Find the most recent successful job. Returns 0 if no done jobs
	 * exist (e.g. fresh install, mining hasn't run yet).
	 */
	private function latest_done_job_id(): int {
		$jobs_table = $this->wpdb->prefix . 'mbawoo_jobs';
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT job_id FROM %i WHERE status = %s ORDER BY finished_at DESC LIMIT 1',
				$jobs_table,
				'done'
			)
		);
	}

	/**
	 * @return array<int, array{
	 *   product_id: int,
	 *   confidence: float,
	 *   lift: float,
	 *   score: float
	 * }>
	 */
	public function for_product( int $product_id, int $limit = 3 ): array {
		if ( $product_id <= 0 ) {
			return array();
		}

		$job_id = $this->latest_done_job_id();
		if ( $job_id === 0 ) {
			return array();
		}

		// Clamp once, up front, so the value is identical in the cache
		// key and in the query LIMIT (preserves the prior 1..6 bound).
		$limit = max( 1, min( 6, $limit ) );

		// Short-TTL server-side cache. Key embeds the latest-done
		// job_id, so a new mining job yields a fresh keyspace
		// (automatic invalidation); JobRunner also flushes explicitly
		// on completion. The cached value is the final result list in
		// the exact order the query produced, so cached and uncached
		// responses are byte-identical.
		$cache_key = self::cache_key( $job_id, $product_id, $limit );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';
		$opps_table  = $this->wpdb->prefix . 'mbawoo_opportunities';

		// Seek on the denormalized single-antecedent id (KEY
		// job_single_ant) instead of comparing the unindexed
		// antecedent_json TEXT column. antecedent_single_id is the sole
		// product_id for single-item rules and 0 for multi-item rules,
		// so this filter returns exactly the rules whose antecedent IS
		// this one product — identical result set to the prior
		// `antecedent_json = [product_id]` compare, just index-backed.
		// Multi-item (Kit/cart) recommendations use a different path.
		//
		// A pair suggested by AI is not evidence, so it reaches the
		// storefront only once the merchant sets it live (Show on product
		// page, override_pinned). The query reads more rows than asked for
		// so dropping AI rows still leaves enough order-based ones.
		$sql = 'SELECT r.consequent_id AS product_id, r.confidence, r.lift, r.source, o.score, o.override_pinned
				FROM %i AS o
				INNER JOIN %i AS r ON r.rule_id = o.rule_id
				WHERE r.job_id = %d
				  AND r.antecedent_single_id = %d
				  AND o.override_dismissed = 0
				ORDER BY o.override_pinned DESC, o.score DESC
				LIMIT %d';

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, $opps_table, $rules_table, $job_id, $product_id, $limit * 4 ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$result = array();
		foreach ( $rows as $row ) {
			if ( ! self::may_serve( $row ) ) {
				continue;
			}
			$result[] = array(
				'product_id' => (int) $row['product_id'],
				'confidence' => (float) $row['confidence'],
				'lift'       => (float) $row['lift'],
				'score'      => (float) $row['score'],
			);
			if ( count( $result ) >= $limit ) {
				break;
			}
		}

		set_transient( $cache_key, $result, self::CACHE_TTL );

		return $result;
	}

	/**
	 * Whether the storefront may show this row. A pair mined from orders
	 * always may. A pair suggested by AI has no order evidence, so it is
	 * shown only after the merchant sets it live on Opportunities (Show on
	 * product page, which pins it).
	 *
	 * @param array<string, mixed> $row A row carrying `source` and `override_pinned`.
	 */
	public static function may_serve( array $row ): bool {
		if ( ! \MarketBasketAnalysis\WooCommerce\Mining\PairSource::is_ai( $row ) ) {
			return true;
		}
		return 1 === (int) ( $row['override_pinned'] ?? 0 );
	}

	/**
	 * The recommendations for one product that rest on order evidence: the
	 * same rows and order as for_product(), minus every pair suggested by
	 * AI and every pair bought together fewer times than the evidence floor
	 * (Mining\OpportunityRank::MIN_PAIR_ORDERS_FOR_RANK). Used by the
	 * post-purchase offers, which never show an AI suggestion, even one the
	 * merchant set live.
	 *
	 * Not cached: it runs once per order-received page view.
	 *
	 * @return array<int, array{
	 *   product_id: int,
	 *   confidence: float,
	 *   lift: float,
	 *   score: float
	 * }>
	 */
	public function for_product_with_evidence( int $product_id, int $limit = 3 ): array {
		if ( $product_id <= 0 ) {
			return array();
		}
		$job_id = $this->latest_done_job_id();
		if ( $job_id === 0 ) {
			return array();
		}
		$limit        = max( 1, min( 6, $limit ) );
		$transactions = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT transactions_analyzed FROM %i WHERE job_id = %d',
				$this->wpdb->prefix . 'mbawoo_jobs',
				$job_id
			)
		);

		// Read more rows than asked for, so the floor has headroom.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT r.consequent_id AS product_id, r.confidence, r.lift, r.support, r.source, o.score
				FROM %i AS o
				INNER JOIN %i AS r ON r.rule_id = o.rule_id
				WHERE r.job_id = %d
				  AND r.antecedent_single_id = %d
				  AND o.override_dismissed = 0
				ORDER BY o.override_pinned DESC, o.score DESC
				LIMIT %d',
				$this->wpdb->prefix . 'mbawoo_opportunities',
				$this->wpdb->prefix . 'mbawoo_rules',
				$job_id,
				$product_id,
				$limit * 4
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$result = array();
		foreach ( $rows as $row ) {
			if ( \MarketBasketAnalysis\WooCommerce\Mining\PairSource::is_ai( $row ) ) {
				continue;
			}
			$pair_orders = \MarketBasketAnalysis\WooCommerce\Mining\OpportunityProfit::times_bought_together( (float) ( $row['support'] ?? 0 ), $transactions );
			if ( ! \MarketBasketAnalysis\WooCommerce\Mining\OpportunityRank::meets_floor( $pair_orders ) ) {
				continue;
			}
			$result[] = array(
				'product_id' => (int) $row['product_id'],
				'confidence' => (float) $row['confidence'],
				'lift'       => (float) $row['lift'],
				'score'      => (float) $row['score'],
			);
			if ( count( $result ) >= $limit ) {
				break;
			}
		}
		return $result;
	}

	/**
	 * Resolve multi-item "kit" recommendations for a product SET (the
	 * current cart, or the current product plus the cart). Surfaces the
	 * consequent of every mined multi-item rule (a + b → c) whose ENTIRE
	 * antecedent set is a subset of $product_ids, so a bundle rule fires
	 * only when the shopper already holds all of its antecedent products.
	 *
	 * This is the multi-item analog of for_product(): for_product() seeks
	 * on the denormalized antecedent_single_id (single-item rules only),
	 * which can never match a multi-item rule (those rows carry 0 there).
	 * Here we read the same job's multi-item rules — antecedent_single_id
	 * = 0, i.e. the genuine FP-Growth bundles of itemset size >= 3 — join
	 * the non-dismissed opportunities for scoring + ranking, then filter
	 * the antecedent set membership in PHP (antecedent_json is an
	 * unindexed TEXT column, so the set test cannot live in SQL).
	 *
	 * Matching contract (mirrors the BigCommerce multi-item branch):
	 *   - the rule's antecedent must have >= 2 ids (defensive: the
	 *     antecedent_single_id = 0 filter already excludes single-item
	 *     rules, but a malformed row is simply not matched),
	 *   - every antecedent id must be present in $product_ids,
	 *   - the consequent must NOT already be in $product_ids (never
	 *     upsell a product the shopper already has),
	 *   - results are de-duplicated by consequent keeping the highest
	 *     score, ranked by pinned-then-score, and truncated to $limit.
	 *
	 * @param int[] $product_ids The cart / product set to match against.
	 * @return array<int, array{
	 *   product_id: int,
	 *   confidence: float,
	 *   lift: float,
	 *   score: float
	 * }>
	 */
	public function resolve_multi_item( array $product_ids, int $limit = 3 ): array {
		$product_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $product_ids ),
					static fn ( int $id ): bool => $id > 0
				)
			)
		);
		// A kit rule needs at least two antecedent items, so a set with
		// fewer than two products can never satisfy one.
		if ( count( $product_ids ) < 2 ) {
			return array();
		}

		$job_id = $this->latest_done_job_id();
		if ( $job_id === 0 ) {
			return array();
		}

		$limit = max( 1, min( 6, $limit ) );

		// Cache key embeds the latest-done job_id + the SORTED product
		// set + the limit, so a new mining job or operator override (both
		// bump the generation salt) yields a fresh keyspace, and two carts
		// with the same products share a warm entry regardless of order.
		$cache_key = self::multi_cache_key( $job_id, $product_ids, $limit );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';
		$opps_table  = $this->wpdb->prefix . 'mbawoo_opportunities';

		// Pull this job's multi-item rules (antecedent_single_id = 0)
		// joined to their non-dismissed opportunities, ranked pinned-then
		// -score so the surfaced order matches the single-item path. We
		// cannot test antecedent-set membership in SQL (antecedent_json is
		// an unindexed TEXT column), so we over-fetch a bounded candidate
		// window and filter the set membership in PHP below. The window
		// (limit x 20, floor 100) matches the BigCommerce reference's
		// candidate cap and keeps the heap + filter cost bounded on large
		// stores while leaving headroom for the in-cart exclusion.
		$scan = max( $limit * 20, 100 );

		$sql = 'SELECT r.antecedent_json, r.consequent_id AS product_id, r.confidence, r.lift, o.score
				FROM %i AS o
				INNER JOIN %i AS r ON r.rule_id = o.rule_id
				WHERE r.job_id = %d
				  AND r.antecedent_single_id = 0
				  AND o.override_dismissed = 0
				ORDER BY o.override_pinned DESC, o.score DESC
				LIMIT %d';

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, $opps_table, $rules_table, $job_id, $scan ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || $rows === array() ) {
			set_transient( $cache_key, array(), self::CACHE_TTL );
			return array();
		}

		$in_set = array_fill_keys( $product_ids, true );

		// Walk the ranked candidate rules; keep each rule whose full
		// antecedent set is a subset of the product set and whose
		// consequent is not already in the set. De-dup by consequent
		// keeping the first (highest-ranked) hit, which is also the
		// highest score because the rows arrive in pinned-then-score
		// order.
		/** @var array<int, array{product_id:int, confidence:float, lift:float, score:float}> $best */
		$best = array();
		foreach ( $rows as $row ) {
			$decoded = json_decode( (string) $row['antecedent_json'], true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}

			$antecedent = array();
			foreach ( $decoded as $value ) {
				if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
					$antecedent[] = (int) $value;
				}
			}
			// A genuine kit rule has a multi-item antecedent.
			if ( count( $antecedent ) < 2 ) {
				continue;
			}

			// Every antecedent product must be present in the set.
			$all_present = true;
			foreach ( $antecedent as $aid ) {
				if ( ! isset( $in_set[ $aid ] ) ) {
					$all_present = false;
					break;
				}
			}
			if ( ! $all_present ) {
				continue;
			}

			$consequent = (int) $row['product_id'];
			// Never surface a consequent the shopper already holds.
			if ( $consequent <= 0 || isset( $in_set[ $consequent ] ) ) {
				continue;
			}
			// First hit wins (ranked order); a later, lower-ranked rule
			// for the same consequent is ignored.
			if ( isset( $best[ $consequent ] ) ) {
				continue;
			}

			$best[ $consequent ] = array(
				'product_id' => $consequent,
				'confidence' => (float) $row['confidence'],
				'lift'       => (float) $row['lift'],
				'score'      => (float) $row['score'],
			);

			if ( count( $best ) >= $limit ) {
				break;
			}
		}

		$result = array_values( $best );

		set_transient( $cache_key, $result, self::CACHE_TTL );

		return $result;
	}

	/**
	 * Build the transient name for a single-product recommendation
	 * lookup. Hashes the canonical key
	 * "mba:recs:v1:site:{gen}:{jobId}:pdp_single:{productId}:{limit}"
	 * so it stays inside the 172-char transient-name limit while
	 * remaining unique per (generation, job, product, limit). A new
	 * job_id OR a bumped generation salt changes the hash, which is how
	 * both implicit (new job) and explicit (override save / completion)
	 * invalidation take effect.
	 */
	private static function cache_key( int $job_id, int $product_id, int $limit ): string {
		$gen       = (int) get_option( self::GEN_OPTION, 0 );
		$canonical = sprintf( 'mba:recs:v1:site:%d:%d:pdp_single:%d:%d', $gen, $job_id, $product_id, $limit );
		return 'mbawoo_recs_' . md5( $canonical );
	}

	/**
	 * Build the transient name for a multi-item kit recommendation
	 * lookup. Hashes the canonical key
	 * "mba:recs:v1:site:{gen}:{jobId}:kit:{sortedProductIds}:{limit}" so
	 * it stays inside the transient-name length limit while remaining
	 * unique per (generation, job, product set, limit). The product ids
	 * are SORTED before hashing so two carts holding the same products in
	 * a different order share one cache entry. As with the single-product
	 * key, a new job_id OR a bumped generation salt changes the hash,
	 * which is how both implicit (new job) and explicit (override save /
	 * completion) invalidation take effect.
	 *
	 * @param int[] $product_ids The (already-clamped) product set.
	 */
	private static function multi_cache_key( int $job_id, array $product_ids, int $limit ): string {
		$gen    = (int) get_option( self::GEN_OPTION, 0 );
		$sorted = $product_ids;
		sort( $sorted, SORT_NUMERIC );
		$canonical = sprintf(
			'mba:recs:v1:site:%d:%d:kit:%s:%d',
			$gen,
			$job_id,
			implode( ',', $sorted ),
			$limit
		);
		return 'mbawoo_recs_' . md5( $canonical );
	}

	/**
	 * Invalidate all warm single-product recommendation caches at once
	 * by bumping the generation salt folded into every key. Cheap (one
	 * option write) and portable — no transient enumeration required.
	 * Called by JobRunner when a job reaches "done" and by the
	 * opportunities admin when an operator override (pin / dismiss /
	 * rename / discount) is saved, so suppression surfaces immediately
	 * instead of waiting out the 5-minute TTL. Old entries are simply
	 * never read again and expire on their own.
	 */
	/**
	 * What a client needs to draw a recommended product without a second
	 * lookup: image, price, currency and link. Shared by every
	 * recommendation payload so they agree on field names.
	 *
	 * `price` is the product's current price as a decimal string in the
	 * store currency (empty when the product has no price set); `imageUrl`
	 * is empty when the product has no image.
	 *
	 * @return array{imageUrl:string, price:string, currency:string, url:string}
	 */
	public static function product_card( \WC_Product $product ): array {
		$image_id = (int) $product->get_image_id();
		$image    = $image_id > 0 ? wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : '';
		return array(
			'imageUrl' => is_string( $image ) ? $image : '',
			'price'    => (string) $product->get_price(),
			'currency' => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
			'url'      => (string) get_permalink( $product->get_id() ),
		);
	}

	public static function flush_recommendation_cache(): void {
		$gen = (int) get_option( self::GEN_OPTION, 0 );
		update_option( self::GEN_OPTION, $gen + 1, false );
	}
}
