<?php
/**
 * Return-aware association rule miner.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

/**
 * A flat pairwise co-occurrence miner (the sql_pairs framework) that
 * DOWN-WEIGHTS pairs whose items are frequently returned, suppressing
 * high-return merchandise at the support / confidence / lift stage (often
 * pushing it below the thresholds entirely) rather than merely discounting
 * its score after the fact.
 *
 * Ported from the BigCommerce returnAware.server.ts engine. Each item gets
 * a reliability in (0.01, 1]:
 *
 *   returnRate  = clamp(returns / appearances, 0, 1)
 *   reliability = max(0.01, (1 - returnRate) ^ 1.0)
 *
 * A pair's weighted mass is reliability(a) * reliability(b); a single
 * item's mass is its own reliability. Crucially, support is normalized by
 * the RAW basket total (not the summed weight), so when no item is ever
 * returned every reliability is 1 and this engine reproduces flat
 * co-occurrence exactly. The downstream opportunity-scoring return penalty
 * (if any) still applies on top of this.
 *
 * Return signal source: the WooCommerce analytics table
 * wp_wc_order_product_lookup carries one row per (order, product); refund
 * rows record a NEGATIVE product_qty. A product is "returned in a basket"
 * when its net quantity across that order's lookup rows is negative. This
 * is the same table OrderExtractor + HuiEngine read, so the signal lines
 * up with the mined corpus, with no extra schema.
 *
 * Emits 2-item rules in both directions (a->b and b->a) like sql_pairs.
 * Output is the same rule shape every engine emits, so persistence /
 * scoring / promotion stay engine-agnostic.
 */
final class ReturnAwareEngine implements EngineInterface {

	private const ENGINE_NAME = 'return_aware';

	private const TABLE_EXISTS_CACHE_GROUP = 'mbawoo';
	private const TABLE_EXISTS_TTL_SECONDS = HOUR_IN_SECONDS;

	/**
	 * Per-item penalty exponent. Pair weight is
	 * (1 - returnRate(a)) ^ EXPONENT * (1 - returnRate(b)) ^ EXPONENT.
	 * An exponent of 1.0 keeps the penalty linear; raising it makes
	 * suppression more aggressive. Matches the BigCommerce
	 * RETURN_PENALTY_EXPONENT.
	 */
	private const RETURN_PENALTY_EXPONENT = 1.0;

	/**
	 * Reliability floor so a fully-returned item is heavily but not
	 * infinitely suppressed (and never divides by zero). Matches the
	 * BigCommerce 0.01 floor.
	 */
	private const RELIABILITY_FLOOR = 0.01;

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

		// Per-(order, product) net quantity; a negative net marks the
		// product as returned within that basket.
		$net_qty = $this->load_net_quantities( array_keys( $transactions ) );

		// Per-item reliability in (0.01, 1]. Items with no lookup data
		// default to fully reliable (1.0).
		$reliability = $this->compute_item_reliability( $transactions, $net_qty );

		// --- Accumulate weighted single + pair mass (and raw counts) ---
		$single_weight = array();
		$pair_weight   = array();
		$total_orders  = $transaction_count;

		foreach ( $transactions as $items ) {
			$kept = array_values( array_unique( array_map( 'intval', $items ) ) );
			sort( $kept, SORT_NUMERIC );

			foreach ( $kept as $product_id ) {
				$single_weight[ $product_id ] = ( $single_weight[ $product_id ] ?? 0.0 )
					+ ( $reliability[ $product_id ] ?? 1.0 );
			}

			$n = count( $kept );
			for ( $i = 0; $i < $n - 1; $i++ ) {
				for ( $j = $i + 1; $j < $n; $j++ ) {
					$a = $kept[ $i ];
					$b = $kept[ $j ];
					$w = ( $reliability[ $a ] ?? 1.0 ) * ( $reliability[ $b ] ?? 1.0 );

					$key                 = $a . ':' . $b;
					$pair_weight[ $key ] = ( $pair_weight[ $key ] ?? 0.0 ) + $w;
				}
			}
		}

		$distinct_items = count( $single_weight );
		if ( $pair_weight === array() ) {
			return new EngineRuleResult(
				array(),
				new MiningMetrics( $transaction_count, $distinct_items, 0, 0 )
			);
		}

		// --- Generate directed rules from the weighted pair mass ---
		$rules = $this->build_rules( $cfg, $total_orders, $single_weight, $pair_weight );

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
	 * Per-item reliability in (0.01, 1].
	 *
	 *   appearances = distinct baskets the item is in
	 *   returns     = distinct baskets where the item's net qty is negative
	 *   returnRate  = clamp(returns / appearances, 0, 1)
	 *   reliability = max(0.01, (1 - returnRate) ^ EXPONENT)
	 *
	 * A return only counts when the item actually appeared in that basket
	 * (basket-scoped, defensive), matching the BigCommerce computeItemReliability.
	 *
	 * @param array<int, int[]>             $transactions order_id => product_ids
	 * @param array<int, array<int, float>> $net_qty      order_id => product_id => net qty
	 * @return array<int, float> product_id => reliability
	 */
	private function compute_item_reliability( array $transactions, array $net_qty ): array {
		$appearances = array();
		$returns     = array();

		foreach ( $transactions as $order_id => $items ) {
			$seen = array();
			foreach ( $items as $raw_id ) {
				$product_id = (int) $raw_id;
				if ( isset( $seen[ $product_id ] ) ) {
					continue;
				}
				$seen[ $product_id ]        = true;
				$appearances[ $product_id ] = ( $appearances[ $product_id ] ?? 0 ) + 1;

				$net = $net_qty[ $order_id ][ $product_id ] ?? null;
				if ( $net !== null && $net < 0.0 ) {
					$returns[ $product_id ] = ( $returns[ $product_id ] ?? 0 ) + 1;
				}
			}
		}

		$reliability = array();
		foreach ( $appearances as $product_id => $appeared ) {
			// $appeared is always >= 1 here: an item only enters $appearances
			// the first time it is seen in a basket, where the count starts at
			// 1 and is only ever incremented, so the divisor below is safe.
			$returned                   = $returns[ $product_id ] ?? 0;
			$return_rate                = max( 0.0, min( 1.0, $returned / $appeared ) );
			$reliability[ $product_id ] = max(
				self::RELIABILITY_FLOOR,
				( 1.0 - $return_rate ) ** self::RETURN_PENALTY_EXPONENT
			);
		}

		return $reliability;
	}

	/**
	 * Build directed 2-item rules from the weighted mass. Support is
	 * normalized by the RAW basket total so this engine degrades to flat
	 * co-occurrence when nothing is returned. orderCount math is implicit:
	 * support * total_orders recovers the weighted basket mass.
	 *
	 * @param array<int, float>    $single_weight product_id => summed reliability
	 * @param array<string, float> $pair_weight   "a:b" => summed pair reliability
	 * @return array<int, array{antecedent: int[], consequent_id: int, support: float, confidence: float, lift: float}>
	 */
	private function build_rules(
		MiningConfig $cfg,
		int $total_orders,
		array $single_weight,
		array $pair_weight
	): array {
		$rules = array();

		if ( $total_orders <= 0 ) {
			return $rules;
		}

		foreach ( $pair_weight as $key => $ab_weight ) {
			[ $a, $b ] = array_map( 'intval', explode( ':', $key, 2 ) );

			$weight_a = $single_weight[ $a ] ?? 0.0;
			$weight_b = $single_weight[ $b ] ?? 0.0;
			if ( $weight_a <= 0.0 || $weight_b <= 0.0 ) {
				continue;
			}

			$support_ab = $ab_weight / $total_orders;
			if ( $support_ab < $cfg->min_support() ) {
				continue;
			}

			$support_a = $weight_a / $total_orders;
			$support_b = $weight_b / $total_orders;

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
	 * Net product quantity per (order, product), summed across the lookup
	 * table's rows for each order (a refund records a negative
	 * product_qty, so a net negative marks a returned line). Chunked to
	 * keep the IN-clause under max_allowed_packet. Returns an empty map
	 * when the analytics table is absent (no return signal => every item
	 * stays fully reliable).
	 *
	 * @param int[] $order_ids
	 * @return array<int, array<int, float>> order_id => product_id => net qty
	 */
	private function load_net_quantities( array $order_ids ): array {
		if ( $order_ids === array() ) {
			return array();
		}

		$prefix = $this->wpdb->prefix;
		$table  = "{$prefix}wc_order_product_lookup";
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}

		$net    = array();
		$chunks = array_chunk( $order_ids, 5000 );
		foreach ( $chunks as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "SELECT order_id, product_id, SUM(product_qty) AS net_qty
					FROM %i
					WHERE order_id IN ({$placeholders})
					GROUP BY order_id, product_id";
			$rows         = $this->wpdb->get_results(
				$this->wpdb->prepare( $sql, $table, ...$chunk ),
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$oid = (int) $row['order_id'];
				$pid = (int) $row['product_id'];
				if ( $oid <= 0 || $pid <= 0 ) {
					continue;
				}
				$net[ $oid ][ $pid ] = (float) $row['net_qty'];
			}
		}

		return $net;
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
