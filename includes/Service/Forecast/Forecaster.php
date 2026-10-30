<?php
/**
 * Bundle forecast service (#19 Phase 3 — WC port).
 *
 * Single entry point: `forecast_bundle( $opts )`.
 *
 *   1. Look up the latest mbawoo_reports_bundle_forecast row for (store_id,
 *      bundle_id). If younger than CACHE_TTL_HOURS and the caller
 *      did not pass `force => true`, return the cached forecast.
 *   2. Otherwise gather the input series (last HISTORY_DAYS days).
 *   3. Run AlgorithmPicker::auto_forecast which routes to one of
 *      HoltWinters / Arima / SimpleExponential.
 *   4. Persist a new mbawoo_reports_bundle_forecast row.
 *   5. If the caller passed `current_inventory`, evaluate the next
 *      ALERT_WINDOW_DAYS forecast against inventory * 1.2 and insert
 *      an mbawoo_reports_bundle_forecast_alert row when the headroom is breached.
 *
 * Stores reference single-store, so store_id is always 0; the column
 * remains for future multisite work.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Forecast;

use MarketBasketAnalysis\WooCommerce\Service\Forecast\Algorithms\AlgorithmPicker;

defined( 'ABSPATH' ) || exit;

final class Forecaster {

	public const CACHE_TTL_HOURS     = 24;
	public const HISTORY_DAYS        = 365;
	public const ALERT_WINDOW_DAYS   = 14;
	public const ALERT_HEADROOM_FRAC = 0.2;

	public function __construct(
		private \wpdb $wpdb,
		private ?OrderHistoryAggregator $history = null,
		private ?InventoryLookup $inventory = null
	) {}

	/**
	 * Look up live inventory for the bundle pair. Returns the
	 * bundle-binding minimum (smaller of A's + B's stock).
	 */
	public function get_current_inventory( int $product_a_id, int $product_b_id ): int {
		$lookup = $this->inventory ?? new InventoryLookup();
		$result = $lookup->get_current_inventory( $product_a_id, $product_b_id );
		return (int) ( $result['min_of'] ?? 0 );
	}

	/**
	 * @param array{store_id?:int,bundle_id:string,horizon_days:int,force?:bool,current_inventory?:int|null,gather_series?:callable,product_a_id?:int,product_b_id?:int} $opts
	 * @return array{forecast:array,bundle_forecast_id:int|null,cached:bool,forecasted_at:string,is_placeholder:bool}
	 */
	public function forecast_bundle( array $opts ): array {
		$store_id  = (int) ( $opts['store_id'] ?? 0 );
		$bundle_id = (string) $opts['bundle_id'];
		$horizon   = $this->clamp_horizon( (int) $opts['horizon_days'] );
		$force     = (bool) ( $opts['force'] ?? false );
		$gather    = $opts['gather_series'] ?? null;
		$inventory = array_key_exists( 'current_inventory', $opts ) ? $opts['current_inventory'] : null;

		$table = $this->wpdb->prefix . 'mbawoo_reports_bundle_forecast';

		if ( ! $force ) {
			$latest = $this->find_latest_row( $store_id, $bundle_id );
			if ( null !== $latest && $this->is_fresh( $latest['forecasted_at'] ) && (int) $latest['horizon_days'] >= $horizon ) {
				$parsed = $this->parse_forecast_json( (string) $latest['forecast_json'] );
				if ( null !== $parsed ) {
					return array(
						'forecast'           => $this->trim_forecast( $parsed, $horizon ),
						'bundle_forecast_id' => (int) $latest['forecast_id'],
						'cached'             => true,
						'forecasted_at'      => (string) $latest['forecasted_at'],
						'is_placeholder'     => false,
					);
				}
			}
		}

		$is_placeholder = false;
		if ( is_callable( $gather ) ) {
			$series = (array) $gather( $store_id, $bundle_id, self::HISTORY_DAYS );
		} else {
			$product_a = (int) ( $opts['product_a_id'] ?? 0 );
			$product_b = (int) ( $opts['product_b_id'] ?? 0 );
			if ( 0 === $product_a || 0 === $product_b ) {
				$parts     = explode( '::', $bundle_id );
				$product_a = 0 === $product_a ? (int) ( $parts[1] ?? 0 ) : $product_a;
				$product_b = 0 === $product_b ? (int) ( $parts[2] ?? 0 ) : $product_b;
			}
			$history        = $this->history ?? new OrderHistoryAggregator( $this->wpdb );
			$result         = $history->get_bundle_purchase_series( $product_a, $product_b, self::HISTORY_DAYS );
			$series         = (array) $result['series'];
			$is_placeholder = (bool) $result['is_placeholder'];
		}

		$forecast = AlgorithmPicker::auto_forecast( $series, $horizon );

		$now    = gmdate( 'Y-m-d H:i:s' );
		$insert = $this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$table} (store_id, bundle_id, algorithm, forecasted_at, horizon_days, forecast_json, input_series_json, expires_at)
					VALUES (%d, %s, %s, %s, %d, %s, %s, %s)",
				$store_id,
				$bundle_id,
				(string) $forecast['algorithm'],
				$now,
				$horizon,
				(string) wp_json_encode( $forecast ),
				(string) wp_json_encode( $series ),
				gmdate( 'Y-m-d H:i:s', time() + self::CACHE_TTL_HOURS * 3600 )
			)
		);
		$new_id = $insert ? (int) $this->wpdb->insert_id : null;

		if ( null !== $inventory ) {
			$window_sum  = 0.0;
			$points      = (array) $forecast['point'];
			$window_days = min( self::ALERT_WINDOW_DAYS, count( $points ) );
			for ( $i = 0; $i < $window_days; $i++ ) {
				$window_sum += (float) $points[ $i ];
			}
			$threshold = (float) $inventory * ( 1 + self::ALERT_HEADROOM_FRAC );
			if ( $window_sum > $threshold ) {
				$alert_table = $this->wpdb->prefix . 'mbawoo_reports_bundle_forecast_alert';
				$action      = $window_sum > (float) $inventory * 2 ? 'expedite' : 'reorder';
				$this->wpdb->query(
					$this->wpdb->prepare(
						"INSERT INTO {$alert_table} (store_id, bundle_id, alerted_at, projected_demand, current_inventory, suggested_action)
							VALUES (%d, %s, %s, %f, %d, %s)",
						$store_id,
						$bundle_id,
						$now,
						round( $window_sum, 2 ),
						(int) $inventory,
						$action
					)
				);
			}
		}

		return array(
			'forecast'           => $forecast,
			'bundle_forecast_id' => $new_id,
			'cached'             => false,
			'forecasted_at'      => $now,
			'is_placeholder'     => $is_placeholder,
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function get_latest_forecast( int $store_id, string $bundle_id ): ?array {
		$row = $this->find_latest_row( $store_id, $bundle_id );
		if ( null === $row ) {
			return null;
		}
		$parsed = $this->parse_forecast_json( (string) $row['forecast_json'] );
		if ( null === $parsed ) {
			return null;
		}
		return array(
			'id'            => (int) $row['forecast_id'],
			'forecast'      => $parsed,
			'forecasted_at' => (string) $row['forecasted_at'],
			'horizon_days'  => (int) $row['horizon_days'],
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function get_active_alerts( int $store_id ): array {
		$table = $this->wpdb->prefix . 'mbawoo_reports_bundle_forecast_alert';
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT bundle_id, alerted_at, projected_demand, current_inventory, suggested_action
					FROM {$table}
					WHERE store_id = %d
					ORDER BY alerted_at DESC
					LIMIT 200",
				$store_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$seen = array();
		$out  = array();
		foreach ( $rows as $r ) {
			$bid = (string) $r['bundle_id'];
			if ( isset( $seen[ $bid ] ) ) {
				continue;
			}
			$seen[ $bid ] = true;
			$out[]        = $r;
		}
		return $out;
	}

	private function clamp_horizon( int $h ): int {
		if ( $h < 1 ) {
			return 30;
		}
		if ( $h > 365 ) {
			return 365;
		}
		return $h;
	}

	private function is_fresh( string $forecasted_at ): bool {
		$ts = strtotime( $forecasted_at . ' UTC' );
		if ( false === $ts ) {
			return false;
		}
		return ( time() - $ts ) < self::CACHE_TTL_HOURS * 3600;
	}

	/**
	 * @return array{point:array,lower95:array,upper95:array,algorithm:string,mape:float|null}|null
	 */
	private function parse_forecast_json( string $raw ): ?array {
		$parsed = json_decode( $raw, true );
		if ( ! is_array( $parsed ) ) {
			return null;
		}
		if ( ! isset( $parsed['point'], $parsed['lower95'], $parsed['upper95'], $parsed['algorithm'] ) ) {
			return null;
		}
		if ( ! is_array( $parsed['point'] ) || ! is_array( $parsed['lower95'] ) || ! is_array( $parsed['upper95'] ) ) {
			return null;
		}
		$mape = $parsed['mape'] ?? null;
		if ( null !== $mape && ! is_numeric( $mape ) ) {
			$mape = null;
		}
		return array(
			'point'     => array_map( 'floatval', $parsed['point'] ),
			'lower95'   => array_map( 'floatval', $parsed['lower95'] ),
			'upper95'   => array_map( 'floatval', $parsed['upper95'] ),
			'algorithm' => (string) $parsed['algorithm'],
			'mape'      => null === $mape ? null : (float) $mape,
		);
	}

	/**
	 * @param array{point:array,lower95:array,upper95:array,algorithm:string,mape:float|null} $fc
	 * @return array{point:array,lower95:array,upper95:array,algorithm:string,mape:float|null}
	 */
	private function trim_forecast( array $fc, int $horizon ): array {
		if ( count( $fc['point'] ) <= $horizon ) {
			return $fc;
		}
		$fc['point']   = array_slice( $fc['point'], 0, $horizon );
		$fc['lower95'] = array_slice( $fc['lower95'], 0, $horizon );
		$fc['upper95'] = array_slice( $fc['upper95'], 0, $horizon );
		return $fc;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function find_latest_row( int $store_id, string $bundle_id ): ?array {
		$table = $this->wpdb->prefix . 'mbawoo_reports_bundle_forecast';
		$row   = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT forecast_id, forecasted_at, horizon_days, forecast_json
					FROM {$table}
					WHERE store_id = %d AND bundle_id = %s
					ORDER BY forecasted_at DESC
					LIMIT 1",
				$store_id,
				$bundle_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Default gatherer. Walks mbawoo_orders to count daily occurrences of
	 * the bundle's primary product over the last $days days. If the
	 * orders table is empty or absent, returns a synthetic pulse based
	 * on the matching rule's order_count + window.
	 *
	 * @return array<int,float>
	 */
	private function default_gather_series( int $store_id, string $bundle_id, int $days ): array {
		$parts   = explode( '::', $bundle_id );
		$rule_id = $parts[0] ?? '';
		if ( '' === $rule_id ) {
			return array_fill( 0, $days, 0.0 );
		}
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';
		$row         = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT order_count, window_start, window_end FROM {$rules_table} WHERE rule_id = %s LIMIT 1",
				$rule_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return array_fill( 0, $days, 0.0 );
		}
		$start = strtotime( (string) ( $row['window_start'] ?? 'now' ) . ' UTC' );
		$end   = strtotime( (string) ( $row['window_end'] ?? 'now' ) . ' UTC' );
		if ( false === $start || false === $end || $end <= $start ) {
			$window_days = 30;
		} else {
			$window_days = max( 1, (int) round( ( $end - $start ) / 86400 ) );
		}
		$avg    = ( (float) $row['order_count'] ) / $window_days;
		$series = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$pulse    = 1 + 0.3 * sin( 2 * M_PI * $i / 7 );
			$series[] = max( 0.0, round( $avg * $pulse ) );
		}
		return $series;
	}
}
