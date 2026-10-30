<?php
/**
 * Simple exponential smoothing (#19 Phase 3 — WC port).
 *
 * Single-parameter alpha; the cheapest fallback. No trend, no
 * seasonality. Used by the AlgorithmPicker when the input series is
 * < 30 points or 30..104 points without detectable seasonality.
 *
 * Alpha is picked by SSE on a coarse grid (same constants as the
 * Shopify TS port for cross-platform parity).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Forecast\Algorithms;

defined( 'ABSPATH' ) || exit;

final class SimpleExponential implements AlgorithmInterface {

	public const KEY         = 'simple_exp';
	private const ALPHA_GRID = array( 0.05, 0.1, 0.2, 0.3, 0.5, 0.7, 0.9 );

	/**
	 * @inheritDoc
	 *
	 * @param array<int,float|int> $series
	 * @return array{point:array<int,float>,lower95:array<int,float>,upper95:array<int,float>,algorithm:string,mape:float|null}
	 */
	public function forecast( array $series, int $horizon ): array {
		if ( empty( $series ) ) {
			$zeros = array_fill( 0, $horizon, 0.0 );
			return array(
				'point'     => $zeros,
				'lower95'   => $zeros,
				'upper95'   => $zeros,
				'algorithm' => self::KEY,
				'mape'      => null,
			);
		}

		$best_alpha = self::ALPHA_GRID[0];
		$best_sse   = INF;
		foreach ( self::ALPHA_GRID as $alpha ) {
			$run = $this->run_simple_exp( $series, $alpha );
			if ( $run['sse'] < $best_sse ) {
				$best_sse   = $run['sse'];
				$best_alpha = $alpha;
			}
		}

		$run   = $this->run_simple_exp( $series, $best_alpha );
		$level = $run['level'];
		$sd    = $this->stddev( $run['residuals'] );
		$z     = 1.96;

		$point   = array_fill( 0, $horizon, $level );
		$lower95 = array();
		$upper95 = array();
		for ( $h = 1; $h <= $horizon; $h++ ) {
			$scale     = sqrt( $h );
			$lower95[] = max( 0.0, $level - $z * $sd * $scale );
			$upper95[] = max( 0.0, $level + $z * $sd * $scale );
		}

		$mape = MapeHelper::safe_mape( $series, $run['fitted'] );

		return array(
			'point'     => $point,
			'lower95'   => $lower95,
			'upper95'   => $upper95,
			'algorithm' => self::KEY,
			'mape'      => $mape,
		);
	}

	/**
	 * @param array<int,float|int> $series
	 * @return array{level:float,sse:float,residuals:array<int,float>,fitted:array<int,float>}
	 */
	private function run_simple_exp( array $series, float $alpha ): array {
		$level     = (float) $series[0];
		$sse       = 0.0;
		$residuals = array();
		$fitted    = array( $level );
		$n_series  = count( $series );
		for ( $t = 1; $t < $n_series; $t++ ) {
			$y           = (float) $series[ $t ];
			$err         = $y - $level;
			$residuals[] = $err;
			$sse        += $err * $err;
			$level       = $alpha * $y + ( 1 - $alpha ) * $level;
			$fitted[]    = $level;
		}
		return array(
			'level'     => $level,
			'sse'       => $sse,
			'residuals' => $residuals,
			'fitted'    => $fitted,
		);
	}

	/**
	 * @param array<int,float> $values
	 */
	private function stddev( array $values ): float {
		$n = count( $values );
		if ( $n < 2 ) {
			return 0.0;
		}
		$mean = array_sum( $values ) / $n;
		$sse  = 0.0;
		foreach ( $values as $v ) {
			$sse += ( $v - $mean ) ** 2;
		}
		return sqrt( $sse / ( $n - 1 ) );
	}
}
