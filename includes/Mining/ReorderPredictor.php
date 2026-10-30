<?php
/**
 * Per-customer reorder prediction.
 *
 * Given a customer ID, scans their order history and predicts when
 * each product they have purchased two or more times is likely to be
 * reordered. Used by the Recharge / Loop / Smartrr ecosystem partners
 * (and the public MCP `predict_reorder` tool) to drive replenishment
 * campaigns, subscription nudges, and B2B account suggestions.
 *
 * Mirrors the Shopify backend's `reorderPredictor.server.ts` algorithm
 * so the response shape is identical across platforms, agents that
 * speak to one storefront work against the other without rewriting.
 *
 * For each (customer, product) pair with N >= 2 distinct order dates:
 *   - mean interval between order dates (days)
 *   - standard deviation of the intervals
 *   - last ordered date
 *   - predicted next reorder date = lastOrdered + meanInterval
 *   - confidence (0..1) derived from the coefficient of variation
 *   - status: overdue / due_soon / on_track / not_predictable
 *
 * Single-order SKUs are skipped (no interval to compute). SKUs whose
 * coefficient of variation exceeds 1.0 are flagged not_predictable so
 * downstream consumers don't treat noise as signal.
 *
 * Data path:
 *   - WC analytics table `wp_wc_order_product_lookup` is the
 *     primary source (one row per (order, product), HPOS-agnostic),
 *     joined to `wp_wc_orders` (HPOS) or `wp_posts` (legacy) for
 *     status + date filtering and the customer_id column.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

final class ReorderPredictor {

	/**
	 * Order statuses considered "real" purchases for prediction.
	 * Matches the OrderExtractor used by mining, refunded / cancelled
	 * orders are excluded since they don't represent a reorder
	 * cadence.
	 */
	private const COMPLETED_STATUSES = array( 'completed', 'processing', 'on-hold' );

	private const DEFAULT_ORDER_LIMIT = 100;
	private const MIN_ORDER_LIMIT     = 10;
	private const MAX_ORDER_LIMIT     = 200;

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Generate predictions for one customer.
	 *
	 * @param int      $customer_id        WP/WC customer ID.
	 * @param int|null $product_id_filter  Restrict output to this product only.
	 * @param int      $order_limit        Max recent orders to pull (clamped to 10..200).
	 *
	 * @return array{
	 *   customerId: int,
	 *   totalOrders: int,
	 *   windowOrders: int,
	 *   predictions: array<int, array{
	 *     productId: int,
	 *     sku: string|null,
	 *     title: string|null,
	 *     totalOrders: int,
	 *     lastOrderedAt: string,
	 *     meanIntervalDays: float,
	 *     stdevDays: float,
	 *     predictedNextAt: string,
	 *     daysUntilPredicted: int,
	 *     confidence: float,
	 *     status: string
	 *   }>
	 * }
	 */
	public function predict_for_customer(
		int $customer_id,
		?int $product_id_filter = null,
		int $order_limit = self::DEFAULT_ORDER_LIMIT
	): array {
		$order_limit = max( self::MIN_ORDER_LIMIT, min( self::MAX_ORDER_LIMIT, $order_limit ) );

		$lines = $this->fetch_customer_lines( $customer_id, $order_limit );

		// Bucket lines by product. Each product carries a set of distinct
		// ordered-on date strings (YYYY-MM-DD) so two line items of the
		// same SKU on one PO don't count as two separate "reorders."
		$by_product = array();
		foreach ( $lines as $line ) {
			$pid = (int) $line['product_id'];
			if ( $pid <= 0 ) {
				continue;
			}
			if ( ! isset( $by_product[ $pid ] ) ) {
				$by_product[ $pid ] = array(
					'dates' => array(),
				);
			}
			$by_product[ $pid ]['dates'][ $line['ordered_at_date'] ] = true;
		}

		$now            = time();
		$predictions    = array();
		$distinct_dates = array();

		foreach ( $by_product as $product_id => $info ) {
			$distinct_dates += $info['dates'];

			if ( $product_id_filter !== null && $product_id !== $product_id_filter ) {
				continue;
			}

			$dates = array_keys( $info['dates'] );
			sort( $dates ); // ISO date strings sort lexically == chronologically.
			$total_orders = count( $dates );
			if ( $total_orders < 2 ) {
				continue;
			}

			// Convert to UNIX timestamps once for interval math.
			$timestamps = array();
			foreach ( $dates as $d ) {
				$ts = strtotime( $d . ' 00:00:00 UTC' );
				if ( $ts !== false ) {
					$timestamps[] = $ts;
				}
			}
			if ( count( $timestamps ) < 2 ) {
				continue;
			}

			$intervals = array();
			$n_stamps  = count( $timestamps );
			for ( $i = 1; $i < $n_stamps; $i++ ) {
				$intervals[] = ( $timestamps[ $i ] - $timestamps[ $i - 1 ] ) / 86400.0;
			}
			$mean_interval_days = array_sum( $intervals ) / count( $intervals );

			$variance = 0.0;
			foreach ( $intervals as $v ) {
				$variance += ( $v - $mean_interval_days ) ** 2;
			}
			$variance  /= count( $intervals );
			$stdev_days = sqrt( $variance );

			$last_ordered_ts   = end( $timestamps );
			$predicted_next_ts = (int) round( $last_ordered_ts + $mean_interval_days * 86400.0 );
			$days_until        = (int) round( ( $predicted_next_ts - $now ) / 86400.0 );

			// Coefficient of variation. Low CV (<0.3) is very regular,
			// CV > 1 is too noisy to call a "schedule."
			$cv = $mean_interval_days > 0 ? $stdev_days / $mean_interval_days : 99.0;

			if ( $cv > 1.0 ) {
				$confidence = max( 0.0, 0.3 - $cv * 0.1 );
				$status     = 'not_predictable';
			} else {
				$confidence = min( 1.0, max( 0.5, 1.0 - $cv ) );
				if ( $days_until < 0 ) {
					$status = 'overdue';
				} elseif ( $days_until <= max( 7, (int) round( $mean_interval_days * 0.1 ) ) ) {
					$status = 'due_soon';
				} else {
					$status = 'on_track';
				}
			}

			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
			$sku     = null;
			$title   = null;
			if ( $product ) {
				$sku_val   = (string) $product->get_sku();
				$sku       = $sku_val === '' ? null : $sku_val;
				$title_val = (string) $product->get_name();
				$title     = $title_val === '' ? null : $title_val;
			}

			$predictions[] = array(
				'productId'          => $product_id,
				'sku'                => $sku,
				'title'              => $title,
				'totalOrders'        => $total_orders,
				'lastOrderedAt'      => gmdate( 'Y-m-d\TH:i:s\Z', $last_ordered_ts ),
				'meanIntervalDays'   => (float) round( $mean_interval_days, 1 ),
				'stdevDays'          => (float) round( $stdev_days, 1 ),
				'predictedNextAt'    => gmdate( 'Y-m-d\TH:i:s\Z', $predicted_next_ts ),
				'daysUntilPredicted' => $days_until,
				'confidence'         => (float) round( $confidence, 2 ),
				'status'             => $status,
			);
		}

		// Most-actionable-first sort: overdue, due_soon, on_track,
		// not_predictable; within status sort by confidence desc.
		$status_order = array(
			'overdue'         => 0,
			'due_soon'        => 1,
			'on_track'        => 2,
			'not_predictable' => 3,
		);
		usort(
			$predictions,
			static function ( array $a, array $b ) use ( $status_order ): int {
				$so = $status_order[ $a['status'] ] <=> $status_order[ $b['status'] ];
				if ( $so !== 0 ) {
					return $so;
				}
				return $b['confidence'] <=> $a['confidence'];
			}
		);

		return array(
			'customerId'   => $customer_id,
			'totalOrders'  => count( $distinct_dates ),
			'windowOrders' => count( $lines ),
			'predictions'  => $predictions,
		);
	}

	/**
	 * Fetch the line items for a customer's most-recent N orders.
	 *
	 * Returns one row per (order, line) keyed by order date so the
	 * predictor can bucket per product without re-querying.
	 *
	 * Reads `wc_order_product_lookup` (the WC analytics table present
	 * on both HPOS and legacy installs) and joins to the orders table
	 * for status + customer + date filtering. The HPOS table is tried
	 * first, the legacy posts table is the fallback.
	 *
	 * @return array<int, array{order_id:int, product_id:int, ordered_at_date:string}>
	 */
	private function fetch_customer_lines( int $customer_id, int $order_limit ): array {
		$prefix       = $this->wpdb->prefix;
		$lookup_table = "{$prefix}wc_order_product_lookup";

		if ( ! $this->table_exists( $lookup_table ) ) {
			return array();
		}

		$orders_table_hpos = "{$prefix}wc_orders";
		$has_hpos          = $this->table_exists( $orders_table_hpos );

		$statuses    = self::COMPLETED_STATUSES;
		$status_in   = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$statuses_wp = array_map( static fn ( string $s ) => 'wc-' . $s, $statuses );

		// We pull "most recent N orders for customer" by first finding
		// the order IDs, then joining to the lookup table for the line
		// items. This keeps the lookup join small and avoids LIMIT
		// pushing rows out of a join in unpredictable ways.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $has_hpos ) {
			$order_ids_sql = "SELECT id, date_created_gmt
				FROM {$orders_table_hpos}
				WHERE customer_id = %d
				  AND status IN ({$status_in})
				ORDER BY date_created_gmt DESC
				LIMIT %d";
			$args          = array_merge( array( $customer_id ), $statuses, array( $order_limit ) );
			$rows          = $this->wpdb->get_results(
				$this->wpdb->prepare( $order_ids_sql, ...$args ),
				ARRAY_A
			);
		} else {
			// Legacy CPT path: customer is in wp_postmeta under _customer_user.
			$order_ids_sql = "SELECT p.ID AS id, p.post_date_gmt AS date_created_gmt
				FROM {$this->wpdb->posts} p
				INNER JOIN {$this->wpdb->postmeta} pm
					ON pm.post_id = p.ID
					AND pm.meta_key = '_customer_user'
					AND pm.meta_value = %s
				WHERE p.post_type = 'shop_order'
				  AND p.post_status IN ({$status_in})
				ORDER BY p.post_date_gmt DESC
				LIMIT %d";
			$args          = array_merge( array( (string) $customer_id ), $statuses_wp, array( $order_limit ) );
			$rows          = $this->wpdb->get_results(
				$this->wpdb->prepare( $order_ids_sql, ...$args ),
				ARRAY_A
			);
		}
		// phpcs:enable

		if ( ! is_array( $rows ) || $rows === array() ) {
			return array();
		}

		$order_dates = array();
		$order_ids   = array();
		foreach ( $rows as $row ) {
			$oid = (int) $row['id'];
			if ( $oid <= 0 ) {
				continue;
			}
			$order_ids[]         = $oid;
			$order_dates[ $oid ] = (string) $row['date_created_gmt'];
		}
		if ( $order_ids === array() ) {
			return array();
		}

		// Fetch line items for the selected order set. IN-list with %d
		// placeholders, sized to the actual order count.
		$placeholders = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$lookup_sql = "SELECT order_id, product_id
			FROM {$lookup_table}
			WHERE order_id IN ({$placeholders})";
		$lookup     = $this->wpdb->get_results(
			$this->wpdb->prepare( $lookup_sql, ...$order_ids ),
			ARRAY_A
		);
		// phpcs:enable

		if ( ! is_array( $lookup ) ) {
			return array();
		}

		$out = array();
		foreach ( $lookup as $line ) {
			$oid = (int) $line['order_id'];
			$pid = (int) $line['product_id'];
			if ( $oid <= 0 || $pid <= 0 ) {
				continue;
			}
			$raw_date = $order_dates[ $oid ] ?? '';
			// First 10 chars of a MySQL DATETIME is YYYY-MM-DD; safe
			// since WC always populates date_created_gmt in that format.
			$date = $raw_date !== '' ? substr( $raw_date, 0, 10 ) : '';
			if ( $date === '' ) {
				continue;
			}
			$out[] = array(
				'order_id'        => $oid,
				'product_id'      => $pid,
				'ordered_at_date' => $date,
			);
		}
		return $out;
	}

	/**
	 * SHOW TABLES LIKE %s with one-hour object-cache memoization.
	 * Matches the pattern used by OrderExtractor so a single mining
	 * + prediction pass doesn't double-query the schema.
	 */
	private function table_exists( string $table ): bool {
		$cache_group = 'mbawoo';
		$cache_key   = 'table_exists:' . $table;
		$cached      = wp_cache_get( $cache_key, $cache_group );
		if ( $cached === '1' || $cached === '0' ) {
			return $cached === '1';
		}
		$found  = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$this->wpdb->esc_like( $table )
			)
		);
		$exists = ! ( $found === null || $found === '' );
		wp_cache_set( $cache_key, $exists ? '1' : '0', $cache_group, HOUR_IN_SECONDS );
		return $exists;
	}
}
