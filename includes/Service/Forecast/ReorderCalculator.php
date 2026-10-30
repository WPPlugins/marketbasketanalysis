<?php
/**
 * Reorder-quantity recommendation (#19 Phase 3 — WC port).
 *
 * Same formula as the Shopify TS port:
 *   projected_demand = ceil(sum(point[0..horizon)))
 *   safety_stock     = ceil(projected_demand * 0.2)
 *   suggested        = max(0, projected_demand + safety_stock - inventory)
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Forecast;

defined( 'ABSPATH' ) || exit;

final class ReorderCalculator {

	public const SAFETY_STOCK_FRACTION = 0.2;

	/**
	 * @param array<int,float|int> $point_series
	 * @return array{suggested_qty:int,projected_demand:int,safety_stock:int,current_inventory:int,reasoning:string}
	 */
	public static function compute( array $point_series, int $current_inventory ): array {
		$raw = 0.0;
		foreach ( $point_series as $v ) {
			$raw += (float) $v;
		}
		$projected_demand = (int) ceil( $raw );
		$safety_stock     = (int) ceil( $projected_demand * self::SAFETY_STOCK_FRACTION );
		$target           = $projected_demand + $safety_stock;
		$suggested_qty    = max( 0, $target - $current_inventory );
		$horizon_days     = count( $point_series );

		if ( 0 === $suggested_qty ) {
			$reasoning = sprintf(
				'Inventory of %d covers projected demand of %d over %d days plus %d safety stock. No reorder needed.',
				$current_inventory,
				$projected_demand,
				$horizon_days,
				$safety_stock
			);
		} else {
			$reasoning = sprintf(
				'Projected demand %d units over %d days + %d safety stock - %d on-hand = reorder %d.',
				$projected_demand,
				$horizon_days,
				$safety_stock,
				$current_inventory,
				$suggested_qty
			);
		}

		return array(
			'suggested_qty'     => $suggested_qty,
			'projected_demand'  => $projected_demand,
			'safety_stock'      => $safety_stock,
			'current_inventory' => $current_inventory,
			'reasoning'         => $reasoning,
		);
	}
}
