<?php
/**
 * Role-based wholesale pricing for the recommendation scorer (Bet 3).
 *
 * B2BKing + WooCommerce B2B + Wholesale Suite all let merchants
 * configure per-role / per-group prices on products. This resolver
 * abstracts the "what price should this customer see for this
 * product?" question across the active plugin so the recommendation
 * scorer can adjust opportunity scores by the customer's negotiated
 * price rather than the DTC list price.
 *
 * Graceful-degrade: when no B2B plugin is active OR the customer has
 * no group, every method returns the WC product's regular price (or
 * null when the product itself is missing).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\B2B;

defined( 'ABSPATH' ) || exit;

final class RoleBasedPriceResolver {

	public function __construct( private readonly CompanyResolver $companies ) {}

	/**
	 * Resolve the effective price for a customer + product. Returns
	 * the DTC price on any miss (no B2B plugin / customer not in a
	 * group / no override configured). Returns null only when the
	 * product can't be loaded at all.
	 */
	public function effective_price_for( int $customer_id, int $product_id ): ?float {
		$dtc = $this->dtc_price( $product_id );
		if ( $dtc === null ) {
			return null;
		}
		$resolved = $this->companies->resolve_for_customer( $customer_id );
		if ( $resolved === null ) {
			return $dtc;
		}
		$override = $this->fetch_override( $resolved['plugin'], $resolved['group_id'], $product_id );
		return $override ?? $dtc;
	}

	/**
	 * Apply a per-customer pricing adjustment to an array of scored
	 * recommendation candidates. Each candidate's score is multiplied
	 * by (b2b_price / dtc_price) so a deeply-discounted contracted SKU
	 * doesn't outrank a premium SKU at parity. Clamped to [0.1, 3.0]
	 * to prevent an erroneous override from breaking the ranking.
	 *
	 * @param array<int, array{product_id: int, score: float}> $candidates
	 * @return array<int, array{product_id: int, score: float, b2b_price: float, dtc_price: float}>
	 */
	public function rescore( int $customer_id, array $candidates ): array {
		$out = array();
		foreach ( $candidates as $c ) {
			$pid   = isset( $c['product_id'] ) ? (int) $c['product_id'] : 0;
			$score = isset( $c['score'] ) ? (float) $c['score'] : 0.0;
			if ( $pid <= 0 ) {
				continue;
			}
			$dtc = $this->dtc_price( $pid );
			if ( $dtc === null ) {
				continue;
			}
			$b2b     = $this->effective_price_for( $customer_id, $pid ) ?? $dtc;
			$ratio   = $dtc > 0 ? ( $b2b / $dtc ) : 1.0;
			$clamped = max( 0.1, min( 3.0, $ratio ) );
			$out[]   = array(
				'product_id' => $pid,
				'score'      => $score * $clamped,
				'b2b_price'  => $b2b,
				'dtc_price'  => $dtc,
			);
		}
		usort(
			$out,
			static fn( array $a, array $b ): int => $b['score'] <=> $a['score']
		);
		return $out;
	}

	private function dtc_price( int $product_id ): ?float {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = \wc_get_product( $product_id );
		if ( ! $product ) {
			return null;
		}
		$price = $product->get_price();
		if ( $price === '' || $price === null ) {
			return null;
		}
		return (float) $price;
	}

	/**
	 * Plugin-specific override lookup. Returns null when the plugin
	 * doesn't configure a price for this (group, product) pair.
	 */
	private function fetch_override( string $plugin, string $group_id, int $product_id ): ?float {
		try {
			switch ( $plugin ) {
				case 'b2bking':
					if ( function_exists( 'b2bking_get_product_price_for_group' ) ) {
						$price = b2bking_get_product_price_for_group( $product_id, $group_id );
						return is_numeric( $price ) ? (float) $price : null;
					}
					return null;
				case 'wcb2b':
					if ( function_exists( 'wcb2b_get_product_price' ) ) {
						$price = wcb2b_get_product_price( $product_id, $group_id );
						return is_numeric( $price ) ? (float) $price : null;
					}
					return null;
				case 'wholesale_suite':
					// Wholesale Suite stores per-role price as a custom
					// product meta key with the role appended.
					if ( function_exists( 'get_post_meta' ) ) {
						$meta_key = 'wholesale_customer_wholesale_price[' . $group_id . ']';
						$price    = get_post_meta( $product_id, $meta_key, true );
						return is_numeric( $price ) && $price !== '' ? (float) $price : null;
					}
					return null;
				default:
					return null;
			}
		} catch ( \Throwable $_e ) {
			return null;
		}
	}
}
