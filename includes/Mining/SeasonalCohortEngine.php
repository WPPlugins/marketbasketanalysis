<?php
/**
 * Seasonal-cohort association rule miner.
 *
 * A recency-and-season-weighted variant of flat pairwise co-occurrence
 * (the sql_pairs engine). It keeps the same support / confidence / lift
 * framework, but every basket contributes a fractional WEIGHT instead of
 * a flat count of 1, so surviving rules reflect what customers buy
 * together now and in this part of the year. Two effects stack:
 *
 *   1. Recency: an exponential decay on basket age, half-life 30 days, so
 *      a 90-day window weights the newest baskets ~1.0, mid ~0.5, oldest
 *      ~0.13.
 *   2. Season: a 1.5x multiplier on baskets in the same meteorological
 *      season as the most-recent basket in the window.
 *
 * Ported from the BigCommerce seasonalCohort.server.ts engine. Support is
 * normalized by the summed WEIGHT (not the raw basket count), so the
 * statistical thresholds operate on the weighted population.
 *
 * Order timestamps are not in the in-memory transaction map the runner
 * passes (that is order_id => product_ids only), so this engine loads the
 * per-order created date itself, the same way HuiEngine loads per-order
 * revenue. It mirrors OrderExtractor's HPOS-vs-legacy branch so the dates
 * line up with the orders the miner actually sees.
 *
 * Emits 2-item rules in both directions (a->b and b->a) like sql_pairs,
 * so the storefront widget can query either side. Output is the same
 * rule shape every engine emits, so persistence / scoring / promotion
 * stay engine-agnostic.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

final class SeasonalCohortEngine implements EngineInterface {

	private const ENGINE_NAME = 'seasonal_cohort';

	private const TABLE_EXISTS_CACHE_GROUP = 'mbawoo';
	private const TABLE_EXISTS_TTL_SECONDS = HOUR_IN_SECONDS;

	/**
	 * Recency half-life in days. A basket this many days older than the
	 * window's newest basket contributes half the weight. Matches the
	 * BigCommerce RECENCY_HALF_LIFE_DAYS.
	 */
	private const RECENCY_HALF_LIFE_DAYS = 30.0;

	/**
	 * Multiplier for baskets in the same meteorological season as the
	 * most-recent basket. Matches the BigCommerce SAME_SEASON_MULTIPLIER.
	 */
	private const SAME_SEASON_MULTIPLIER = 1.5;

	/**
	 * Weight floor so the oldest cross-season basket still carries a tiny
	 * positive mass rather than collapsing to zero. Matches the
	 * BigCommerce 0.001 floor.
	 */
	private const WEIGHT_FLOOR = 0.001;

	public function __construct( private readonly \wpdb $wpdb ) {}

	public function name(): string {
		return self::ENGINE_NAME;
	}

	/**
	 * @param array<int, int[]> $transactions  order_id => product_ids
	 */
	public function mine( MiningConfig $cfg, array $transactions ): EngineRuleResult {
		$transaction_count = count( $transactions );
		if ( $transaction_count === 0 ) {
			return new EngineRuleResult( array(), new MiningMetrics( 0, 0, 0, 0 ) );
		}

		// Per-order created timestamp (unix seconds). Orders with no
		// resolvable date fall back to the window cutoff so they still
		// participate (heavily decayed) rather than vanishing.
		$order_times = $this->load_order_times( array_keys( $transactions ), $cfg->window_days() );

		// Anchor "now" on the most-recent basket in the window, not
		// wall-clock, so a re-mine of the same historical window is
		// deterministic. Fall back to wall-clock when no timestamp
		// resolved at all.
		$now_ts     = $order_times === array() ? time() : max( $order_times );
		$now_season = $this->season_index( $now_ts );

		// --- Accumulate weighted single + pair mass (and raw counts) ---
		$single_weight = array();
		$pair_weight   = array();
		$pair_raw      = array();
		$total_weight  = 0.0;

		foreach ( $transactions as $order_id => $items ) {
			$created       = $order_times[ $order_id ] ?? $now_ts;
			$weight        = $this->basket_weight( $created, $now_ts, $now_season );
			$total_weight += $weight;

			$kept = array_values( array_unique( array_map( 'intval', $items ) ) );
			sort( $kept, SORT_NUMERIC );

			foreach ( $kept as $product_id ) {
				$single_weight[ $product_id ] = ( $single_weight[ $product_id ] ?? 0.0 ) + $weight;
			}

			$n = count( $kept );
			for ( $i = 0; $i < $n - 1; $i++ ) {
				for ( $j = $i + 1; $j < $n; $j++ ) {
					$key                 = $kept[ $i ] . ':' . $kept[ $j ];
					$pair_weight[ $key ] = ( $pair_weight[ $key ] ?? 0.0 ) + $weight;
					$pair_raw[ $key ]    = ( $pair_raw[ $key ] ?? 0 ) + 1;
				}
			}
		}

		$distinct_items = count( $single_weight );
		if ( $total_weight <= 0.0 || $pair_weight === array() ) {
			return new EngineRuleResult(
				array(),
				new MiningMetrics( $transaction_count, $distinct_items, 0, 0 )
			);
		}

		// --- Generate directed rules from the weighted pair mass ---
		$rules = $this->build_rules( $cfg, $total_weight, $single_weight, $pair_weight, $pair_raw );

		return new EngineRuleResult(
			$rules,
			new MiningMetrics(
				$transaction_count,
				$distinct_items,
				count( $pair_weight ),
				count( $rules )
			)
		);
	}

	/**
	 * Per-basket weight = recency-decay * season-multiplier, floored.
	 *
	 *   ageDays = max(0, (now - created) / 86400)
	 *   recency = 0.5 ^ (ageDays / 30)
	 *   season  = (seasonIndex(created) === nowSeason) ? 1.5 : 1
	 *   weight  = max(0.001, recency * season)
	 */
	private function basket_weight( int $created_ts, int $now_ts, int $now_season ): float {
		$age_days = max( 0.0, ( $now_ts - $created_ts ) / (float) DAY_IN_SECONDS );
		$recency  = 0.5 ** ( $age_days / self::RECENCY_HALF_LIFE_DAYS );
		$season   = $this->season_index( $created_ts ) === $now_season
			? self::SAME_SEASON_MULTIPLIER
			: 1.0;
		return max( self::WEIGHT_FLOOR, $recency * $season );
	}

	/**
	 * Northern-hemisphere meteorological season bucket for a timestamp:
	 * 0=winter (Dec,Jan,Feb), 1=spring (Mar,Apr,May), 2=summer
	 * (Jun,Jul,Aug), 3=autumn (Sep,Oct,Nov). The (m+1) % 12 shift folds
	 * December in with Jan/Feb. Computed in UTC to match the BigCommerce
	 * getUTCMonth basis. Hemisphere-agnostic by design: only the equality
	 * test against "now"'s season matters, not the absolute label.
	 */
	private function season_index( int $ts ): int {
		$month_zero_based = (int) gmdate( 'n', $ts ) - 1; // 0..11
		return (int) floor( ( ( $month_zero_based + 1 ) % 12 ) / 3 );
	}

	/**
	 * Build directed 2-item rules from the weighted mass. Mirrors the
	 * sql_pairs rule generation but with weighted support / confidence /
	 * lift; orderCount stays the RAW basket count so "appeared in N
	 * orders" remains truthful.
	 *
	 * @param array<int, float>    $single_weight product_id => summed weight
	 * @param array<string, float> $pair_weight   "a:b" => summed weight
	 * @param array<string, int>   $pair_raw      "a:b" => raw basket count
	 * @return array<int, array{antecedent: int[], consequent_id: int, support: float, confidence: float, lift: float}>
	 */
	private function build_rules(
		MiningConfig $cfg,
		float $total_weight,
		array $single_weight,
		array $pair_weight,
		array $pair_raw
	): array {
		$rules = array();

		foreach ( $pair_weight as $key => $ab_weight ) {
			[ $a, $b ] = array_map( 'intval', explode( ':', $key, 2 ) );

			$weight_a = $single_weight[ $a ] ?? 0.0;
			$weight_b = $single_weight[ $b ] ?? 0.0;
			if ( $weight_a <= 0.0 || $weight_b <= 0.0 ) {
				continue;
			}

			$support_ab = $ab_weight / $total_weight;
			if ( $support_ab < $cfg->min_support() ) {
				continue;
			}

			$support_a = $weight_a / $total_weight;
			$support_b = $weight_b / $total_weight;

			$lift = $support_ab / ( $support_a * $support_b );
			if ( $lift < $cfg->min_lift() ) {
				continue;
			}

			// Rule a -> b.
			$conf_ab = $ab_weight / $weight_a;
			if ( $conf_ab >= $cfg->min_confidence() ) {
				$rules[] = array(
					'antecedent'    => array( $a ),
					'consequent_id' => $b,
					'support'       => $support_ab,
					'confidence'    => $conf_ab,
					'lift'          => $lift,
				);
			}

			// Rule b -> a (same support + lift, different confidence).
			$conf_ba = $ab_weight / $weight_b;
			if ( $conf_ba >= $cfg->min_confidence() ) {
				$rules[] = array(
					'antecedent'    => array( $b ),
					'consequent_id' => $a,
					'support'       => $support_ab,
					'confidence'    => $conf_ba,
					'lift'          => $lift,
				);
			}
		}

		// Sort by support -> confidence -> lift, then antecedent /
		// consequent for full determinism, matching sql_pairs, then
		// truncate to max_rules.
		usort(
			$rules,
			static function ( array $left, array $right ): int {
				foreach ( array( 'support', 'confidence', 'lift' ) as $metric ) {
					if ( $left[ $metric ] !== $right[ $metric ] ) {
						return $right[ $metric ] <=> $left[ $metric ];
					}
				}
				$lk = implode( ',', $left['antecedent'] );
				$rk = implode( ',', $right['antecedent'] );
				if ( $lk !== $rk ) {
					return $lk <=> $rk;
				}
				return $left['consequent_id'] <=> $right['consequent_id'];
			}
		);

		return array_slice( $rules, 0, $cfg->max_rules() );
	}

	/**
	 * Load each order's created timestamp (unix seconds) for the given
	 * order set. Mirrors OrderExtractor's HPOS-vs-legacy branch so the
	 * dates match the orders the miner mines. Orders with no resolvable
	 * date are simply absent from the map; the caller floors them to the
	 * window cutoff.
	 *
	 * @param int[] $order_ids
	 * @return array<int, int> order_id => unix timestamp
	 */
	private function load_order_times( array $order_ids, int $window_days ): array {
		if ( $order_ids === array() ) {
			return array();
		}

		$prefix            = $this->wpdb->prefix;
		$orders_table_hpos = "{$prefix}wc_orders";
		$has_hpos          = $this->table_exists( $orders_table_hpos );

		// Cutoff floor for any order we cannot date.
		$cutoff_ts = time() - ( $window_days * DAY_IN_SECONDS );

		$out    = array();
		$chunks = array_chunk( $order_ids, 5000 );
		foreach ( $chunks as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $has_hpos ) {
				$sql = "SELECT id AS order_id, date_created_gmt
						FROM {$orders_table_hpos}
						WHERE id IN ({$placeholders})";
			} else {
				$sql = "SELECT ID AS order_id, post_date_gmt AS date_created_gmt
						FROM {$this->wpdb->posts}
						WHERE ID IN ({$placeholders})";
			}
			// phpcs:enable
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare( $sql, ...$chunk ),
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$oid = (int) $row['order_id'];
				if ( $oid <= 0 ) {
					continue;
				}
				$raw         = (string) ( $row['date_created_gmt'] ?? '' );
				$ts          = $raw !== '' ? strtotime( $raw . ' UTC' ) : false;
				$out[ $oid ] = $ts === false ? $cutoff_ts : $ts;
			}
		}

		return $out;
	}

	/**
	 * Cached SHOW TABLES check. Shares the cache group + TTL with
	 * OrderExtractor / HuiEngine so one mining run reuses a single
	 * cached answer per table.
	 */
	private function table_exists( string $table ): bool {
		$cache_key = 'table_exists:' . $table;
		$cached    = wp_cache_get( $cache_key, self::TABLE_EXISTS_CACHE_GROUP );
		if ( $cached === '1' || $cached === '0' ) {
			return $cached === '1';
		}

		$found  = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$this->wpdb->esc_like( $table )
			)
		);
		$exists = ! ( $found === null || $found === '' );
		wp_cache_set(
			$cache_key,
			$exists ? '1' : '0',
			self::TABLE_EXISTS_CACHE_GROUP,
			self::TABLE_EXISTS_TTL_SECONDS
		);
		return $exists;
	}
}
