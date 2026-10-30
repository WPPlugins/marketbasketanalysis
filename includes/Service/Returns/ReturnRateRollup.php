<?php
/**
 * Per-product return-rate rollup.
 *
 * Backs the Returns insights admin page (WooCommerce port of the Shopify
 * app.returns-insights route). Computes a per-product return-rate rollup
 * from the same signal the return-aware mining engine reads: the
 * wc_order_product_lookup analytics table records one row per
 * (order, product), and a refund posts a NEGATIVE product_qty, so a
 * product whose net quantity across an order is negative was returned in
 * that basket. No new tracking is introduced.
 *
 * recompute() upserts the rollup into wp_mbawoo_reports_product_return_stats;
 * top_returners() reads the ranked slice the page shows (only products
 * with at least MIN_SAMPLE orders, so a single return never dominates).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Returns;

defined( 'ABSPATH' ) || exit;

final class ReturnRateRollup {

	/**
	 * Minimum orders a product needs before it appears in the ranking,
	 * matching the Shopify MIN_SAMPLE_FOR_RETURNS. Prevents a single
	 * return on a 1-order product from reading as a 100% return rate.
	 */
	public const MIN_SAMPLE = 10;

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Recompute the rollup from the analytics table and replace the
	 * stored rows. Returns the number of product rows written, or 0 when
	 * the analytics table is absent (nothing to roll up).
	 */
	public function recompute(): int {
		$prefix = $this->wpdb->prefix;
		$lookup = "{$prefix}wc_order_product_lookup";
		if ( ! $this->lookup_table_exists( $lookup ) ) {
			return 0;
		}

		// Per (order, product) net quantity, then per product: orders it
		// appears in, and orders where the net went negative (a return).
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT product_id,
						COUNT(*) AS orders_count,
						SUM(CASE WHEN net_qty < 0 THEN 1 ELSE 0 END) AS returns_count
				 FROM (
					SELECT order_id, product_id, SUM(product_qty) AS net_qty
					FROM %i
					GROUP BY order_id, product_id
				 ) per_order
				 GROUP BY product_id',
				$lookup
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || $rows === array() ) {
			return 0;
		}

		$stats   = $prefix . 'mbawoo_reports_product_return_stats';
		$now     = gmdate( 'Y-m-d H:i:s' );
		$written = 0;
		foreach ( $rows as $row ) {
			$product_id = (int) $row['product_id'];
			if ( $product_id <= 0 ) {
				continue;
			}
			$orders  = max( 0, (int) $row['orders_count'] );
			$returns = max( 0, (int) $row['returns_count'] );
			$rate    = $orders > 0 ? max( 0.0, min( 1.0, $returns / $orders ) ) : 0.0;

			// Upsert: additive schema, one row per product.
			$this->wpdb->query(
				$this->wpdb->prepare(
					'INSERT INTO %i (product_id, returns_count, orders_count, return_rate, computed_at)
					 VALUES (%d, %d, %d, %f, %s)
					 ON DUPLICATE KEY UPDATE
						returns_count = VALUES(returns_count),
						orders_count = VALUES(orders_count),
						return_rate = VALUES(return_rate),
						computed_at = VALUES(computed_at)',
					$stats,
					$product_id,
					$returns,
					$orders,
					$rate,
					$now
				)
			);
			++$written;
		}
		return $written;
	}

	/**
	 * Top returners: products with at least MIN_SAMPLE orders, ranked by
	 * return rate (then order volume), newest rollup wins.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function top_returners( int $limit = 20 ): array {
		$limit = max( 1, min( 100, $limit ) );
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT product_id, returns_count, orders_count, return_rate
				 FROM %i WHERE orders_count >= %d
				 ORDER BY return_rate DESC, orders_count DESC LIMIT %d',
				$this->wpdb->prefix . 'mbawoo_reports_product_return_stats',
				self::MIN_SAMPLE,
				$limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/** Whether any rollup rows exist (drives the first-view auto-compute). */
	public function has_rows(): bool {
		$count = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i',
				$this->wpdb->prefix . 'mbawoo_reports_product_return_stats'
			)
		);
		return $count > 0;
	}

	/**
	 * Suggested action for a return rate (0..1), mirroring the Shopify
	 * suggestAction() cutoffs.
	 */
	public static function suggest_action( float $return_rate ): string {
		if ( $return_rate >= 0.4 ) {
			return __( 'Archive or revise listing', 'marketbasketanalysis' );
		}
		if ( $return_rate >= 0.2 ) {
			return __( 'Update size/fit copy', 'marketbasketanalysis' );
		}
		if ( $return_rate >= 0.1 ) {
			return __( 'Monitor', 'marketbasketanalysis' );
		}
		return __( 'OK', 'marketbasketanalysis' );
	}

	private function lookup_table_exists( string $table ): bool {
		$found = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->wpdb->esc_like( $table ) )
		);
		return ! ( $found === null || $found === '' );
	}
}
