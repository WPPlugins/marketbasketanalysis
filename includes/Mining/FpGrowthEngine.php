<?php
/**
 * FP-Growth association rule miner.
 *
 * Ported from the Magento module's FpGrowthEngine, adapted to operate
 * on in-memory transactions (the OrderExtractor passes them already
 * loaded — we don't have a temp-table store on WP shared hosts).
 *
 * The algorithm:
 *  1. Compute item frequencies and drop items below min_support.
 *  2. Order each transaction's items by frequency descending so the
 *     FP-tree shares common prefixes maximally.
 *  3. Build the FP-tree + header table (linked-list per item across
 *     the tree for fast conditional pattern base extraction).
 *  4. Mine the tree recursively: for each header-table entry,
 *     extract its conditional pattern base, build a conditional
 *     FP-tree, and recurse — accumulating frequent itemsets along
 *     the way.
 *  5. Generate rules from itemsets: for each itemset of size ≥ 2,
 *     each member is treated as a candidate consequent and the rest
 *     as antecedent. Filter by min_confidence + min_lift.
 *
 * Output is sorted by support → confidence → lift → order_count
 * → itemset_size → stable tiebreakers so re-runs of the same input
 * produce identical row ordering. Then truncated to max_rules.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

final class FpGrowthEngine implements EngineInterface {

	private const ENGINE_NAME = 'fp_growth';

	public function name(): string {
		return self::ENGINE_NAME;
	}

	/**
	 * @param array<int, int[]> $transactions  order_id → product_ids
	 */
	public function mine( MiningConfig $cfg, array $transactions ): EngineRuleResult {
		$transaction_count = count( $transactions );
		if ( $transaction_count === 0 || $cfg->max_itemset_size() < 2 || $cfg->max_rules() <= 0 ) {
			return new EngineRuleResult( array(), new MiningMetrics( 0, 0, 0, 0 ) );
		}

		// --- 1. Item frequencies + prefilter ---
		$item_frequency = array();
		foreach ( $transactions as $items ) {
			foreach ( $items as $product_id ) {
				$item_frequency[ $product_id ] = ( $item_frequency[ $product_id ] ?? 0 ) + 1;
			}
		}

		// Floor at 1 to match canonical Magento (FpGrowthEngine.php:600
		// uses max(1,...)). A higher hard floor (was max(2,...)) is a
		// platform deviation that drifts from the reference math on small
		// stores / low min_support where the ceil() term doesn't dominate.
		$min_support_count = max( 1, (int) ceil( $cfg->min_support() * $transaction_count ) );
		$frequent_items    = array_filter(
			$item_frequency,
			static fn ( int $count ) => $count >= $min_support_count
		);
		if ( $frequent_items === array() ) {
			return new EngineRuleResult( array(), new MiningMetrics( $transaction_count, 0, 0, 0 ) );
		}

		// --- 2. Normalize transactions: drop infrequent items, sort by
		// frequency desc (ties broken by item_id asc for stable ordering).
		$normalized = $this->normalize_transactions( $transactions, $frequent_items );
		if ( $normalized === array() ) {
			return new EngineRuleResult(
				array(),
				new MiningMetrics( $transaction_count, count( $frequent_items ), 0, 0 )
			);
		}

		// --- 3. Build initial FP-tree + seed the itemset-counts map
		// with size-1 itemsets (their counts come straight from
		// $frequent_items).
		$root           = new FpGrowthNode( null, null );
		$header_table   = $this->build_tree( $normalized, $frequent_items, $root );
		$itemset_counts = array();
		foreach ( $frequent_items as $item_id => $count ) {
			$itemset_counts[ $this->itemset_key( array( $item_id ) ) ] = $count;
		}

		// --- 4. Recursively mine.
		$this->mine_tree( $header_table, array(), $cfg->max_itemset_size(), $min_support_count, $itemset_counts );

		// --- 5. Build rules from itemsets.
		$rules = $this->build_rules( $cfg, $transaction_count, $itemset_counts );

		return new EngineRuleResult(
			$rules,
			new MiningMetrics(
				$transaction_count,
				count( $frequent_items ),
				count( $itemset_counts ),
				count( $rules )
			)
		);
	}

	/**
	 * @param array<int, int[]> $transactions
	 * @param array<int, int>   $frequent_items
	 *
	 * @return array<int, array{items: int[], count: int}>
	 */
	private function normalize_transactions( array $transactions, array $frequent_items ): array {
		$out = array();
		foreach ( $transactions as $items ) {
			$kept = array();
			foreach ( $items as $product_id ) {
				if ( isset( $frequent_items[ $product_id ] ) ) {
					$kept[ $product_id ] = $product_id;
				}
			}
			if ( count( $kept ) < 2 ) {
				continue;
			}
			$kept = array_values( $kept );
			usort(
				$kept,
				static function ( int $a, int $b ) use ( $frequent_items ): int {
					$ca = $frequent_items[ $a ];
					$cb = $frequent_items[ $b ];
					if ( $ca === $cb ) {
						return $a <=> $b;
					}
					return $cb <=> $ca; // freq desc
				}
			);
			$out[] = array(
				'items' => $kept,
				'count' => 1,
			);
		}
		return $out;
	}

	/**
	 * @param array<int, array{items: int[], count: int}> $transactions
	 * @param array<int, int>                             $frequent_items
	 *
	 * @return array<int, array{count: int, head: FpGrowthNode|null, tail: FpGrowthNode|null}>
	 */
	private function build_tree( array $transactions, array $frequent_items, FpGrowthNode $root ): array {
		$header_table = array();
		foreach ( $transactions as $tx ) {
			$this->insert_transaction( $root, $tx['items'], $tx['count'], $header_table );
		}
		// Overwrite header counts with authoritative frequency
		// (insert_transaction increments correctly per-transaction
		// but the conditional-tree path also reuses this method, so
		// we re-anchor to known-good values here).
		foreach ( $header_table as $item_id => $_ ) {
			if ( isset( $frequent_items[ $item_id ] ) ) {
				$header_table[ $item_id ]['count'] = $frequent_items[ $item_id ];
			}
		}
		return $header_table;
	}

	/**
	 * @param int[] $items
	 * @param array<int, array{count: int, head: FpGrowthNode|null, tail: FpGrowthNode|null}> $header_table
	 */
	private function insert_transaction(
		FpGrowthNode $root,
		array $items,
		int $count,
		array &$header_table
	): void {
		$node = $root;
		foreach ( $items as $item_id ) {
			$child = $node->get_child( $item_id );
			if ( $child === null ) {
				$child = new FpGrowthNode( $item_id, $node );
				$node->set_child( $item_id, $child );
				if ( ! isset( $header_table[ $item_id ] ) ) {
					$header_table[ $item_id ] = array(
						'count' => 0,
						'head'  => $child,
						'tail'  => $child,
					);
				} else {
					$tail = $header_table[ $item_id ]['tail'];
					if ( $tail !== null ) {
						$tail->set_next( $child );
					}
					$header_table[ $item_id ]['tail'] = $child;
				}
			}
			$child->increment_count( $count );
			$header_table[ $item_id ]['count'] = ( $header_table[ $item_id ]['count'] ?? 0 ) + $count;
			$node                              = $child;
		}
	}

	/**
	 * @param array<int, array{count: int, head: FpGrowthNode|null, tail: FpGrowthNode|null}> $header_table
	 * @param int[]                                                                            $suffix
	 * @param array<string, int>                                                               $itemset_counts
	 */
	private function mine_tree(
		array $header_table,
		array $suffix,
		int $max_itemset_size,
		int $min_support_count,
		array &$itemset_counts
	): void {
		// Process header table entries in ascending count order so the
		// rarest items become the "tail" of recursion — classic
		// FP-Growth.
		$ordered = array_keys( $header_table );
		usort(
			$ordered,
			static function ( int $a, int $b ) use ( $header_table ): int {
				$ca = $header_table[ $a ]['count'];
				$cb = $header_table[ $b ]['count'];
				if ( $ca === $cb ) {
					return $a <=> $b;
				}
				return $ca <=> $cb;
			}
		);

		foreach ( $ordered as $item_id ) {
			$pattern   = $suffix;
			$pattern[] = $item_id;
			sort( $pattern, SORT_NUMERIC );

			if ( count( $pattern ) > $max_itemset_size ) {
				continue;
			}

			$support_count                                    = $header_table[ $item_id ]['count'];
			$itemset_counts[ $this->itemset_key( $pattern ) ] = $support_count;

			if ( count( $pattern ) === $max_itemset_size ) {
				continue;
			}

			$conditional = $this->conditional_transactions( $header_table[ $item_id ]['head'] );
			if ( $conditional === array() ) {
				continue;
			}

			$cond_freq = $this->conditional_frequencies( $conditional, $min_support_count );
			if ( $cond_freq === array() ) {
				continue;
			}

			$filtered = $this->filter_conditional( $conditional, $cond_freq );
			if ( $filtered === array() ) {
				continue;
			}

			$cond_root = new FpGrowthNode( null, null );
			$cond_tree = $this->build_tree( $filtered, $cond_freq, $cond_root );
			if ( $cond_tree === array() ) {
				continue;
			}

			$this->mine_tree( $cond_tree, $pattern, $max_itemset_size, $min_support_count, $itemset_counts );
		}
	}

	/**
	 * @return array<int, array{items: int[], count: int}>
	 */
	private function conditional_transactions( ?FpGrowthNode $node ): array {
		$out = array();
		while ( $node !== null ) {
			$path   = array();
			$parent = $node->get_parent();
			while ( $parent !== null && $parent->get_item_id() !== null ) {
				$path[] = $parent->get_item_id();
				$parent = $parent->get_parent();
			}
			if ( $path !== array() ) {
				$out[] = array(
					'items' => array_reverse( $path ),
					'count' => $node->get_count(),
				);
			}
			$node = $node->get_next();
		}
		return $out;
	}

	/**
	 * @param array<int, array{items: int[], count: int}> $transactions
	 *
	 * @return array<int, int>
	 */
	private function conditional_frequencies( array $transactions, int $min_support_count ): array {
		$frequencies = array();
		foreach ( $transactions as $tx ) {
			foreach ( $tx['items'] as $item_id ) {
				$frequencies[ $item_id ] = ( $frequencies[ $item_id ] ?? 0 ) + $tx['count'];
			}
		}
		foreach ( array_keys( $frequencies ) as $id ) {
			if ( $frequencies[ $id ] < $min_support_count ) {
				unset( $frequencies[ $id ] );
			}
		}
		return $frequencies;
	}

	/**
	 * @param array<int, array{items: int[], count: int}> $transactions
	 * @param array<int, int>                              $cond_freq
	 *
	 * @return array<int, array{items: int[], count: int}>
	 */
	private function filter_conditional( array $transactions, array $cond_freq ): array {
		$out = array();
		foreach ( $transactions as $tx ) {
			$items = array_values(
				array_filter(
					$tx['items'],
					static fn ( int $id ): bool => isset( $cond_freq[ $id ] )
				)
			);
			if ( $items === array() ) {
				continue;
			}
			$out[] = array(
				'items' => $items,
				'count' => $tx['count'],
			);
		}
		return $out;
	}

	/**
	 * Builds final rules from the frequent-itemset map.
	 *
	 * For each itemset of size ≥ 2, each member becomes a candidate
	 * consequent and the rest the antecedent. Filtered by
	 * min_confidence + min_lift, then sorted and truncated.
	 *
	 * @param array<string, int> $itemset_counts
	 *
	 * @return array<int, array{antecedent: int[], consequent_id: int, support: float, confidence: float, lift: float}>
	 */
	private function build_rules( MiningConfig $cfg, int $transaction_count, array $itemset_counts ): array {
		$rules = array();

		foreach ( $itemset_counts as $key => $support_count ) {
			$items = $this->parse_itemset_key( $key );
			$size  = count( $items );
			if ( $size < 2 || $size > $cfg->max_itemset_size() ) {
				continue;
			}

			foreach ( $items as $consequent_id ) {
				$antecedent = array_values(
					array_filter(
						$items,
						static fn ( int $id ): bool => $id !== $consequent_id
					)
				);

				$ante_key   = $this->itemset_key( $antecedent );
				$conseq_key = $this->itemset_key( array( $consequent_id ) );

				$ante_count   = $itemset_counts[ $ante_key ] ?? null;
				$conseq_count = $itemset_counts[ $conseq_key ] ?? null;

				if ( $ante_count === null || $conseq_count === null || $ante_count === 0 || $conseq_count === 0 ) {
					continue;
				}

				$support    = $support_count / $transaction_count;
				$confidence = $support_count / $ante_count;
				$base_rate  = $conseq_count / $transaction_count;
				$lift       = $confidence / $base_rate;

				if ( $confidence < $cfg->min_confidence() || $lift < $cfg->min_lift() ) {
					continue;
				}

				$rules[] = array(
					'antecedent'    => $antecedent,
					'consequent_id' => $consequent_id,
					'support'       => $support,
					'confidence'    => $confidence,
					'lift'          => $lift,
				);
			}
		}

		// Stable sort by lift desc → confidence desc → support desc →
		// then by antecedent then consequent for full determinism.
		usort(
			$rules,
			static function ( array $a, array $b ): int {
				foreach ( array( 'lift', 'confidence', 'support' ) as $metric ) {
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

		return array_slice( $rules, 0, $cfg->max_rules() );
	}

	/**
	 * Canonical itemset key: numerically-sorted, comma-joined item ids.
	 *
	 * @param int[] $items
	 */
	private function itemset_key( array $items ): string {
		sort( $items, SORT_NUMERIC );
		return implode( ',', $items );
	}

	/**
	 * Parses an itemset key back into ints.
	 *
	 * Accepts string|int because PHP silently coerces numeric-only
	 * string keys to int — a size-1 key like "42" gets stored as
	 * int(42), so foreach yields mixed key types. Without this
	 * tolerance the first single-item iteration hits a TypeError.
	 *
	 * @return int[]
	 */
	private function parse_itemset_key( string|int $key ): array {
		$key = (string) $key;
		if ( $key === '' ) {
			return array();
		}
		return array_map( 'intval', explode( ',', $key ) );
	}
}
