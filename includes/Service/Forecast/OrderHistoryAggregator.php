<?php
/**
 * Bundle-purchase history aggregator (#19 Wave 2 - WC port).
 *
 * Returns a daily count series of orders that contained BOTH products
 * of a bundle within the last `days` days. Replaces the synthetic
 * placeholder Forecaster used in the Phase-3 spike.
 *
 * Data source: WC's classic order-items tables, joined to order rows
 * to apply a date filter:
 *
 *   wp_woocommerce_order_items     (one row per line item; order_id + name + type)
 *   wp_woocommerce_order_itemmeta  (key/value, '_product_id' carries the product PK)
 *   wp_posts                       (the `shop_order` post row; date_created)
 *
 * Or, when HPOS (High-Performance Order Storage) is enabled:
 *   wp_wc_orders + wp_woocommerce_order_items + wp_woocommerce_order_itemmeta
 *
 * We detect HPOS by checking for `\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()`
 * and only fall back to the posts join if the helper is absent (i.e. WC
 * < 8.x). The line-item + meta tables exist in both layouts and the
 * forecast service stays agnostic.
 *
 * Cache: 1h via a WP transient keyed on (productA, productB, days).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Forecast;

defined( 'ABSPATH' ) || exit;

final class OrderHistoryAggregator {

	private const CACHE_TTL_SECONDS = 3600; // 1h
	private const TRANSIENT_PREFIX  = 'mbawoo_forecast_history_';

	public function __construct( private \wpdb $wpdb ) {}

	/**
	 * Returns `$days` element array of daily bundle-purchase counts,
	 * oldest first. When real data is unavailable, returns the synthetic
	 * fallback alongside `is_placeholder=true`.
	 *
	 * @return array{series:array<int,float>,is_placeholder:bool}
	 */
	public function get_bundle_purchase_series(
		int $product_a_id,
		int $product_b_id,
		int $days = 365
	): array {
		$days = $this->clamp_days( $days );

		$cache_key = self::TRANSIENT_PREFIX . $product_a_id . '_' . $product_b_id . '_' . $days;
		if ( function_exists( 'get_transient' ) ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['series'], $cached['is_placeholder'] ) ) {
				return array(
					'series'         => array_map( 'floatval', (array) $cached['series'] ),
					'is_placeholder' => (bool) $cached['is_placeholder'],
				);
			}
		}

		$result = $this->build_series( $product_a_id, $product_b_id, $days );

		if ( function_exists( 'set_transient' ) ) {
			set_transient( $cache_key, $result, self::CACHE_TTL_SECONDS );
		}

		return $result;
	}

	/**
	 * @return array{series:array<int,float>,is_placeholder:bool}
	 */
	private function build_series( int $product_a_id, int $product_b_id, int $days ): array {
		if ( $product_a_id <= 0 || $product_b_id <= 0 ) {
			return array(
				'series'         => $this->synth_seasonal_series( $days ),
				'is_placeholder' => true,
			);
		}

		$rows = $this->query_daily_counts( $product_a_id, $product_b_id, $days );
		if ( $rows === null ) {
			return array(
				'series'         => $this->synth_seasonal_series( $days ),
				'is_placeholder' => true,
			);
		}

		$series       = array_fill( 0, $days, 0.0 );
		$window_end   = $this->start_of_utc_day( time() );
		$window_start = $window_end - ( $days - 1 ) * 86400;
		$total        = 0.0;

		foreach ( $rows as $row ) {
			$ts = strtotime( ( (string) ( $row['day'] ?? '' ) ) . ' 00:00:00 UTC' );
			if ( false === $ts ) {
				continue;
			}
			$ts_day = $this->start_of_utc_day( $ts );
			if ( $ts_day < $window_start || $ts_day > $window_end ) {
				continue;
			}
			$idx = (int) ( ( $ts_day - $window_start ) / 86400 );
			if ( $idx < 0 || $idx >= $days ) {
				continue;
			}
			$count           = (int) ( $row['cnt'] ?? 0 );
			$series[ $idx ] += $count;
			$total          += $count;
		}

		if ( $total <= 0 ) {
			return array(
				'series'         => $this->synth_seasonal_series( $days ),
				'is_placeholder' => true,
			);
		}

		return array(
			'series'         => $series,
			'is_placeholder' => false,
		);
	}

	/**
	 * Query the order tables for the daily count of orders that contain
	 * BOTH $product_a_id AND $product_b_id within the date window.
	 *
	 * Returns null on a SQL failure; downstream treats that as the
	 * "no data, fall back to synthetic" path.
	 *
	 * @return list<array{day:string,cnt:int}>|null
	 */
	private function query_daily_counts( int $product_a_id, int $product_b_id, int $days ): ?array {
		$items_table = $this->wpdb->prefix . 'woocommerce_order_items';
		$meta_table  = $this->wpdb->prefix . 'woocommerce_order_itemmeta';

		$since_ts = gmdate( 'Y-m-d 00:00:00', time() - ( $days - 1 ) * 86400 );

		if ( $this->is_hpos_enabled() ) {
			$orders_table = $this->wpdb->prefix . 'wc_orders';
			$date_col     = 'date_created_gmt';
			$status_col   = 'status';
			$id_col       = 'id';
		} else {
			$orders_table = $this->wpdb->posts;
			$date_col     = 'post_date_gmt';
			$status_col   = 'post_status';
			$id_col       = 'ID';
		}

		// CTE-style: select order_ids that contain product_a, intersect
		// with order_ids that contain product_b, then group by day.
		// MySQL 5.x compatibility forbids WITH; emulate with two
		// derived subqueries joined on order_id.
		$sql = "
			SELECT DATE(o.{$date_col}) AS day, COUNT(DISTINCT a.order_id) AS cnt
			FROM (
				SELECT DISTINCT i.order_id
				FROM {$items_table} i
				INNER JOIN {$meta_table} m ON m.order_item_id = i.order_item_id
				WHERE i.order_item_type = 'line_item'
				  AND m.meta_key = '_product_id'
				  AND m.meta_value = %s
			) a
			INNER JOIN (
				SELECT DISTINCT i.order_id
				FROM {$items_table} i
				INNER JOIN {$meta_table} m ON m.order_item_id = i.order_item_id
				WHERE i.order_item_type = 'line_item'
				  AND m.meta_key = '_product_id'
				  AND m.meta_value = %s
			) b ON b.order_id = a.order_id
			INNER JOIN {$orders_table} o ON o.{$id_col} = a.order_id
			WHERE o.{$date_col} >= %s
			  AND o.{$status_col} IN ('wc-completed','wc-processing','completed','processing')
			GROUP BY DATE(o.{$date_col})
		";

		$prepared = $this->wpdb->prepare(
			$sql,
			(string) $product_a_id,
			(string) $product_b_id,
			$since_ts
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->wpdb->get_results( $prepared, ARRAY_A );
		if ( null === $rows ) {
			// $wpdb returns null for SQL errors.
			return null;
		}
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'day' => (string) ( $r['day'] ?? '' ),
				'cnt' => (int) ( $r['cnt'] ?? 0 ),
			);
		}
		return $out;
	}

	private function is_hpos_enabled(): bool {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) ) {
			$method = array( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil', 'custom_orders_table_usage_is_enabled' );
			if ( is_callable( $method ) ) {
				return (bool) call_user_func( $method );
			}
		}
		return false;
	}

	private function start_of_utc_day( int $timestamp ): int {
		return (int) ( $timestamp - ( $timestamp % 86400 ) );
	}

	private function clamp_days( int $days ): int {
		if ( $days < 1 ) {
			return 365;
		}
		if ( $days > 1825 ) {
			return 1825;
		}
		return $days;
	}

	/**
	 * Small seasonal series. Mean of 2 units/day with a weekly +/-1
	 * modulation; same shape as the Shopify + BC ports.
	 *
	 * @return array<int,float>
	 */
	private function synth_seasonal_series( int $days ): array {
		$series = array_fill( 0, $days, 0.0 );
		$mean   = 2.0;
		for ( $i = 0; $i < $days; $i++ ) {
			$pulse        = sin( 2 * M_PI * $i / 7 );
			$series[ $i ] = max( 0.0, (float) round( $mean + $pulse ) );
		}
		return $series;
	}
}
