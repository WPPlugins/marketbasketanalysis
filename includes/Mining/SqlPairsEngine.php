<?php
/**
 * SQL-style pair miner — operates on the in-memory transaction map.
 *
 * For WooCommerce we don't have the luxury of writing to a temp
 * table the way the Magento engine does (WP shared hosts often
 * disallow CREATE TABLE), so this engine does its counting in PHP.
 * It's still O(sum-of-cart-size²) which is fine for typical WC
 * catalogs.
 *
 * Emits 2-item rules in both directions (a→b and b→a) since the
 * storefront widget asks for "what goes with X?" and needs the
 * right antecedent to be the queried product.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

final class SqlPairsEngine implements EngineInterface {

	private const ENGINE_NAME = 'sql_pairs';

	public function name(): string {
		return self::ENGINE_NAME;
	}

	/**
	 * @param array<int, int[]> $transactions  order_id → product_ids
	 */
	public function mine( MiningConfig $cfg, array $transactions ): EngineRuleResult {
		$transaction_count = count( $transactions );
		if ( $transaction_count === 0 ) {
			return new EngineRuleResult(
				array(),
				new MiningMetrics( 0, 0, 0, 0 )
			);
		}

		// Build item frequency: in how many distinct orders does each
		// product appear?
		$item_frequency = array();
		foreach ( $transactions as $items ) {
			foreach ( $items as $product_id ) {
				$item_frequency[ $product_id ] = ( $item_frequency[ $product_id ] ?? 0 ) + 1;
			}
		}

		// Compute the minimum support count from the ratio in cfg.
		// Floor at 1 to match canonical Magento (SqlPairsEngine.php:247
		// uses max(1,...)). A higher hard floor (was max(2,...)) is a
		// platform deviation that produces cross-platform drift on small
		// stores / low min_support, where the ceil() term doesn't already
		// dominate; the min_confidence / min_lift thresholds are the
		// statistical-significance guard, not an arbitrary count floor.
		$min_support_count = max( 1, (int) ceil( $cfg->min_support() * $transaction_count ) );

		// Drop infrequent items entirely before pair counting. This
		// is the equivalent of the "prefilter" step in the canonical
		// FP-Growth flow — saves O(catalog²) work on long-tail SKUs.
		$frequent_items = array_filter(
			$item_frequency,
			static fn ( int $count ) => $count >= $min_support_count
		);
		$distinct_items = count( $frequent_items );

		// Pair count: for each transaction, enumerate all (a, b) with
		// a < b among frequent items only.
		$pair_count      = array();
		$candidate_pairs = 0;
		foreach ( $transactions as $items ) {
			$kept = array_values(
				array_filter(
					$items,
					static fn ( int $p ) => isset( $frequent_items[ $p ] )
				)
			);
			$n    = count( $kept );
			if ( $n < 2 ) {
				continue;
			}
			sort( $kept, SORT_NUMERIC );
			for ( $i = 0; $i < $n - 1; $i++ ) {
				for ( $j = $i + 1; $j < $n; $j++ ) {
					$a                  = $kept[ $i ];
					$b                  = $kept[ $j ];
					$key                = $a . ':' . $b;
					$pair_count[ $key ] = ( $pair_count[ $key ] ?? 0 ) + 1;
					++$candidate_pairs;
				}
			}
		}

		// Generate rules. Each pair yields two directed rules.
		$rules = array();
		foreach ( $pair_count as $key => $count ) {
			if ( $count < $min_support_count ) {
				continue;
			}
			[ $a, $b ] = array_map( 'intval', explode( ':', $key, 2 ) );

			$support = $count / $transaction_count;
			$freq_a  = $item_frequency[ $a ];
			$freq_b  = $item_frequency[ $b ];

			// Rule: a → b
			$conf_ab = $count / $freq_a;
			$lift_ab = $support / ( ( $freq_a / $transaction_count ) * ( $freq_b / $transaction_count ) );
			if ( $conf_ab >= $cfg->min_confidence() && $lift_ab >= $cfg->min_lift() ) {
				$rules[] = array(
					'antecedent'    => array( $a ),
					'consequent_id' => $b,
					'support'       => $support,
					'confidence'    => $conf_ab,
					'lift'          => $lift_ab,
				);
			}

			// Rule: b → a. Same support + lift, different confidence.
			$conf_ba = $count / $freq_b;
			$lift_ba = $lift_ab; // symmetric
			if ( $conf_ba >= $cfg->min_confidence() && $lift_ba >= $cfg->min_lift() ) {
				$rules[] = array(
					'antecedent'    => array( $b ),
					'consequent_id' => $a,
					'support'       => $support,
					'confidence'    => $conf_ba,
					'lift'          => $lift_ba,
				);
			}
		}

		// Sort ALL surviving rules by the quality metric BEFORE
		// truncating, so a max_rules cap keeps the highest-quality
		// rules rather than whichever pairs happened to be enumerated
		// first. Canonical order matches the Magento SqlPairs SQL
		// (ORDER BY support DESC, confidence DESC, lift DESC,
		// order_count DESC, antecedent ASC, consequent ASC). Support
		// is order_count / N (constant N), so support DESC is
		// equivalent to order_count DESC; the antecedent/consequent
		// tiebreakers make the ordering fully deterministic.
		usort(
			$rules,
			static function ( array $a, array $b ): int {
				foreach ( array( 'support', 'confidence', 'lift' ) as $metric ) {
					if ( $a[ $metric ] !== $b[ $metric ] ) {
						return $b[ $metric ] <=> $a[ $metric ];
					}
				}
				$ak = implode( ',', $a['antecedent'] );
				$bk = implode( ',', $b['antecedent'] );
				if ( $ak !== $bk ) {
					return $ak <=> $bk;
				}
				return $a['consequent_id'] <=> $b['consequent_id'];
			}
		);

		// Truncate to max_rules ONLY after the sort (canonical
		// array_slice / SQL LIMIT step).
		$rules = array_slice( $rules, 0, $cfg->max_rules() );

		return new EngineRuleResult(
			$rules,
			new MiningMetrics(
				$transaction_count,
				$distinct_items,
				$candidate_pairs,
				count( $rules )
			)
		);
	}
}
