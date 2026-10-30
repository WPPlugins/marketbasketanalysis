<?php
/**
 * Common forecast-algorithm interface (#19 Phase 3 — WC port).
 *
 * Every algorithm (HoltWinters / SimpleExponential / Arima) produces
 * the same ForecastResult shape:
 *
 *   [
 *     'point'     => float[]   // point estimate per horizon step
 *     'lower95'   => float[]   // lower 95% confidence bound
 *     'upper95'   => float[]   // upper 95% confidence bound
 *     'algorithm' => string    // "holt_winters" | "arima" | "simple_exp"
 *     'mape'      => float|null // in-sample MAPE; null when undefined
 *   ]
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Forecast\Algorithms;

defined( 'ABSPATH' ) || exit;

interface AlgorithmInterface {
	/**
	 * @param array<int,float|int> $series   Daily input series.
	 * @param int                  $horizon  Forecast horizon in days.
	 * @return array{point:array<int,float>,lower95:array<int,float>,upper95:array<int,float>,algorithm:string,mape:float|null}
	 */
	public function forecast( array $series, int $horizon ): array;
}
