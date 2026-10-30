<?php
/**
 * Repository for the wp_mbawoo_reports_attributed_order table.
 *
 * One row per WooCommerce order MarketBasketAnalysis credited to an
 * activated recommendation. Written by Service\Reporting\AttributionCapture
 * and read by Service\Reporting\ValueReport + ReportBuilder.
 *
 * The single write path, insert_if_absent(), is idempotent against the
 * UNIQUE order_id index: a replayed status transition resolves to a
 * no-op rather than a second row. This is the WooCommerce equivalent of
 * the BigCommerce db.attributedOrder.create() guarded by the
 * (storeHash, bcOrderId) unique index.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Repository;

defined( 'ABSPATH' ) || exit;

final class AttributedOrderRepository {

	/** The order applied a coupon this app created from a bundle opportunity. */
	public const TYPE_BUNDLE_PROMOTION = 'bundle_promotion';

	/** The order contained both sides of an active recommended pair. */
	public const TYPE_RECOMMENDED_PAIR = 'recommended_pair';

	public function __construct( private readonly \wpdb $wpdb ) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_reports_attributed_order';
	}

	/**
	 * Coerce an arbitrary string to one of the two valid attribution
	 * types, defaulting to recommended_pair (the weaker claim) so a bad
	 * caller can never write an out-of-vocabulary type.
	 */
	public static function normalize_type( string $type ): string {
		return $type === self::TYPE_BUNDLE_PROMOTION
			? self::TYPE_BUNDLE_PROMOTION
			: self::TYPE_RECOMMENDED_PAIR;
	}

	/**
	 * Insert one attribution row, skipping silently when a row already
	 * exists for the order. Idempotent: the UNIQUE order_id index is the
	 * backstop, and we INSERT IGNORE so a concurrent capture (or a
	 * status-transition replay) never errors or double-counts.
	 *
	 * Returns true only when a NEW row was written (so the caller can
	 * distinguish "created" from "duplicate"). bundle_product_ids is a
	 * JSON int[] of the products that triggered the match; it carries no
	 * customer data.
	 *
	 * @param int[] $bundle_product_ids
	 */
	public function insert_if_absent(
		int $order_id,
		int $opportunity_id,
		string $attribution_type,
		float $revenue,
		string $currency,
		array $bundle_product_ids
	): bool {
		if ( $order_id <= 0 ) {
			return false;
		}

		$ids      = array_values( array_unique( array_map( 'intval', $bundle_product_ids ) ) );
		$currency = strtoupper( substr( trim( $currency ), 0, 3 ) );
		if ( $currency === '' ) {
			$currency = 'USD';
		}

		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT IGNORE INTO {$this->table()}
					( order_id, opportunity_id, attribution_type, revenue, currency, bundle_product_ids )
					VALUES ( %d, %d, %s, %f, %s, %s )",
				$order_id,
				max( 0, $opportunity_id ),
				self::normalize_type( $attribution_type ),
				$revenue,
				$currency,
				(string) wp_json_encode( $ids )
			)
		);

		// INSERT IGNORE reports 1 affected row on insert, 0 when the
		// UNIQUE order_id collided (the idempotent duplicate case).
		return is_int( $result ) && $result > 0;
	}

	/** True when the order already has an attribution row. */
	public function exists_for_order( int $order_id ): bool {
		if ( $order_id <= 0 ) {
			return false;
		}
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table()} WHERE order_id = %d",
				$order_id
			)
		);
		return (int) $count > 0;
	}

	/**
	 * The FIRST order MarketBasketAnalysis ever credited, oldest first, for
	 * the onboarding value loop's "first attributed order" proof (aha #4):
	 * the moment a live bundle / recommendation earns its first credited
	 * order, the review step surfaces it as live proof of value.
	 *
	 * This is an ADDITIVE read only: a plain SELECT over the existing
	 * attributed-order table (no new column, no schema change). Mirrors the
	 * BC db.attributedOrder.findFirst({ orderBy: { createdAt: "asc" } }) the
	 * onboarding loader runs. Returns null when no order has been attributed
	 * yet.
	 *
	 * @return array{revenue:float, currency:string, order_id:int, created_at:string}|null
	 */
	public function earliest_in_window(): ?array {
		$row = $this->wpdb->get_row(
			"SELECT order_id, revenue, currency, created_at
			 FROM {$this->table()}
			 ORDER BY created_at ASC, id ASC
			 LIMIT 1",
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		$currency = strtoupper( substr( trim( (string) $row['currency'] ), 0, 3 ) );
		return array(
			'revenue'    => (float) $row['revenue'],
			'currency'   => $currency === '' ? 'USD' : $currency,
			'order_id'   => (int) $row['order_id'],
			'created_at' => (string) $row['created_at'],
		);
	}

	/**
	 * Count + summed revenue of attributed orders in [since, until).
	 * Timestamps are UTC MySQL datetimes ('Y-m-d H:i:s').
	 *
	 * @return array{orders:int, revenue:float}
	 */
	public function aggregate_window( string $since, string $until ): array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT COUNT(*) AS orders, COALESCE( SUM( revenue ), 0 ) AS revenue
				 FROM {$this->table()}
				 WHERE created_at >= %s AND created_at < %s",
				$since,
				$until
			),
			ARRAY_A
		);
		return array(
			'orders'  => is_array( $row ) ? (int) $row['orders'] : 0,
			'revenue' => is_array( $row ) ? (float) $row['revenue'] : 0.0,
		);
	}

	/**
	 * Count of attributed orders of one type in [since, until).
	 */
	public function count_window_by_type( string $attribution_type, string $since, string $until ): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table()}
				 WHERE attribution_type = %s
				   AND created_at >= %s AND created_at < %s",
				self::normalize_type( $attribution_type ),
				$since,
				$until
			)
		);
	}

	/**
	 * Count + summed revenue for one type in [since, until). Used by the
	 * bundle-pipeline report's bundle-attributed funnel stage.
	 *
	 * @return array{orders:int, revenue:float}
	 */
	public function aggregate_window_by_type( string $attribution_type, string $since, string $until ): array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT COUNT(*) AS orders, COALESCE( SUM( revenue ), 0 ) AS revenue
				 FROM {$this->table()}
				 WHERE attribution_type = %s
				   AND created_at >= %s AND created_at < %s",
				self::normalize_type( $attribution_type ),
				$since,
				$until
			),
			ARRAY_A
		);
		return array(
			'orders'  => is_array( $row ) ? (int) $row['orders'] : 0,
			'revenue' => is_array( $row ) ? (float) $row['revenue'] : 0.0,
		);
	}

	/**
	 * Most-recent attributed orders in the window, newest first, for the
	 * report's proof list.
	 *
	 * @return array<int, array{id:int, order_id:int, opportunity_id:int, attribution_type:string, revenue:float, currency:string, created_at:string}>
	 */
	public function recent_in_window( string $since, string $until, int $limit ): array {
		$limit = max( 1, min( 200, $limit ) );
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, order_id, opportunity_id, attribution_type, revenue, currency, created_at
				 FROM {$this->table()}
				 WHERE created_at >= %s AND created_at < %s
				 ORDER BY created_at DESC, id DESC
				 LIMIT %d",
				$since,
				$until,
				$limit
			),
			ARRAY_A
		);
		return $this->map_rows( $rows );
	}

	/**
	 * Per-opportunity attributed orders + revenue in the window, keyed by
	 * opportunity_id, for a set of opportunities. Powers the top-bundles
	 * table in the executive summary (the BC resolveTopBundles join).
	 *
	 * @param int[] $opportunity_ids
	 * @return array<int, array{orders:int, revenue:float}>
	 */
	public function performance_by_opportunity( array $opportunity_ids, string $since, string $until ): array {
		$ids = array();
		foreach ( $opportunity_ids as $id ) {
			$int = (int) $id;
			if ( $int > 0 ) {
				$ids[ $int ] = $int;
			}
		}
		$ids = array_values( $ids );
		if ( $ids === array() ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = "SELECT opportunity_id, COUNT(*) AS orders, COALESCE( SUM( revenue ), 0 ) AS revenue
				FROM {$this->table()}
				WHERE opportunity_id IN ({$placeholders})
				  AND created_at >= %s AND created_at < %s
				GROUP BY opportunity_id";
		$args         = array_merge( $ids, array( $since, $until ) );
		$rows         = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $args ), ARRAY_A );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['opportunity_id'] ] = array(
				'orders'  => (int) $row['orders'],
				'revenue' => (float) $row['revenue'],
			);
		}
		return $out;
	}

	/**
	 * The predominant currency across the window's attributed orders, so
	 * the reports can render one currency symbol without a per-currency
	 * group-by. Defaults to the store currency (or USD) when the window
	 * is empty. Mirrors the BC pickCurrency heuristic.
	 */
	public function predominant_currency( string $since, string $until, string $fallback = 'USD' ): string {
		$value = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT currency FROM {$this->table()}
				 WHERE created_at >= %s AND created_at < %s
				 GROUP BY currency
				 ORDER BY COUNT(*) DESC
				 LIMIT 1",
				$since,
				$until
			)
		);
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( $value === '' ) {
			$fallback = strtoupper( substr( trim( $fallback ), 0, 3 ) );
			return $fallback === '' ? 'USD' : $fallback;
		}
		return strtoupper( substr( $value, 0, 3 ) );
	}

	/**
	 * Rows for a CSV export of the attributed orders in the window
	 * (capped). Same row shape recent_in_window returns.
	 *
	 * @return array<int, array{id:int, order_id:int, opportunity_id:int, attribution_type:string, revenue:float, currency:string, created_at:string}>
	 */
	public function export_window( string $since, string $until, int $limit ): array {
		return $this->recent_in_window( $since, $until, $limit );
	}

	/**
	 * @param array<int, array<string, mixed>>|null $rows
	 * @return array<int, array{id:int, order_id:int, opportunity_id:int, attribution_type:string, revenue:float, currency:string, created_at:string}>
	 */
	private function map_rows( $rows ): array {
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'               => (int) $row['id'],
				'order_id'         => (int) $row['order_id'],
				'opportunity_id'   => (int) $row['opportunity_id'],
				'attribution_type' => self::normalize_type( (string) $row['attribution_type'] ),
				'revenue'          => (float) $row['revenue'],
				'currency'         => (string) $row['currency'],
				'created_at'       => (string) $row['created_at'],
			);
		}
		return $out;
	}
}
