<?php
/**
 * Substitution mining stage.
 *
 * Given the same transactions used for co-purchase mining, produces a
 * ranked list of "if X is unavailable, consider Y" suggestions per
 * product. Substitutes are the inverse of cross-sells: agents reading
 * the cross-sell rules want what to bundle together; agents reading
 * substitutions want what to swap when something is out of stock.
 *
 * Mirrors the Shopify backend's substitutions.server.ts algorithm:
 * Jaccard similarity over each pair of items' co-occurrence contexts,
 * inverted by direct co-occurrence (true substitutes don't co-occur),
 * lightly boosted by category + author/brand metadata when available.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

final class SubstitutionBuilder {

	private const MIN_ITEM_FREQUENCY = 3;
	private const MAX_CONTEXT_SIZE   = 50;
	private const TOP_K_PER_ITEM     = 5;
	private const MIN_FINAL_SCORE    = 0.05;

	/**
	 * Build substitutes from a transaction set.
	 *
	 * @param array<int, int[]> $transactions  order_id => product_ids
	 * @return array<int, array{
	 *   product_id: int,
	 *   substitute_product_id: int,
	 *   score: float,
	 *   context_overlap: float,
	 *   co_occurrence: float,
	 *   same_category: bool,
	 *   reason: string
	 * }>
	 */
	public function build( array $transactions ): array {
		if ( $transactions === array() ) {
			return array();
		}

		$basket_indices_by_item = array();
		$basket_list            = array();
		$i                      = 0;
		foreach ( $transactions as $items ) {
			$basket_list[ $i ] = $items;
			foreach ( $items as $product_id ) {
				if ( ! isset( $basket_indices_by_item[ $product_id ] ) ) {
					$basket_indices_by_item[ $product_id ] = array();
				}
				$basket_indices_by_item[ $product_id ][ $i ] = true;
			}
			++$i;
		}

		// Build context vector per item: capped top-N by co-frequency.
		$context_by_item = array();
		foreach ( $basket_indices_by_item as $item_id => $basket_idx_set ) {
			if ( count( $basket_idx_set ) < self::MIN_ITEM_FREQUENCY ) {
				continue;
			}
			$ctx_counts = array();
			foreach ( array_keys( $basket_idx_set ) as $bi ) {
				foreach ( $basket_list[ $bi ] as $other ) {
					if ( $other === $item_id ) {
						continue;
					}
					$ctx_counts[ $other ] = ( $ctx_counts[ $other ] ?? 0 ) + 1;
				}
			}
			arsort( $ctx_counts );
			$top_context                 = array_slice( array_keys( $ctx_counts ), 0, self::MAX_CONTEXT_SIZE, true );
			$context_by_item[ $item_id ] = array_fill_keys( $top_context, true );
		}

		// Optional category lookup for boost. Pulls product_cat term ids
		// for each candidate product. One query per item is too many on
		// huge catalogs; we batch via WP_Query's tax_query when needed
		// but keep it simple for v1.
		$categories_by_item = $this->load_categories( array_keys( $context_by_item ) );

		$result   = array();
		$item_ids = array_keys( $context_by_item );

		// Inverted index: context_item_id => set of item ids that carry
		// that context. Lets each item compare ONLY against items that
		// share at least one context element, instead of the full
		// O(distinct-frequent-items^2) cartesian sweep. This is a pure
		// access-path optimization: the original inner loop already
		// `continue`d whenever the context intersection was empty
		// (intersection_size === 0), so the set of candidates actually
		// scored is unchanged — only the items that would have been
		// skipped are never visited. Same candidates, same scores, same
		// top-K, just without touching non-overlapping pairs.
		$items_by_context = array();
		foreach ( $item_ids as $item_id ) {
			foreach ( array_keys( $context_by_item[ $item_id ] ) as $ctx_item ) {
				$items_by_context[ $ctx_item ][ $item_id ] = true;
			}
		}

		foreach ( $item_ids as $x ) {
			$ctx_x   = $context_by_item[ $x ];
			$bx_set  = $basket_indices_by_item[ $x ];
			$bx_size = count( $bx_set );
			$cat_x   = $categories_by_item[ $x ] ?? array();

			// Gather the candidate set for x: every item that shares at
			// least one context element with x (via the inverted index).
			// These are exactly the y for which intersection_size > 0 in
			// the original full sweep; all other y contributed nothing.
			$candidate_set = array();
			foreach ( array_keys( $ctx_x ) as $ctx_item ) {
				if ( ! isset( $items_by_context[ $ctx_item ] ) ) {
					continue;
				}
				foreach ( $items_by_context[ $ctx_item ] as $cand => $_t ) {
					$candidate_set[ $cand ] = true;
				}
			}

			$candidates = array();
			// Iterate $item_ids in the ORIGINAL order, skipping any y not
			// in the shared-context candidate set. Preserving the source
			// order keeps the (stable) score sort and top-K selection
			// byte-identical to the prior full-sweep implementation,
			// including tie-breaks at the K boundary.
			foreach ( $item_ids as $y ) {
				if ( $y === $x ) {
					continue;
				}
				if ( ! isset( $candidate_set[ $y ] ) ) {
					continue;
				}
				$ctx_y = $context_by_item[ $y ];

				$intersection_size = self::count_intersect_keys( $ctx_x, $ctx_y );
				if ( $intersection_size === 0 ) {
					continue;
				}
				$union_size      = count( $ctx_x ) + count( $ctx_y ) - $intersection_size;
				$context_overlap = $union_size === 0 ? 0.0 : $intersection_size / $union_size;
				if ( $context_overlap === 0.0 ) {
					continue;
				}

				$by_set        = $basket_indices_by_item[ $y ];
				$both_count    = self::count_intersect_keys( $bx_set, $by_set );
				$either_count  = $bx_size + count( $by_set ) - $both_count;
				$co_occurrence = $either_count === 0 ? 0.0 : $both_count / $either_count;

				$cat_y         = $categories_by_item[ $y ] ?? array();
				$same_category = $cat_x !== array() && $cat_y !== array() && array_intersect( $cat_x, $cat_y ) !== array();

				$composite = $context_overlap * ( 1.0 - $co_occurrence ) * ( 1.0 + ( $same_category ? 0.3 : 0.0 ) );
				if ( $composite < self::MIN_FINAL_SCORE ) {
					continue;
				}

				$reason = $context_overlap > 0.15
					? 'context_similar'
					: ( $same_category ? 'category_match' : 'context_overlap' );

				$candidates[] = array(
					'y'               => $y,
					'score'           => min( 1.0, max( 0.0, $composite ) ),
					'context_overlap' => $context_overlap,
					'co_occurrence'   => $co_occurrence,
					'same_category'   => $same_category,
					'reason'          => $reason,
				);
			}

			usort(
				$candidates,
				static fn( $a, $b ) => $b['score'] <=> $a['score']
			);

			foreach ( array_slice( $candidates, 0, self::TOP_K_PER_ITEM ) as $c ) {
				$result[] = array(
					'product_id'            => $x,
					'substitute_product_id' => $c['y'],
					'score'                 => (float) $c['score'],
					'context_overlap'       => (float) $c['context_overlap'],
					'co_occurrence'         => (float) $c['co_occurrence'],
					'same_category'         => (bool) $c['same_category'],
					'reason'                => $c['reason'],
				);
			}
		}

		return $result;
	}

	/**
	 * Returns map of product_id => list of term_ids for its product_cat
	 * terms. Empty array entry for products with no category. Single
	 * batched call for the whole set rather than per-product.
	 *
	 * @param int[] $product_ids
	 * @return array<int, int[]>
	 */
	private function load_categories( array $product_ids ): array {
		if ( $product_ids === array() ) {
			return array();
		}
		$out = array();
		// wp_get_object_terms accepts an array of object ids and returns
		// terms across all of them. We then re-group by object id by
		// pulling the term_relationships table directly.
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tr.object_id, tt.term_id
				 FROM {$wpdb->term_relationships} tr
				 INNER JOIN {$wpdb->term_taxonomy} tt
				   ON tt.term_taxonomy_id = tr.term_taxonomy_id
				 WHERE tt.taxonomy = %s
				   AND tr.object_id IN ($placeholders)",
				array_merge( array( 'product_cat' ), $product_ids )
			),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$pid = (int) $row['object_id'];
			if ( ! isset( $out[ $pid ] ) ) {
				$out[ $pid ] = array();
			}
			$out[ $pid ][] = (int) $row['term_id'];
		}
		return $out;
	}

	/**
	 * Counts the size of the key-intersection of two associative arrays
	 * used as sets (key => true). Faster than array_intersect_key for
	 * large sets because it short-circuits on the smaller side.
	 *
	 * @param array<int|string, true> $a
	 * @param array<int|string, true> $b
	 */
	private static function count_intersect_keys( array $a, array $b ): int {
		if ( count( $a ) > count( $b ) ) {
			[ $a, $b ] = array( $b, $a );
		}
		$n = 0;
		foreach ( $a as $k => $_v ) {
			if ( isset( $b[ $k ] ) ) {
				++$n;
			}
		}
		return $n;
	}
}
