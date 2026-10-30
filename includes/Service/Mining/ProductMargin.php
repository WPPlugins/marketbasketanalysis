<?php
/**
 * Product margin lookup for the hosted HUI mining endpoint.
 *
 * WC port of packages/shopify/app/services/mining/productMargin.server.ts
 * (#26 Wave 2). Reads per-product cost via the existing
 * MarketBasketAnalysis\WooCommerce\Cost\CostResolver (which already knows about `_wc_cog_cost` /
 * `_purchase_price` and the merchant's configured override). Subtracts
 * cost from the product's regular price to derive margin.
 *
 * The Phase-2B HUI endpoint accepts unit_profit per line item but the
 * WC mining job historically sent every line with unit_profit=1
 * (uniform weight), degenerating HUI back into FP-growth and ranking
 * by frequency. This class resolves real margins so HUI does what it
 * says on the tin.
 *
 * Cache: per-process. The mining job is single-threaded and short-
 * lived; rebuilding the map next run is cheap.
 *
 * Failure mode: a missing cost meta key => margin 0. The HUI endpoint
 * treats zero-utility lines as below min_utility, drops them, and the
 * rest of the catalogue still benefits from real margins.
 *
 * Tests inject the cost + price closures to avoid bootstrapping wpdb +
 * wc_get_product. Production passes the real CostResolver via the
 * static factory.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Mining;

use MarketBasketAnalysis\WooCommerce\Cost\CostResolver;

defined( 'ABSPATH' ) || exit;

final class ProductMargin {

	/** @var array<int, float> */
	private array $cache = array();

	/** @var callable(array<int, int>): array<int, float> */
	private $cost_lookup;

	/** @var callable(int): float */
	private $price_lookup;

	/**
	 * @param callable(array<int, int>): array<int, float> $cost_lookup
	 *        Returns a map keyed by product id; missing entries are
	 *        treated as "no cost configured".
	 * @param callable(int): float $price_lookup
	 *        Returns the price for a single product id.
	 */
	public function __construct(
		callable $cost_lookup,
		callable $price_lookup
	) {
		$this->cost_lookup  = $cost_lookup;
		$this->price_lookup = $price_lookup;
	}

	/**
	 * Convenience factory used in production wiring. Connects the
	 * real CostResolver + wc_get_product as the underlying lookups.
	 */
	public static function from_cost_resolver( CostResolver $cost_resolver ): self {
		return new self(
			static fn( array $ids ): array => $cost_resolver->get_costs( $ids ),
			static function ( int $id ): float {
				if ( ! function_exists( 'wc_get_product' ) ) {
					return 0.0;
				}
				$product = \wc_get_product( $id );
				if ( ! $product || ! is_callable( array( $product, 'get_price' ) ) ) {
					return 0.0;
				}
				return (float) $product->get_price();
			}
		);
	}

	/**
	 * Return a per-product margin map for the given ids.
	 *
	 * Every input id appears in the returned array; ids with no cost
	 * configured map to 0.0 so callers can iterate without nullish
	 * checks.
	 *
	 * @param int[] $product_ids
	 * @return array<int, float>
	 */
	public function get_margins( array $product_ids ): array {
		if ( $product_ids === array() ) {
			return array();
		}
		$ids = array_values( array_unique( array_map( 'intval', $product_ids ) ) );

		$out  = array();
		$miss = array();
		foreach ( $ids as $id ) {
			if ( array_key_exists( $id, $this->cache ) ) {
				$out[ $id ] = $this->cache[ $id ];
				continue;
			}
			$miss[] = $id;
		}
		if ( $miss === array() ) {
			return $out;
		}

		try {
			$costs = ( $this->cost_lookup )( $miss );
		} catch ( \Throwable $e ) {
			$costs = array();
		}

		foreach ( $miss as $id ) {
			$cost = isset( $costs[ $id ] ) ? (float) $costs[ $id ] : 0.0;
			if ( $cost <= 0.0 ) {
				$this->cache[ $id ] = 0.0;
				$out[ $id ]         = 0.0;
				continue;
			}
			$price = (float) ( $this->price_lookup )( $id );
			if ( $price <= 0.0 ) {
				$this->cache[ $id ] = 0.0;
				$out[ $id ]         = 0.0;
				continue;
			}
			$margin             = max( 0.0, $price - $cost );
			$this->cache[ $id ] = $margin;
			$out[ $id ]         = $margin;
		}

		return $out;
	}

	/** Test-only: clear the per-process cache between cases. */
	public function reset_cache(): void {
		$this->cache = array();
	}
}
