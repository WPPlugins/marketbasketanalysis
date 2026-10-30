<?php
/**
 * Shared MAPE helper for the forecast algorithms (#19 Phase 3).
 *
 * Returns null on an all-zero series so the admin can render "n/a"
 * instead of a misleading zero — matches the Shopify TS port's
 * safeMape().
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Forecast\Algorithms;

defined( 'ABSPATH' ) || exit;

final class MapeHelper {

	/**
	 * @param array<int,float|int> $actual
	 * @param array<int,float|int> $predicted
	 */
	public static function safe_mape( array $actual, array $predicted ): ?float {
		if ( empty( $actual ) || empty( $predicted ) ) {
			return null;
		}
		$len = min( count( $actual ), count( $predicted ) );
		$sum = 0.0;
		$n   = 0;
		for ( $i = 0; $i < $len; $i++ ) {
			$a = (float) $actual[ $i ];
			if ( 0.0 === $a ) {
				continue;
			}
			$sum += abs( ( $a - (float) $predicted[ $i ] ) / $a );
			++$n;
		}
		if ( 0 === $n ) {
			return null;
		}
		return ( $sum / $n ) * 100.0;
	}
}
