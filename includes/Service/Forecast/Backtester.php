<?php
/**
 * Walk-forward backtest (#19 Phase 3 — WC port).
 *
 * Pure-function port of the Shopify backtest.server.ts. For each
 * day in the last WINDOW_DAYS, fits on the prior TRAIN_DAYS points
 * and forecasts one step ahead. Overall MAPE is the headline metric.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Forecast;

use MarketBasketAnalysis\WooCommerce\Service\Forecast\Algorithms\AlgorithmPicker;

defined( 'ABSPATH' ) || exit;

final class Backtester {

	public const WINDOW_DAYS = 60;
	public const TRAIN_DAYS  = 100;

	/**
	 * @param array<int,float|int> $series
	 * @return array{mape:float|null,history:array<int,array{date:string,actual:float,predicted:float}>}
	 */
	public static function backtest_series( array $series, int $window_days = self::WINDOW_DAYS, int $train_days = self::TRAIN_DAYS, ?int $reference_ts = null ): array {
		if ( null === $reference_ts ) {
			$reference_ts = time();
		}
		$n = count( $series );
		if ( $n < $train_days + 1 ) {
			return array(
				'mape'    => null,
				'history' => array(),
			);
		}
		$effective_window = min( $window_days, $n - $train_days );
		$start_idx        = $n - $effective_window;

		$history = array();
		$sum_pct = 0.0;
		$counted = 0;

		for ( $i = $start_idx; $i < $n; $i++ ) {
			$train = array_slice( $series, max( 0, $i - $train_days ), $i - max( 0, $i - $train_days ) );
			if ( count( $train ) < 2 ) {
				continue;
			}
			$fc        = AlgorithmPicker::auto_forecast( $train, 1 );
			$predicted = isset( $fc['point'][0] ) ? (float) $fc['point'][0] : 0.0;
			$actual    = (float) $series[ $i ];
			$offset    = $n - 1 - $i;
			$history[] = array(
				'date'      => self::iso_date( $reference_ts, -$offset ),
				'actual'    => $actual,
				'predicted' => round( $predicted, 2 ),
			);
			if ( 0.0 !== $actual ) {
				$sum_pct += abs( ( $actual - $predicted ) / $actual );
				++$counted;
			}
		}

		$mape = 0 === $counted ? null : round( ( $sum_pct / $counted ) * 100.0, 2 );
		return array(
			'mape'    => $mape,
			'history' => $history,
		);
	}

	public function __construct( private \wpdb $wpdb ) {}

	/**
	 * Run a backtest pulling the input series from the latest cached
	 * forecast row. Stamps backtest_mape on that row.
	 *
	 * @return array{mape:float|null,history:array}
	 */
	public function run_for_bundle( int $store_id, string $bundle_id, ?array $series = null ): array {
		if ( null === $series ) {
			$table = $this->wpdb->prefix . 'mbawoo_reports_bundle_forecast';
			$row   = $this->wpdb->get_row(
				$this->wpdb->prepare(
					"SELECT forecast_id, input_series_json FROM {$table}
						WHERE store_id = %d AND bundle_id = %s
						ORDER BY forecasted_at DESC LIMIT 1",
					$store_id,
					$bundle_id
				),
				ARRAY_A
			);
			if ( ! is_array( $row ) ) {
				return array(
					'mape'    => null,
					'history' => array(),
				);
			}
			$parsed      = json_decode( (string) $row['input_series_json'], true );
			$series      = is_array( $parsed ) ? array_map( 'floatval', $parsed ) : array();
			$forecast_id = (int) $row['forecast_id'];
		} else {
			$forecast_id = 0;
		}

		$result = self::backtest_series( $series );
		if ( $forecast_id > 0 && null !== $result['mape'] ) {
			$table = $this->wpdb->prefix . 'mbawoo_reports_bundle_forecast';
			$this->wpdb->query(
				$this->wpdb->prepare(
					"UPDATE {$table} SET backtest_mape = %f WHERE forecast_id = %d",
					(float) $result['mape'],
					$forecast_id
				)
			);
		}
		return $result;
	}

	private static function iso_date( int $reference_ts, int $offset_days ): string {
		return gmdate( 'Y-m-d', $reference_ts + $offset_days * 86400 );
	}
}
