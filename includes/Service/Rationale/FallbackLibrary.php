<?php
/**
 * Hand-written fallback library for the rationale generator.
 *
 * Ported from packages/shopify/app/services/rationale/fallbackLibrary.ts.
 * Deterministic djb2-style hash modulo library size; same pair maps
 * to the same template every render.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Rationale;

defined( 'ABSPATH' ) || exit;

final class FallbackLibrary {

	/**
	 * 15 hand-written templates. Each contains {a} and most contain
	 * {b} so substitution mentions both product titles.
	 *
	 * @var string[]
	 */
	public const TEMPLATES = array(
		'Pairs naturally with {a}.',
		'Most {a} buyers also pick up {b}.',
		'Often bought together with {a}.',
		'Customers who buy {a} commonly add {b}.',
		'Goes well with {a}.',
		'A common companion to {a}.',
		'Frequently added alongside {a}.',
		'Shoppers who pick {a} tend to grab {b} too.',
		'Completes the set with {a}.',
		'Often paired with {a} in the same order.',
		'A regular add-on for {a} buyers.',
		'Commonly bought with {a}.',
		'Many {a} shoppers also choose {b}.',
		'An everyday match for {a}.',
		'Pairs well with {a}.',
	);

	/**
	 * Deterministically pick a fallback sentence for this product pair
	 * and substitute the titles.
	 */
	public static function pick( int $product_a_id, int $product_b_id, string $title_a, string $title_b ): string {
		$template = self::pick_template( $product_a_id, $product_b_id );
		return str_replace(
			array( '{a}', '{b}' ),
			array( $title_a, $title_b ),
			$template
		);
	}

	/**
	 * Exposed for tests: same pair -> same template.
	 */
	public static function pick_template( int $product_a_id, int $product_b_id ): string {
		$idx = self::hash_pair( $product_a_id, $product_b_id ) % count( self::TEMPLATES );
		return self::TEMPLATES[ $idx ];
	}

	/**
	 * djb2-style positive-int hash. PHP ints are 64-bit on modern
	 * systems; we mask to 32-bit unsigned for the modulo to be
	 * non-negative regardless of platform.
	 */
	private static function hash_pair( int $product_a_id, int $product_b_id ): int {
		$key = $product_a_id . ' ' . $product_b_id;
		$h   = 5381;
		$len = strlen( $key );
		for ( $i = 0; $i < $len; $i++ ) {
			$h = ( ( ( $h << 5 ) + $h ) ^ ord( $key[ $i ] ) ) & 0xFFFFFFFF;
		}
		return $h & 0xFFFFFFFF;
	}
}
