<?php
/**
 * Multi-algorithm picker + autoForecast helper (#19 Phase 3 — WC port).
 *
 * Same routing logic as the Shopify TS port:
 *   - n < 30            -> simple_exp
 *   - 30 <= n < 104     -> holt_winters if seasonal else simple_exp
 *   - n >= 104          -> holt_winters if seasonal else arima
 *
 * Seasonality detection via HoltWinters::detect_seasonality (ACF
 * peak between lags 4..14 with threshold 0.3).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Forecast\Algorithms;

defined( 'ABSPATH' ) || exit;

final class AlgorithmPicker {

	/**
	 * @param array<int,float|int> $series
	 */
	public static function pick( array $series ): string {
		$n = count( $series );
		if ( $n < 30 ) {
			return SimpleExponential::KEY;
		}
		$seasonal = HoltWinters::detect_seasonality( $series );
		if ( $n < 104 ) {
			return $seasonal['is_seasonal'] ? HoltWinters::KEY : SimpleExponential::KEY;
		}
		return $seasonal['is_seasonal'] ? HoltWinters::KEY : Arima::KEY;
	}

	public static function get( string $key ): AlgorithmInterface {
		switch ( $key ) {
			case HoltWinters::KEY:
				return new HoltWinters();
			case Arima::KEY:
				return new Arima();
			case SimpleExponential::KEY:
			default:
				return new SimpleExponential();
		}
	}

	/**
	 * @param array<int,float|int> $series
	 * @return array{point:array<int,float>,lower95:array<int,float>,upper95:array<int,float>,algorithm:string,mape:float|null}
	 */
	public static function auto_forecast( array $series, int $horizon ): array {
		$key = self::pick( $series );
		return self::get( $key )->forecast( $series, $horizon );
	}
}
