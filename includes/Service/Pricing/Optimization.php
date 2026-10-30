<?php
/**
 * Per-product optimal-price calculator (Tier C: Pricing
 * Intelligence). Ported from
 * packages/shopify/app/services/pricing/optimization.server.ts.
 *
 * Heuristics:
 *   - epsilon < -1 (elastic):     lower price -> higher revenue
 *   - -1 < epsilon < 0 (inelastic): raise price -> higher revenue
 *   - epsilon == -1 (unit elastic): hold price
 *
 * Suggested move is a fixed 10% in the direction the elasticity
 * points; the result is bounded to the range [$0.99, current * 3]
 * and rounded to a "charm" .99 ending.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Pricing;

defined( 'ABSPATH' ) || exit;

final class Optimization {

	public const SUGGESTED_MOVE_FRACTION = 0.10;
	public const PRICE_FLOOR_USD         = 0.99;
	public const PRICE_CEIL_MULTIPLIER   = 3;

	/**
	 * Compute the optimal-price result for a product.
	 *
	 * @param array{elasticity:float, confidence:float, sampleSize:int} $elasticity
	 *
	 * @return array{
	 *   currentPrice:float, optimalPrice:float,
	 *   projectedRevenue30d:float, projectedUnits30d:float,
	 *   confidence:float, elasticity:float, sampleSize:int,
	 *   direction:string
	 * }
	 */
	public static function compute(
		float $current_price,
		float $recent_daily_units,
		array $elasticity
	): array {
		// Degenerate inputs: bad price OR zero confidence. Return
		// "hold" so the UI hides the suggestion.
		if ( ! is_finite( $current_price ) || $current_price <= 0 || ( $elasticity['confidence'] ?? 0 ) === 0 ) {
			$safe_current = is_finite( $current_price ) && $current_price > 0 ? $current_price : 0.0;
			return array(
				'currentPrice'        => $safe_current,
				'optimalPrice'        => $safe_current,
				'projectedRevenue30d' => $safe_current * max( 0.0, $recent_daily_units ) * 30,
				'projectedUnits30d'   => max( 0.0, $recent_daily_units ) * 30,
				'confidence'          => (float) ( $elasticity['confidence'] ?? 0 ),
				'elasticity'          => (float) ( $elasticity['elasticity'] ?? -1.0 ),
				'sampleSize'          => (int) ( $elasticity['sampleSize'] ?? 0 ),
				'direction'           => 'hold',
			);
		}

		$direction = 'hold';
		$raw       = $current_price;
		$eps       = (float) $elasticity['elasticity'];
		if ( $eps < -1 ) {
			$direction = 'lower';
			$raw       = $current_price * ( 1 - self::SUGGESTED_MOVE_FRACTION );
		} elseif ( $eps > -1 && $eps < 0 ) {
			$direction = 'raise';
			$raw       = $current_price * ( 1 + self::SUGGESTED_MOVE_FRACTION );
		}

		$bounded = self::clamp( $raw, self::PRICE_FLOOR_USD, $current_price * self::PRICE_CEIL_MULTIPLIER );
		$charm   = $direction === 'raise'
			? self::to_charm_price_undercut( $bounded )
			: self::to_charm_price( $bounded );

		$price_ratio      = $charm / $current_price;
		$units_multiplier = pow( $price_ratio, $eps );
		if ( ! is_finite( $units_multiplier ) || $units_multiplier < 0 ) {
			$units_multiplier = 1.0;
		}
		$projected_daily = max( 0.0, $recent_daily_units ) * $units_multiplier;
		$projected_units = $projected_daily * 30;
		$projected_rev   = $projected_units * $charm;

		return array(
			'currentPrice'        => $current_price,
			'optimalPrice'        => $charm,
			'projectedRevenue30d' => $projected_rev,
			'projectedUnits30d'   => $projected_units,
			'confidence'          => (float) $elasticity['confidence'],
			'elasticity'          => $eps,
			'sampleSize'          => (int) $elasticity['sampleSize'],
			'direction'           => $direction,
		);
	}

	public static function to_charm_price( float $price ): float {
		if ( ! is_finite( $price ) || $price <= 0 ) {
			return self::PRICE_FLOOR_USD;
		}
		$floor = floor( $price );
		$charm = $floor + 0.99;
		return max( self::PRICE_FLOOR_USD, $charm );
	}

	public static function to_charm_price_undercut( float $price ): float {
		if ( ! is_finite( $price ) || $price <= 0 ) {
			return self::PRICE_FLOOR_USD;
		}
		$ceil  = ceil( $price );
		$charm = $ceil - 0.01;
		return max( self::PRICE_FLOOR_USD, $charm );
	}

	private static function clamp( float $v, float $lo, float $hi ): float {
		if ( $v < $lo ) {
			return $lo;
		}
		if ( $v > $hi ) {
			return $hi;
		}
		return $v;
	}
}
