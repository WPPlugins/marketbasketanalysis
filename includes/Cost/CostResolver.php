<?php
/**
 * Resolves per-product unit cost for margin-aware scoring.
 *
 * WooCommerce has no native cost-per-item field on products or
 * orders. Merchants who track cost typically do so via a product
 * meta key written by an external plugin (WooCommerce Cost of
 * Goods uses `_wc_cog_cost`). This resolver reads that meta key
 * via a single chunked SELECT and returns the per-product map.
 *
 * Mode `none` (the default) makes the resolver a no-op: it always
 * returns an empty array. Engines that consult it then fall back
 * to revenue-only scoring without a code branch.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Cost;

defined( 'ABSPATH' ) || exit;

final class CostResolver {

	private const CHUNK_SIZE = 5000;

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * True if cost lookup is configured + enabled.
	 */
	public function is_enabled(): bool {

		$mode = (string) get_option( 'mbawoo_default_cost_mode', 'none' );
		if ( $mode === 'none' ) {
			return false;
		}
		// Currently only product_meta mode is implemented; future
		// modes (e.g. order_item_meta) check here too.
		if ( $mode === 'product_meta' ) {
			$key = trim( (string) get_option( 'mbawoo_cost_meta_key', '' ) );
			return $key !== '';
		}
		return false;
	}

	/**
	 * Return unit costs keyed by product_id. Products without a
	 * cost set are omitted from the result; callers default to
	 * revenue-only treatment for those.
	 *
	 * @param int[] $product_ids
	 * @return array<int, float>
	 */
	public function get_costs( array $product_ids ): array {
		if ( ! $this->is_enabled() || $product_ids === array() ) {
			return array();
		}

		$meta_key = trim( (string) get_option( 'mbawoo_cost_meta_key', '_wc_cog_cost' ) );
		if ( $meta_key === '' ) {
			return array();
		}

		// Dedupe + chunk: postmeta IN clauses can blow past
		// max_allowed_packet on very wide queries.
		$unique = array_values( array_unique( array_map( 'intval', $product_ids ) ) );
		$costs  = array();

		foreach ( array_chunk( $unique, self::CHUNK_SIZE ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "SELECT post_id, meta_value
				FROM %i
				WHERE post_id IN ({$placeholders})
				  AND meta_key = %s";
			$args         = array_merge( array( $this->wpdb->postmeta ), $chunk, array( $meta_key ) );
			$rows         = $this->wpdb->get_results(
				$this->wpdb->prepare( $sql, ...$args ),
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$product_id = (int) $row['post_id'];
				$value      = (float) $row['meta_value'];
				if ( $product_id > 0 && $value > 0.0 ) {
					$costs[ $product_id ] = $value;
				}
			}
		}

		return $costs;
	}
}
