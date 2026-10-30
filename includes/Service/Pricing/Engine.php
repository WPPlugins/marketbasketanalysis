<?php
/**
 * High-level Pricing Engine facade (Tier C: Pricing Intelligence).
 *
 * Glues Elasticity + Optimization + CompetitorMonitor together behind
 * a single analyze_shop() entry point. The weekly-plan generator + the
 * admin Pricing Intelligence dashboard both call this.
 *
 * analyze_shop():
 *   1. Pull the top-N products by recent revenue from wc_orders.
 *   2. For each product:
 *        a. Elasticity::from_observations() over daily (price, units)
 *           pairs.
 *        b. Optimization::compute() given the elasticity output + the
 *           recent daily-units baseline.
 *        c. CompetitorMonitor::get_delta() for competitor context.
 *   3. Persist the per-product analysis into wp_mbawoo_reports_pricing_analysis
 *      (one-row-per-product upsert; admin dashboard reads from this
 *      table).
 *   4. Return the ranked analysis list.
 *
 * The catalog loader is injected so tests can swap in a synthetic
 * fixture. The default loader pulls from `wc_orders` + `wc_order_items`.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Pricing;

defined( 'ABSPATH' ) || exit;

final class Engine {

	public const DEFAULT_TOP_N                 = 20;
	public const MIN_COMPETITOR_DELTA_FRACTION = 0.03;

	/** @var callable(int):array<int, array<string,mixed>> */
	private $catalog_loader;

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly CompetitorMonitor $competitor,
		?callable $catalog_loader = null
	) {
		$this->catalog_loader = $catalog_loader ?? array( $this, 'default_catalog_loader' );
	}

	/**
	 * Engine wiring hook for tests + custom catalog loaders.
	 *
	 * @param callable(int):array<int, array<string,mixed>> $loader
	 */
	public function set_catalog_loader( callable $loader ): void {
		$this->catalog_loader = $loader;
	}

	/**
	 * Analyze the top-N products and persist the analysis rows.
	 *
	 * @return array{generated_at:string, products:array<int, array<string,mixed>>}
	 */
	public function analyze_shop( int $top_n = self::DEFAULT_TOP_N ): array {
		$snapshots = ( $this->catalog_loader )( $top_n );
		if ( ! is_array( $snapshots ) ) {
			$snapshots = array();
		}

		$products = array();
		foreach ( $snapshots as $snap ) {
			if ( ! is_array( $snap ) || ! isset( $snap['productId'] ) ) {
				continue;
			}
			$product_id    = (string) $snap['productId'];
			$product_sku   = isset( $snap['productSku'] ) ? (string) $snap['productSku'] : '';
			$product_title = isset( $snap['productTitle'] ) ? (string) $snap['productTitle'] : '';
			$current_price = isset( $snap['currentPriceUsd'] ) ? (float) $snap['currentPriceUsd'] : 0.0;
			$recent_units  = isset( $snap['recentDailyUnits'] ) ? (float) $snap['recentDailyUnits'] : 0.0;
			$observations  = isset( $snap['observations'] ) && is_array( $snap['observations'] )
				? $snap['observations']
				: array();

			$elasticity = Elasticity::from_observations( $observations );
			$optimal    = Optimization::compute( $current_price, $recent_units, $elasticity );
			$delta      = $this->competitor->get_delta( $product_sku, $current_price );

			$expected_uplift = self::projected_uplift( $current_price, $recent_units, $optimal );
			$reason          = self::pick_reason( $current_price, $optimal, $delta );

			$row        = array(
				'productId'                => $product_id,
				'productSku'               => $product_sku,
				'productTitle'             => $product_title,
				'currentPriceUsd'          => $current_price,
				'optimal'                  => $optimal,
				'competitor'               => $delta,
				'expectedRevenueUpliftUsd' => $expected_uplift,
				'reason'                   => $reason,
			);
			$products[] = $row;
			$this->persist_row( $row );
		}

		usort(
			$products,
			static function ( $a, $b ) {
				return abs( $b['expectedRevenueUpliftUsd'] ) <=> abs( $a['expectedRevenueUpliftUsd'] );
			}
		);

		return array(
			'generated_at' => gmdate( 'Y-m-d H:i:s' ),
			'products'     => $products,
		);
	}

	/**
	 * High-confidence subset, for the weekly-plan generator.
	 *
	 * @param array<int, array<string,mixed>> $products
	 *
	 * @return array<int, array<string,mixed>>
	 */
	public static function high_confidence( array $products, float $min_confidence = 0.7 ): array {
		$out = array();
		foreach ( $products as $p ) {
			$conf = $p['optimal']['confidence'] ?? 0.0;
			if ( (float) $conf >= $min_confidence ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/**
	 * Default catalog loader. Pulls top-N products by line-item revenue
	 * over the last 90 days from the WC orders + order_items tables.
	 * Observation series are synthesized from order_items aggregated by
	 * day; this is a placeholder until a real historical price snapshot
	 * feed lands. Each product gets MIN_SAMPLE_SIZE observations max so
	 * the elasticity output stays "low confidence" until proper price
	 * history is wired.
	 *
	 * @return array<int, array<string,mixed>>
	 */
	private function default_catalog_loader( int $top_n ): array {
		$top_n          = max( 1, min( 200, $top_n ) );
		$orders         = $this->wpdb->prefix . 'wc_order_product_lookup';
		$products_table = $this->wpdb->prefix . 'posts';

		// Top-N by gross revenue in the last 90 days.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT l.product_id,
				        SUM(l.product_qty) AS units,
				        SUM(l.product_net_revenue) AS revenue
				 FROM {$orders} l
				 WHERE l.date_created >= %s
				 GROUP BY l.product_id
				 ORDER BY revenue DESC
				 LIMIT %d",
				gmdate( 'Y-m-d H:i:s', time() - 90 * 86400 ),
				$top_n
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $r ) {
			$product_id = (int) $r['product_id'];
			$post       = $this->wpdb->get_row(
				$this->wpdb->prepare(
					"SELECT p.post_title,
					        pm_sku.meta_value AS sku,
					        pm_price.meta_value AS price
					 FROM {$products_table} p
					 LEFT JOIN {$this->wpdb->prefix}postmeta pm_sku ON pm_sku.post_id = p.ID AND pm_sku.meta_key = '_sku'
					 LEFT JOIN {$this->wpdb->prefix}postmeta pm_price ON pm_price.post_id = p.ID AND pm_price.meta_key = '_price'
					 WHERE p.ID = %d",
					$product_id
				),
				ARRAY_A
			);
			if ( ! is_array( $post ) ) {
				continue;
			}
			$current_price = isset( $post['price'] ) ? (float) $post['price'] : 0.0;
			if ( $current_price <= 0 ) {
				continue;
			}
			$daily_units = max( 0.0, ( (float) $r['units'] ) / 90.0 );

			$out[] = array(
				'productId'        => (string) $product_id,
				'productSku'       => isset( $post['sku'] ) ? (string) $post['sku'] : '',
				'productTitle'     => isset( $post['post_title'] ) ? (string) $post['post_title'] : '',
				'currentPriceUsd'  => $current_price,
				'recentDailyUnits' => $daily_units,
				// Observations are empty until a real price-history feed
				// is wired; Elasticity::from_observations returns the
				// conservative default in that case.
				'observations'     => array(),
			);
		}
		return $out;
	}

	/**
	 * Upsert a single analysis row.
	 *
	 * @param array<string,mixed> $row
	 */
	private function persist_row( array $row ): void {
		$table             = $this->wpdb->prefix . 'mbawoo_reports_pricing_analysis';
		$delta             = $row['competitor'] ?? null;
		$competitor_median = is_array( $delta ) && isset( $delta['medianCompetitorPrice'] )
			? $delta['medianCompetitorPrice']
			: null;

		$optimal = $row['optimal'];

		$this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$table}
					(product_id, product_sku, current_price, suggested_price, confidence,
					 elasticity, direction, expected_lift, reason, competitor_median, updated_at)
				 VALUES (%s, %s, %f, %f, %f, %f, %s, %f, %s, %s, %s)
				 ON DUPLICATE KEY UPDATE
					product_sku       = VALUES(product_sku),
					current_price     = VALUES(current_price),
					suggested_price   = VALUES(suggested_price),
					confidence        = VALUES(confidence),
					elasticity        = VALUES(elasticity),
					direction         = VALUES(direction),
					expected_lift     = VALUES(expected_lift),
					reason            = VALUES(reason),
					competitor_median = VALUES(competitor_median),
					updated_at        = VALUES(updated_at)",
				(string) $row['productId'],
				(string) ( $row['productSku'] ?? '' ),
				(float) ( $row['currentPriceUsd'] ?? 0 ),
				(float) ( $optimal['optimalPrice'] ?? 0 ),
				(float) ( $optimal['confidence'] ?? 0 ),
				(float) ( $optimal['elasticity'] ?? 0 ),
				(string) ( $optimal['direction'] ?? 'hold' ),
				(float) ( $row['expectedRevenueUpliftUsd'] ?? 0 ),
				(string) ( $row['reason'] ?? 'elasticity' ),
				$competitor_median === null ? '' : (string) $competitor_median,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
	}

	/**
	 * @param array{optimalPrice:float, projectedRevenue30d:float, ...} $optimal
	 */
	private static function projected_uplift(
		float $current_price,
		float $recent_daily_units,
		array $optimal
	): float {
		$baseline  = $current_price * max( 0.0, $recent_daily_units ) * 30;
		$projected = isset( $optimal['projectedRevenue30d'] ) ? (float) $optimal['projectedRevenue30d'] : 0.0;
		return $projected - $baseline;
	}

	/**
	 * Pick a reason tag for the suggested action.
	 *
	 * @param array<string,mixed> $optimal
	 * @param array<string,mixed> $delta
	 */
	private static function pick_reason(
		float $current_price,
		array $optimal,
		array $delta
	): string {
		$median    = $delta['medianCompetitorPrice'] ?? null;
		$direction = (string) ( $optimal['direction'] ?? 'hold' );

		if ( $median !== null && $median > 0 ) {
			if ( $direction === 'lower' && $median < $current_price ) {
				return 'competitor_below';
			}
			if ( $direction === 'raise' && $median > $current_price ) {
				return 'competitor_above';
			}
		}
		return 'elasticity';
	}

	/**
	 * Read the cached pricing analysis rows (for the admin dashboard).
	 *
	 * @return array<int, array<string,mixed>>
	 */
	public function read_persisted_analysis( int $limit = 50 ): array {
		$limit = max( 1, min( 500, $limit ) );
		$table = $this->wpdb->prefix . 'mbawoo_reports_pricing_analysis';
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$table}
				 ORDER BY ABS(expected_lift) DESC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}
}
