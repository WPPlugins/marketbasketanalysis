<?php
/**
 * Additive Holt-Winters triple exponential smoothing (#19 Phase 3 — WC).
 *
 * Port of the Shopify TS holtWinters.server.ts + the algorithms.ts
 * HoltWintersAlgorithm wrapper. Smoothing constants (alpha/beta/gamma)
 * picked by SSE-minimizing coarse grid search; 95% confidence band
 * derived from empirical residual quantiles widened by sqrt(h).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Forecast\Algorithms;

defined( 'ABSPATH' ) || exit;

final class HoltWinters implements AlgorithmInterface {

	public const KEY                    = 'holt_winters';
	public const SEASONAL_ACF_THRESHOLD = 0.3;
	public const MIN_SEASON_LAG         = 4;
	public const MAX_SEASON_LAG         = 14;
	private const SMOOTHING_GRID        = array( 0.05, 0.15, 0.3, 0.5, 0.7, 0.9 );

	/**
	 * @inheritDoc
	 */
	public function forecast( array $series, int $horizon ): array {
		$season_length = $this->pick_season_length( $series );
		$fit           = $this->fit( $series, $season_length );

		$points = array();
		for ( $h = 1; $h <= $horizon; $h++ ) {
			$season_idx = ( $h - 1 ) % $fit['season_length'];
			$pt         = $fit['level'] + $h * $fit['trend'] + $fit['seasonals'][ $season_idx ];
			$points[]   = max( 0.0, $pt );
		}

		$q_low  = $this->quantile( $fit['residuals'], 0.025 );
		$q_high = $this->quantile( $fit['residuals'], 0.975 );
		$lower  = array();
		$upper  = array();
		for ( $h = 1; $h <= $horizon; $h++ ) {
			$scale   = sqrt( $h );
			$lower[] = max( 0.0, $points[ $h - 1 ] + $q_low * $scale );
			$upper[] = max( 0.0, $points[ $h - 1 ] + $q_high * $scale );
		}

		// In-sample fitted = actual - residual for the post-warmup window.
		$actual_tail = array_slice( $series, $season_length );
		$fitted      = array();
		foreach ( $actual_tail as $i => $a ) {
			$fitted[] = (float) $a - ( $fit['residuals'][ $i ] ?? 0.0 );
		}
		$mape = MapeHelper::safe_mape( $actual_tail, $fitted );

		return array(
			'point'     => $points,
			'lower95'   => $lower,
			'upper95'   => $upper,
			'algorithm' => self::KEY,
			'mape'      => $mape,
		);
	}

	/**
	 * Public helper for the AlgorithmPicker.
	 *
	 * @param array<int,float|int> $series
	 * @return array{is_seasonal:bool,best_lag:int,best_acf:float}
	 */
	public static function detect_seasonality( array $series ): array {
		$n = count( $series );
		if ( $n < self::MAX_SEASON_LAG * 2 ) {
			return array(
				'is_seasonal' => false,
				'best_lag'    => 0,
				'best_acf'    => 0.0,
			);
		}
		$best_lag = 0;
		$best_acf = -INF;
		for ( $lag = self::MIN_SEASON_LAG; $lag <= self::MAX_SEASON_LAG; $lag++ ) {
			$r = self::acf( $series, $lag );
			if ( $r > $best_acf ) {
				$best_acf = $r;
				$best_lag = $lag;
			}
		}
		return array(
			'is_seasonal' => $best_acf >= self::SEASONAL_ACF_THRESHOLD,
			'best_lag'    => $best_lag,
			'best_acf'    => $best_acf,
		);
	}

	/**
	 * @param array<int,float|int> $series
	 */
	private static function acf( array $series, int $lag ): float {
		$n = count( $series );
		if ( $lag <= 0 || $lag >= $n ) {
			return 0.0;
		}
		$mean = array_sum( $series ) / $n;
		$num  = 0.0;
		$den  = 0.0;
		for ( $i = 0; $i < $n; $i++ ) {
			$den += ( (float) $series[ $i ] - $mean ) ** 2;
		}
		for ( $i = 0; $i < $n - $lag; $i++ ) {
			$num += ( (float) $series[ $i ] - $mean ) * ( (float) $series[ $i + $lag ] - $mean );
		}
		if ( 0.0 === $den ) {
			return 0.0;
		}
		return $num / $den;
	}

	/**
	 * @param array<int,float|int> $series
	 */
	private function pick_season_length( array $series ): int {
		$det = self::detect_seasonality( $series );
		$s   = $det['is_seasonal'] ? $det['best_lag'] : 7;
		$max = (int) floor( count( $series ) / 2 );
		if ( $s > $max ) {
			$s = $max;
		}
		if ( $s < 2 ) {
			$s = 2;
		}
		return (int) $s;
	}

	/**
	 * Fit Holt-Winters with a coarse grid search for smoothing constants.
	 *
	 * @param array<int,float|int> $series
	 * @return array{level:float,trend:float,seasonals:array<int,float>,residuals:array<int,float>,sse:float,season_length:int}
	 */
	private function fit( array $series, int $season_length ): array {
		$n = count( $series );
		if ( $n < 2 * $season_length ) {
			throw new \RuntimeException(
				sprintf( 'Holt-Winters needs at least %d points, got %d', 2 * absint( $season_length ), absint( $n ) )
			);
		}
		$best = null;
		foreach ( self::SMOOTHING_GRID as $alpha ) {
			foreach ( self::SMOOTHING_GRID as $beta ) {
				foreach ( self::SMOOTHING_GRID as $gamma ) {
					$fit = $this->run( $series, $season_length, $alpha, $beta, $gamma );
					if ( null === $best || $fit['sse'] < $best['sse'] ) {
						$best = $fit;
					}
				}
			}
		}
		return $best;
	}

	/**
	 * @param array<int,float|int> $series
	 * @return array{level:float,trend:float,seasonals:array<int,float>,residuals:array<int,float>,sse:float,season_length:int}
	 */
	private function run( array $series, int $season_length, float $alpha, float $beta, float $gamma ): array {
		$first_cycle  = array_slice( $series, 0, $season_length );
		$second_cycle = array_slice( $series, $season_length, $season_length );

		$initial_level = array_sum( $first_cycle ) / $season_length;
		$trend_sum     = 0.0;
		for ( $i = 0; $i < $season_length; $i++ ) {
			$trend_sum += ( (float) $second_cycle[ $i ] - (float) $first_cycle[ $i ] ) / $season_length;
		}
		$initial_trend = $trend_sum / $season_length;
		$seasonals     = array();
		foreach ( $first_cycle as $v ) {
			$seasonals[] = (float) $v - $initial_level;
		}

		$level     = $initial_level;
		$trend     = $initial_trend;
		$residuals = array();
		$sse       = 0.0;

		$len = count( $series );
		for ( $t = 0; $t < $len; $t++ ) {
			$season_idx = $t % $season_length;
			$yhat       = $level + $trend + $seasonals[ $season_idx ];
			$y          = (float) $series[ $t ];
			$err        = $y - $yhat;
			if ( $t >= $season_length ) {
				$residuals[] = $err;
				$sse        += $err * $err;
			}
			$new_level    = $alpha * ( $y - $seasonals[ $season_idx ] ) + ( 1 - $alpha ) * ( $level + $trend );
			$new_trend    = $beta * ( $new_level - $level ) + ( 1 - $beta ) * $trend;
			$new_seasonal = $gamma * ( $y - $new_level ) + ( 1 - $gamma ) * $seasonals[ $season_idx ];
			$level        = $new_level;
			$trend        = $new_trend;

			$seasonals[ $season_idx ] = $new_seasonal;
		}

		return array(
			'level'         => $level,
			'trend'         => $trend,
			'seasonals'     => $seasonals,
			'residuals'     => $residuals,
			'sse'           => $sse,
			'season_length' => $season_length,
		);
	}

	/**
	 * Linear-interpolation quantile (type-7), matches numpy.quantile.
	 *
	 * @param array<int,float> $values
	 */
	private function quantile( array $values, float $p ): float {
		if ( empty( $values ) ) {
			return 0.0;
		}
		$sorted = $values;
		sort( $sorted );
		$idx = $p * ( count( $sorted ) - 1 );
		$lo  = (int) floor( $idx );
		$hi  = (int) ceil( $idx );
		if ( $lo === $hi ) {
			return (float) $sorted[ $lo ];
		}
		$frac = $idx - $lo;
		return (float) $sorted[ $lo ] * ( 1 - $frac ) + (float) $sorted[ $hi ] * $frac;
	}
}
