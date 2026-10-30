<?php
/**
 * ARIMA-style algorithm (#19 Phase 3 — WC port).
 *
 * Linear-trend de-trend + MA(1) on the centered residuals. Theta
 * picked by SSE on a coarse grid. Same shape as the Shopify TS port.
 *
 * Not a full Box-Jenkins fit. Used by AlgorithmPicker when we have
 * >= 104 points without strong seasonality.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Forecast\Algorithms;

defined( 'ABSPATH' ) || exit;

final class Arima implements AlgorithmInterface {

	public const KEY         = 'arima';
	private const THETA_GRID = array( -0.9, -0.5, -0.2, 0.0, 0.2, 0.5, 0.9 );

	/**
	 * @inheritDoc
	 */
	public function forecast( array $series, int $horizon ): array {
		if ( count( $series ) < 4 ) {
			// Tiny series — fall back to simple_exp.
			return ( new SimpleExponential() )->forecast( $series, $horizon );
		}

		$trend     = $this->linear_trend( $series );
		$slope     = $trend['slope'];
		$intercept = $trend['intercept'];

		$detrended = array();
		foreach ( $series as $i => $v ) {
			$detrended[] = (float) $v - ( $intercept + $slope * $i );
		}
		$mean     = array_sum( $detrended ) / count( $detrended );
		$centered = array();
		foreach ( $detrended as $v ) {
			$centered[] = $v - $mean;
		}

		$best_theta = 0.0;
		$best_sse   = INF;
		foreach ( self::THETA_GRID as $theta ) {
			$sse        = 0.0;
			$prev_resid = 0.0;
			$len        = count( $centered );
			for ( $t = 1; $t < $len; $t++ ) {
				$pred       = $theta * $prev_resid;
				$err        = $centered[ $t ] - $pred;
				$sse       += $err * $err;
				$prev_resid = $err;
			}
			if ( $sse < $best_sse ) {
				$best_sse   = $sse;
				$best_theta = $theta;
			}
		}

		$prev_resid       = 0.0;
		$fitted_detrended = array();
		$len              = count( $centered );
		for ( $t = 0; $t < $len; $t++ ) {
			$pred               = 0 === $t ? 0.0 : $best_theta * $prev_resid;
			$err                = $centered[ $t ] - $pred;
			$fitted_detrended[] = $pred + $mean;
			$prev_resid         = $err;
		}
		$fitted = array();
		foreach ( $fitted_detrended as $i => $v ) {
			$fitted[] = $v + $intercept + $slope * $i;
		}
		$residuals = array();
		foreach ( $series as $i => $v ) {
			$residuals[] = (float) $v - $fitted[ $i ];
		}
		$sd = $this->stddev( $residuals );
		$z  = 1.96;

		$last_idx = count( $series ) - 1;
		$point    = array();
		$lower    = array();
		$upper    = array();
		for ( $h = 1; $h <= $horizon; $h++ ) {
			$trend_at        = $intercept + $slope * ( $last_idx + $h );
			$ma_contribution = 1 === $h ? $best_theta * $prev_resid : 0.0;
			$pt              = max( 0.0, $trend_at + $mean + $ma_contribution );
			$scale           = sqrt( $h );
			$point[]         = $pt;
			$lower[]         = max( 0.0, $pt - $z * $sd * $scale );
			$upper[]         = max( 0.0, $pt + $z * $sd * $scale );
		}

		$mape = MapeHelper::safe_mape( $series, $fitted );

		return array(
			'point'     => $point,
			'lower95'   => $lower,
			'upper95'   => $upper,
			'algorithm' => self::KEY,
			'mape'      => $mape,
		);
	}

	/**
	 * @param array<int,float|int> $series
	 * @return array{slope:float,intercept:float}
	 */
	private function linear_trend( array $series ): array {
		$n   = count( $series );
		$sx  = 0.0;
		$sy  = 0.0;
		$sxx = 0.0;
		$sxy = 0.0;
		for ( $i = 0; $i < $n; $i++ ) {
			$sx  += $i;
			$sy  += (float) $series[ $i ];
			$sxx += $i * $i;
			$sxy += $i * (float) $series[ $i ];
		}
		$denom = $n * $sxx - $sx * $sx;
		if ( 0.0 === $denom ) {
			return array(
				'slope'     => 0.0,
				'intercept' => $sy / $n,
			);
		}
		$slope     = ( $n * $sxy - $sx * $sy ) / $denom;
		$intercept = ( $sy - $slope * $sx ) / $n;
		return array(
			'slope'     => $slope,
			'intercept' => $intercept,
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
