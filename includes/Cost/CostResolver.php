<?php
/**
 * Resolves per-product unit cost for profit ranking and margin-aware scoring.
 *
 * Cost is read, never typed into this plugin. Two sources, in order:
 *
 *   1. WooCommerce's native Cost of Goods Sold field, when the store has it.
 *      It arrived in WooCommerce 9.5 behind the `cost_of_goods_sold` feature
 *      (WooCommerce > Settings > Advanced > Features); older versions, and
 *      stores that have not turned it on, do not have the field. WooCommerce
 *      stores each product's value in the `_cogs_total_value` product meta.
 *   2. A product meta key written by a cost plugin (WooCommerce Cost of
 *      Goods uses `_wc_cog_cost`), when Cost mode is set to Product meta.
 *      This is the fallback for stores without the native field and for
 *      products the native field leaves empty.
 *
 * A product with no cost in either source is simply absent from the result.
 * Callers treat that as "cost unknown": profit ranking shows no profit
 * figure for the row and falls back to lift; engines fall back to
 * revenue-only scoring.
 *
 * Reading cost is not tied to a plan: the Free plan shows a profit figure on
 * the top opportunities, which needs the cost.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Cost;

defined( 'ABSPATH' ) || exit;

final class CostResolver {

	private const CHUNK_SIZE = 5000;

	/** Product meta WooCommerce's native Cost of Goods Sold field writes. */
	public const NATIVE_META_KEY = '_cogs_total_value';

	/** WooCommerce feature id of the native Cost of Goods Sold field. */
	private const NATIVE_FEATURE = 'cost_of_goods_sold';

	public const SOURCE_NATIVE = 'native';
	public const SOURCE_META   = 'product_meta';
	public const SOURCE_NONE   = 'none';

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * True when at least one cost source is available.
	 */
	public function is_enabled(): bool {
		return $this->source() !== self::SOURCE_NONE;
	}

	/**
	 * The primary cost source in effect: the native field when the store
	 * has it, else the configured meta key, else none.
	 */
	public function source(): string {
		if ( $this->native_available() ) {
			return self::SOURCE_NATIVE;
		}
		return $this->fallback_meta_key() !== '' ? self::SOURCE_META : self::SOURCE_NONE;
	}

	/**
	 * Whether this store has WooCommerce's native Cost of Goods Sold field
	 * turned on. False on WooCommerce versions that predate it.
	 */
	public function native_available(): bool {
		$util = '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil';
		if ( ! class_exists( $util ) || ! method_exists( $util, 'feature_is_enabled' ) ) {
			return false;
		}
		try {
			return (bool) $util::feature_is_enabled( self::NATIVE_FEATURE );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * The merchant-configured cost meta key, or '' when Cost mode is not
	 * Product meta or no key is set.
	 */
	private function fallback_meta_key(): string {
		if ( (string) get_option( 'mbawoo_default_cost_mode', 'none' ) !== self::SOURCE_META ) {
			return '';
		}
		return trim( (string) get_option( 'mbawoo_cost_meta_key', '' ) );
	}

	/**
	 * Return unit costs keyed by product_id. Products without a
	 * cost set are omitted from the result; callers treat those as
	 * "cost unknown".
	 *
	 * @param int[] $product_ids
	 * @return array<int, float>
	 */
	public function get_costs( array $product_ids ): array {
		if ( $product_ids === array() ) {
			return array();
		}
		$unique = array_values( array_unique( array_map( 'intval', $product_ids ) ) );

		$costs = $this->native_available() ? $this->read_meta( $unique, self::NATIVE_META_KEY ) : array();

		// Fallback: the configured meta key, for the products the native
		// field did not cover.
		$fallback_key = $this->fallback_meta_key();
		if ( $fallback_key !== '' && $fallback_key !== self::NATIVE_META_KEY ) {
			$missing = array_values( array_diff( $unique, array_keys( $costs ) ) );
			if ( $missing !== array() ) {
				$costs += $this->read_meta( $missing, $fallback_key );
			}
		}

		return $costs;
	}

	/**
	 * Read one numeric product meta for a set of products. Only positive
	 * values count as a cost.
	 *
	 * @param int[] $product_ids De-duplicated product ids.
	 * @return array<int, float>
	 */
	private function read_meta( array $product_ids, string $meta_key ): array {
		$costs = array();

		// Chunk: postmeta IN clauses can blow past max_allowed_packet on
		// very wide queries.
		foreach ( array_chunk( $product_ids, self::CHUNK_SIZE ) as $chunk ) {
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
