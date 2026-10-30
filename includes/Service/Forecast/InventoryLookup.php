<?php
/**
 * WC inventory lookup for the reorder service (#19 Wave 2 - WC port).
 *
 * Replaces the static `current_inventory=0` stub the Phase-3 reorder
 * recommendation used. Calls `wc_get_product()` -> `get_stock_quantity()`
 * for both products, returning the on-hand count for both plus the
 * bundle-binding minimum.
 *
 * Cache: 5 minutes via WP transient per (productA, productB).
 *
 * Failure mode: returns zeros on any failure (untracked stock, deleted
 * product, etc.). The reorder service treats zero as worst-case.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Forecast;

defined( 'ABSPATH' ) || exit;

final class InventoryLookup {

	private const CACHE_TTL_SECONDS = 300; // 5 min
	private const TRANSIENT_PREFIX  = 'mbawoo_forecast_inventory_';

	/** @var callable|null Test-injection for wc_get_product. */
	private $product_resolver;

	public function __construct( ?callable $product_resolver = null ) {
		$this->product_resolver = $product_resolver;
	}

	/**
	 * @return array{a:int,b:int,min_of:int}
	 */
	public function get_current_inventory( int $product_a_id, int $product_b_id ): array {
		$cache_key = self::TRANSIENT_PREFIX . $product_a_id . '_' . $product_b_id;
		if ( function_exists( 'get_transient' ) ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached )
				&& isset( $cached['a'], $cached['b'], $cached['min_of'] )
			) {
				return array(
					'a'      => (int) $cached['a'],
					'b'      => (int) $cached['b'],
					'min_of' => (int) $cached['min_of'],
				);
			}
		}

		$a      = $this->resolve_stock( $product_a_id );
		$b      = $this->resolve_stock( $product_b_id );
		$result = array(
			'a'      => $a,
			'b'      => $b,
			'min_of' => min( $a, $b ),
		);

		if ( function_exists( 'set_transient' ) ) {
			set_transient( $cache_key, $result, self::CACHE_TTL_SECONDS );
		}

		return $result;
	}

	private function resolve_stock( int $product_id ): int {
		if ( $product_id <= 0 ) {
			return 0;
		}
		try {
			if ( null !== $this->product_resolver ) {
				$product = call_user_func( $this->product_resolver, $product_id );
			} elseif ( function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( $product_id );
			} else {
				return 0;
			}
		} catch ( \Throwable $e ) {
			return 0;
		}
		if ( ! is_object( $product ) ) {
			return 0;
		}
		if ( ! method_exists( $product, 'get_stock_quantity' ) ) {
			return 0;
		}
		$qty = $product->get_stock_quantity();
		if ( null === $qty ) {
			return 0;
		}
		$qty = (int) $qty;
		return $qty > 0 ? $qty : 0;
	}
}
