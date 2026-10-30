<?php
/**
 * Per-product price elasticity calculator (Tier C: Pricing
 * Intelligence). Ported from
 * packages/shopify/app/services/pricing/elasticity.server.ts.
 *
 * Estimates the price elasticity of demand epsilon for a single
 * product using a log-log OLS regression on the product's daily
 * (price, units_sold) pairs:
 *
 *   log(units_sold) = alpha + epsilon * log(price) + error
 *
 * Confidence is the R-squared of the fit clamped to [0, 1]. Below
 * MIN_CONFIDENCE or MIN_SAMPLE_SIZE we return a conservative
 * "unit elastic" default so downstream consumers fall through to
 * the no-op suggestion instead of acting on noise.
 *
 * Pure compute layer — no DB / WC dependency. The Engine facade
 * supplies observations.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Pricing;

defined( 'ABSPATH' ) || exit;

final class Elasticity {

	public const MIN_CONFIDENCE  = 0.7;
	public const MIN_SAMPLE_SIZE = 14;
	public const ELASTICITY_MIN  = -10.0;
	public const ELASTICITY_MAX  = 0.0;

	/**
	 * Compute elasticity from a list of daily (price, units) pairs.
	 *
	 * @param array<int, array{priceUsd:float, unitsSold:float}> $observations
	 *
	 * @return array{elasticity:float, confidence:float, sampleSize:int}
	 */
	public static function from_observations( array $observations ): array {
		$cleaned = array();
		foreach ( $observations as $obs ) {
			if ( ! is_array( $obs ) ) {
				continue;
			}
			$price = isset( $obs['priceUsd'] ) ? (float) $obs['priceUsd'] : 0.0;
			$units = isset( $obs['unitsSold'] ) ? (float) $obs['unitsSold'] : 0.0;
			if ( ! is_finite( $price ) || $price <= 0 ) {
				continue;
			}
			if ( ! is_finite( $units ) || $units <= 0 ) {
				continue;
			}
			$cleaned[] = array(
				'priceUsd'  => $price,
				'unitsSold' => $units,
			);
		}
		$n = count( $cleaned );
		if ( $n < self::MIN_SAMPLE_SIZE ) {
			return self::conservative_default( $n );
		}

		$xs = array();
		$ys = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$xs[ $i ] = log( $cleaned[ $i ]['priceUsd'] );
			$ys[ $i ] = log( $cleaned[ $i ]['unitsSold'] );
		}

		$fit = self::linear_regression( $xs, $ys );
		if ( $fit === null ) {
			return self::conservative_default( $n );
		}

		// R-squared.
		$mean_y = array_sum( $ys ) / $n;
		$ss_tot = 0.0;
		$ss_res = 0.0;
		for ( $i = 0; $i < $n; $i++ ) {
			$y_hat   = $fit['intercept'] + $fit['slope'] * $xs[ $i ];
			$ss_tot += ( $ys[ $i ] - $mean_y ) ** 2;
			$ss_res += ( $ys[ $i ] - $y_hat ) ** 2;
		}
		$r_squared = $ss_tot === 0.0 ? 0.0 : 1 - $ss_res / $ss_tot;
		if ( ! is_finite( $r_squared ) ) {
			$r_squared = 0.0;
		}
		$r_squared = self::clamp( $r_squared, 0.0, 1.0 );

		$elasticity = $fit['slope'];
		if ( ! is_finite( $elasticity ) ) {
			$elasticity = -1.0;
		}
		$elasticity = self::clamp( $elasticity, self::ELASTICITY_MIN, self::ELASTICITY_MAX );

		if ( $r_squared < self::MIN_CONFIDENCE ) {
			return self::conservative_default( $n );
		}
		return array(
			'elasticity' => $elasticity,
			'confidence' => $r_squared,
			'sampleSize' => $n,
		);
	}

	/**
	 * @return array{elasticity:float, confidence:float, sampleSize:int}
	 */
	private static function conservative_default( int $sample_size ): array {
		return array(
			'elasticity' => -1.0,
			'confidence' => 0.0,
			'sampleSize' => $sample_size,
		);
	}

	/**
	 * Closed-form OLS slope + intercept.
	 *
	 * @param float[] $xs
	 * @param float[] $ys
	 *
	 * @return array{slope:float, intercept:float}|null
	 */
	private static function linear_regression( array $xs, array $ys ): ?array {
		$n = count( $xs );
		if ( $n === 0 || $n !== count( $ys ) ) {
			return null;
		}
		$sx  = 0.0;
		$sy  = 0.0;
		$sxx = 0.0;
		$sxy = 0.0;
		for ( $i = 0; $i < $n; $i++ ) {
			$x    = $xs[ $i ];
			$y    = $ys[ $i ];
			$sx  += $x;
			$sy  += $y;
			$sxx += $x * $x;
			$sxy += $x * $y;
		}
		$denom = $n * $sxx - $sx * $sx;
		if ( $denom === 0.0 ) {
			return null;
		}
		$slope     = ( $n * $sxy - $sx * $sy ) / $denom;
		$intercept = ( $sy - $slope * $sx ) / $n;
		return array(
			'slope'     => $slope,
			'intercept' => $intercept,
		);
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
