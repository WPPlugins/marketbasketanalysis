<?php
/**
 * Bundle performance aggregation service (WooCommerce).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Performance;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Cost\CostResolver;
use MarketBasketAnalysis\WooCommerce\Repository\AttributedOrderRepository;
use MarketBasketAnalysis\WooCommerce\Repository\BundleProposalRepository;
use MarketBasketAnalysis\WooCommerce\Service\Mining\BundleProposalService;
use MarketBasketAnalysis\WooCommerce\Service\Reporting\ReportBuilder;

/**
 * Powers the MBA: Bundle Performance dashboard: "how is each bundle I
 * pushed actually doing?". For every PUSHED bundle (a bundle proposal the
 * merchant approved to the enabled or draft state, the WooCommerce analog
 * of the BigCommerce OpportunityPromotion / BundleCreated signals) this
 * aggregates a per-bundle performance row from grounded MBA data:
 *
 *   - orders          : mbawoo_reports_attributed_order rows credited to the
 *                       bundle's opportunity in the window.
 *   - units           : units of the bundle's products inside the orders
 *                       attributed to the bundle in the window
 *                       (wp_wc_order_product_lookup joined to the
 *                       attributed-order table). Zero whenever orders is.
 *   - revenue         : sum of attributed-order revenue in the window
 *                       (store currency units, not cents).
 *   - last_sold       : newest attributed-order created_at for the bundle.
 *   - estimated_profit: attributed revenue times a margin. When every
 *                       product in the bundle has a cost on file
 *                       (Cost\CostResolver: WooCommerce Cost of Goods Sold,
 *                       then the configured cost meta key) the margin is
 *                       real (price less cost) and profit_basis is "cost".
 *                       Otherwise it falls back to the proposal's scored
 *                       profit/revenue lift, a partial cost margin, then a
 *                       default margin, and profit_basis is "estimate" so
 *                       the screens label the figure as an estimate.
 *   - attach_rate     : attributed bundle orders / completed store orders
 *                       that contained the bundle's anchor product (the
 *                       share of anchor sales that pulled the whole bundle).
 *   - conversion_proxy: attributed orders / every unit of the bundle's
 *                       products the store sold in the window (a grounded
 *                       stand-in for true impression-level conversion, which
 *                       the plugin does not log per bundle).
 *   - trend_percent   : current-window revenue vs the immediately prior
 *                       window of equal length, as a signed percent.
 *
 * Product names resolve through the WooCommerce catalog
 * (ReportBuilder::product_name). The currency is the predominant code across
 * the store's recent attributed orders, matching the value report's
 * approach.
 *
 * Best-effort and null-safe: every read degrades missing data to a zero or
 * null rather than throwing, and a store with no pushed bundles returns an
 * empty list with a zeroed summary.
 *
 * WooCommerce port of
 * packages/bigcommerce/app/services/performance/bundlePerformance.server.ts.
 * The BC tenant scoping (storeHash) is dropped for the single-store install;
 * the BC ProductPriceUnitsDaily units source is replaced by the native
 * wp_wc_order_product_lookup analytics table, and the BC store-wide order
 * count attach denominator is sharpened to a per-anchor order count drawn
 * from the same lookup table.
 *
 */
final class BundlePerformance {

	public const DEFAULT_WINDOW_DAYS = 30;

	/**
	 * Fallback gross-margin proxy as a fraction (0..1), used when neither
	 * the proposal's scored lift nor the catalog cost data yields a usable
	 * ratio. Mirrors the BigCommerce DEFAULT_MARGIN_PERCENT of 40%.
	 */
	public const DEFAULT_MARGIN_FRACTION = 0.40;

	/**
	 * How a bundle's profit figure was reached. BASIS_COST: every product in
	 * the bundle has a cost on file (WooCommerce Cost of Goods Sold, or the
	 * configured cost meta key), so the figure is attributed revenue less
	 * cost. BASIS_ESTIMATE: at least one product has no cost, so the figure
	 * rests on an assumed margin and the screens label it an estimate.
	 */
	public const BASIS_COST     = 'cost';
	public const BASIS_ESTIMATE = 'estimate';

	/** The completed order statuses that count toward the attach denominator. */
	private const COMPLETED_STATUSES = array( 'completed', 'processing', 'on-hold' );

	private const TABLE_EXISTS_CACHE_GROUP = 'mbawoo';
	private const TABLE_EXISTS_TTL_SECONDS = HOUR_IN_SECONDS;

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly BundleProposalRepository $proposals,
		private readonly AttributedOrderRepository $attributed,
		private readonly CostResolver $cost_resolver
	) {}

	/**
	 * Production wiring factory: builds the service from the live wpdb,
	 * matching the other reporting services' constructor shape.
	 */
	public static function from_wpdb( \wpdb $wpdb ): self {
		return new self(
			$wpdb,
			new BundleProposalRepository( $wpdb ),
			new AttributedOrderRepository( $wpdb ),
			new CostResolver( $wpdb )
		);
	}

	/**
	 * Resolve the default trailing window as a [since, until) pair of UTC
	 * MySQL datetimes, ending at $now (defaults to the current UTC time).
	 *
	 * @return array{since:string, until:string, days:int}
	 */
	public static function default_window( ?int $now_ts = null, int $days = self::DEFAULT_WINDOW_DAYS ): array {
		$now_ts = $now_ts ?? time();
		$days   = max( 1, $days );
		return array(
			'since' => gmdate( 'Y-m-d H:i:s', $now_ts - ( $days * DAY_IN_SECONDS ) ),
			'until' => gmdate( 'Y-m-d H:i:s', $now_ts ),
			'days'  => $days,
		);
	}

	/**
	 * The immediately prior window of equal length, for the trend baseline.
	 *
	 * @param array{since:string, until:string, days:int} $window
	 * @return array{since:string, until:string, days:int}
	 */
	public static function prior_window( array $window ): array {
		$days = max( 1, (int) $window['days'] );
		$span = $days * DAY_IN_SECONDS;
		$end  = strtotime( $window['since'] . ' UTC' );
		if ( $end === false ) {
			$end = time() - $span;
		}
		return array(
			'since' => gmdate( 'Y-m-d H:i:s', $end - $span ),
			'until' => gmdate( 'Y-m-d H:i:s', $end ),
			'days'  => $days,
		);
	}

	/**
	 * Compute the full bundle-performance report for a window.
	 *
	 * @param array{since:string, until:string, days:int} $window
	 * @return array{
	 *   window: array{since:string, until:string, days:int},
	 *   currency: string,
	 *   summary: array{
	 *     bundles_live:int,
	 *     total_revenue:float,
	 *     total_profit:float,
	 *     profit_is_estimate:bool,
	 *     average_attach_rate:?float,
	 *     top_performer: array{opportunity_id:int, name:string, revenue:float}|null
	 *   },
	 *   bundles: array<int, array{
	 *     proposal_id:int,
	 *     opportunity_id:int,
	 *     name:string,
	 *     product_ids:int[],
	 *     status:string,
	 *     orders:int,
	 *     units:int,
	 *     revenue:float,
	 *     estimated_profit:float,
	 *     profit_basis:string,
	 *     last_sold:?string,
	 *     attach_rate:?float,
	 *     conversion_proxy:?float,
	 *     trend_percent:?float
	 *   }>
	 * }
	 */
	public function compute( array $window ): array {
		$prior    = self::prior_window( $window );
		$currency = $this->attributed->predominant_currency(
			$window['since'],
			$window['until'],
			$this->store_currency()
		);

		$pushed = $this->load_pushed_bundles();
		if ( $pushed === array() ) {
			return array(
				'window'   => $window,
				'currency' => $currency,
				'summary'  => array(
					'bundles_live'        => 0,
					'total_revenue'       => 0.0,
					'total_profit'        => 0.0,
					'profit_is_estimate'  => false,
					'average_attach_rate' => null,
					'top_performer'       => null,
				),
				'bundles'  => array(),
			);
		}

		// One store-wide completed-order count for the window. Reused as the
		// fallback attach denominator when a bundle has no resolvable anchor.
		$store_order_count = $this->store_completed_order_count( $window['since'], $window['until'] );

		$rows = array();
		foreach ( $pushed as $bundle ) {
			$rows[] = $this->compute_row( $bundle, $window, $prior, $store_order_count );
		}

		// Lead with the bundles actually making money: revenue, then orders.
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				if ( $a['revenue'] !== $b['revenue'] ) {
					return $b['revenue'] <=> $a['revenue'];
				}
				return $b['orders'] <=> $a['orders'];
			}
		);

		return array(
			'window'   => $window,
			'currency' => $currency,
			'summary'  => $this->build_summary( $rows ),
			'bundles'  => $rows,
		);
	}

	/**
	 * Load the bundles the merchant has pushed: bundle proposals in the
	 * enabled or draft state (the bundle action has been wired). Returns one
	 * normalized entry per proposal with its product ids decoded.
	 *
	 * @return array<int, array{proposal_id:int, opportunity_id:int, name:string, description:string, product_ids:int[], status:string, est_profit_lift:?float, est_revenue_lift:?float}>
	 */
	private function load_pushed_bundles(): array {
		$live_states = array(
			BundleProposalService::STATUS_ENABLED,
			BundleProposalService::STATUS_DRAFT,
		);

		$out = array();
		foreach ( $this->proposals->list_recent( 500 ) as $proposal ) {
			$status = BundleProposalService::resolve_status( (string) ( $proposal['status'] ?? '' ) );
			if ( ! in_array( $status, $live_states, true ) ) {
				continue;
			}

			$product_ids = $this->decode_product_ids( (string) ( $proposal['product_ids'] ?? '' ) );
			$name        = trim( (string) ( $proposal['proposed_name'] ?? '' ) );
			if ( $name === '' ) {
				$name = $this->name_from_products( $product_ids );
			}
			// B7: the merchant-edited description goes live with the bundle, so
			// carry it onto the pushed-bundle record (empty when none was saved).
			$description = trim( (string) ( $proposal['proposed_description'] ?? '' ) );

			$out[] = array(
				'proposal_id'      => (int) $proposal['id'],
				'opportunity_id'   => $proposal['opportunity_id'] === null ? 0 : (int) $proposal['opportunity_id'],
				'name'             => $name,
				'description'      => $description,
				'product_ids'      => $product_ids,
				'status'           => $status,
				'est_profit_lift'  => $proposal['est_profit_lift'] === null ? null : (float) $proposal['est_profit_lift'],
				'est_revenue_lift' => $proposal['est_revenue_lift'] === null ? null : (float) $proposal['est_revenue_lift'],
			);
		}
		return $out;
	}

	/**
	 * Compute every metric for a single pushed bundle.
	 *
	 * @param array{proposal_id:int, opportunity_id:int, name:string, description?:string, product_ids:int[], status:string, est_profit_lift:?float, est_revenue_lift:?float} $bundle
	 * @param array{since:string, until:string, days:int}                                                                                              $window
	 * @param array{since:string, until:string, days:int}                                                                                              $prior
	 * @return array{proposal_id:int, opportunity_id:int, name:string, product_ids:int[], status:string, orders:int, units:int, revenue:float, estimated_profit:float, profit_basis:string, last_sold:?string, attach_rate:?float, conversion_proxy:?float, trend_percent:?float}
	 */
	private function compute_row( array $bundle, array $window, array $prior, int $store_order_count ): array {
		$opportunity_id = $bundle['opportunity_id'];

		// Attributed orders + revenue for the current and prior windows. A
		// bundle whose opportunity was wiped (opportunity_id 0) never matches
		// an attributed-order row, so it degrades cleanly to zeros.
		$current    = $opportunity_id > 0
			? $this->attributed->performance_by_opportunity( array( $opportunity_id ), $window['since'], $window['until'] )
			: array();
		$prior_perf = $opportunity_id > 0
			? $this->attributed->performance_by_opportunity( array( $opportunity_id ), $prior['since'], $prior['until'] )
			: array();

		$orders        = isset( $current[ $opportunity_id ] ) ? (int) $current[ $opportunity_id ]['orders'] : 0;
		$revenue       = isset( $current[ $opportunity_id ] ) ? (float) $current[ $opportunity_id ]['revenue'] : 0.0;
		$prior_revenue = isset( $prior_perf[ $opportunity_id ] ) ? (float) $prior_perf[ $opportunity_id ]['revenue'] : 0.0;

		// Two unit counts, kept apart on purpose. `units` is what the
		// Results table shows: units of the bundle's products inside the
		// orders attributed to it, so it can never be above zero while
		// Orders is zero. `store_units` is every unit of those products the
		// store sold in the window, attributed or not; it is only the
		// denominator of the conversion proxy below.
		$units       = $orders > 0
			? $this->attributed_units( $opportunity_id, $bundle['product_ids'], $window['since'], $window['until'] )
			: 0;
		$store_units = $this->units_sold( $bundle['product_ids'], $window['since'], $window['until'] );
		$anchor_ord  = $this->anchor_order_count( $bundle['product_ids'], $window['since'], $window['until'] );

		// Profit: attributed revenue times the resolved margin. The basis
		// says whether that margin comes from real cost or an assumption.
		$resolved         = $this->resolve_profit_ratio( $bundle );
		$estimated_profit = $revenue * $resolved['ratio'];

		// Attach rate: bundle orders / store orders that contained the
		// anchor. Prefer the per-anchor count; fall back to the store-wide
		// completed-order count. Null (rendered as a dash) when neither
		// denominator is known, so the UI never shows a misleading 0%.
		$denominator = $anchor_ord > 0 ? $anchor_ord : $store_order_count;
		$attach_rate = $denominator > 0 ? min( 1.0, $orders / $denominator ) : null;

		// Conversion proxy: attributed orders / store-wide units sold. Null
		// when no units sold (avoids a divide-by-zero that would read as 0%).
		$conversion_proxy = $store_units > 0 ? min( 1.0, $orders / $store_units ) : null;

		// Trend vs prior period. Null when the prior window had no revenue to
		// compare against (a brand-new bundle has no baseline).
		$trend_percent = $prior_revenue > 0.0
			? ( ( $revenue - $prior_revenue ) / $prior_revenue ) * 100.0
			: null;

		return array(
			'proposal_id'      => $bundle['proposal_id'],
			'opportunity_id'   => $opportunity_id,
			'name'             => $bundle['name'],
			'product_ids'      => $bundle['product_ids'],
			'status'           => $bundle['status'],
			'orders'           => $orders,
			'units'            => $units,
			'revenue'          => $revenue,
			'estimated_profit' => $estimated_profit,
			'profit_basis'     => $resolved['basis'],
			'last_sold'        => $this->last_sold( $opportunity_id ),
			'attach_rate'      => $attach_rate,
			'conversion_proxy' => $conversion_proxy,
			'trend_percent'    => $trend_percent,
		);
	}

	/**
	 * Resolve the profit-to-revenue ratio for a bundle, clamped to [0, 1],
	 * and say what it rests on.
	 *
	 * Preference order:
	 *   1. Real cost: every product in the bundle has a cost on file
	 *      (Cost\CostResolver: WooCommerce Cost of Goods Sold, then the
	 *      configured cost meta key). The ratio is the bundle's blended
	 *      (price - cost) / price. Basis: cost.
	 *   2. The proposal's scored profit/revenue lift ratio. Basis: estimate.
	 *   3. The blended margin of the products that do have a cost, when
	 *      only some do. Basis: estimate.
	 *   4. The default margin fraction. Basis: estimate.
	 *
	 * @param array{est_profit_lift:?float, est_revenue_lift:?float, product_ids:int[]} $bundle
	 * @return array{ratio:float, basis:string}
	 */
	private function resolve_profit_ratio( array $bundle ): array {
		$catalog = $this->catalog_margin( $bundle['product_ids'] );
		if ( $catalog !== null && $catalog['complete'] ) {
			return array(
				'ratio' => $this->clamp_fraction( $catalog['fraction'] ),
				'basis' => self::BASIS_COST,
			);
		}

		$revenue_lift = $bundle['est_revenue_lift'];
		$profit_lift  = $bundle['est_profit_lift'];
		if (
			$revenue_lift !== null
			&& $profit_lift !== null
			&& is_finite( $revenue_lift )
			&& is_finite( $profit_lift )
			&& $revenue_lift > 0.0
			&& $profit_lift > 0.0
		) {
			return array(
				'ratio' => $this->clamp_fraction( $profit_lift / $revenue_lift ),
				'basis' => self::BASIS_ESTIMATE,
			);
		}

		return array(
			'ratio' => $catalog !== null ? $this->clamp_fraction( $catalog['fraction'] ) : self::DEFAULT_MARGIN_FRACTION,
			'basis' => self::BASIS_ESTIMATE,
		);
	}

	/**
	 * The bundle's blended margin fraction from the catalog cost data, or
	 * null when no cost source is available or none of the products has a
	 * usable cost and price. Cost comes from Cost\CostResolver and price
	 * from wc_get_product; the fraction is the weighted
	 * (sum margin / sum price) across the products that have both.
	 * `complete` is true only when every product in the bundle counted, so
	 * the caller can tell a figure built on real cost from a partial one.
	 *
	 * @param int[] $product_ids
	 * @return array{fraction:float, complete:bool}|null
	 */
	private function catalog_margin( array $product_ids ): ?array {
		$ids = array();
		foreach ( $product_ids as $id ) {
			$int = (int) $id;
			if ( $int > 0 ) {
				$ids[ $int ] = $int;
			}
		}
		$ids = array_values( $ids );
		if ( $ids === array() || ! $this->cost_resolver->is_enabled() ) {
			return null;
		}

		$costs = $this->cost_resolver->get_costs( $ids );
		if ( $costs === array() ) {
			return null;
		}

		$sum_price  = 0.0;
		$sum_margin = 0.0;
		$counted    = 0;
		foreach ( $ids as $id ) {
			if ( ! isset( $costs[ $id ] ) ) {
				continue;
			}
			$cost  = (float) $costs[ $id ];
			$price = $this->product_price( $id );
			if ( $cost <= 0.0 || $price <= 0.0 || $price < $cost ) {
				continue;
			}
			$sum_price  += $price;
			$sum_margin += ( $price - $cost );
			++$counted;
		}

		if ( $sum_price <= 0.0 ) {
			return null;
		}
		return array(
			'fraction' => $sum_margin / $sum_price,
			'complete' => $counted === count( $ids ),
		);
	}

	/**
	 * Units of the bundle's products inside the orders attributed to the
	 * bundle's opportunity in [since, until): the WooCommerce analytics
	 * lookup table joined to the attributed-order table on the order id.
	 * This is the Units column on Results. Returns 0 when the bundle has no
	 * products or opportunity, or either table is absent.
	 *
	 * @param int[] $product_ids
	 */
	private function attributed_units( int $opportunity_id, array $product_ids, string $since, string $until ): int {
		$ids = $this->positive_ids( $product_ids );
		if ( $ids === array() || $opportunity_id <= 0 ) {
			return 0;
		}
		$lookup     = $this->wpdb->prefix . 'wc_order_product_lookup';
		$attributed = $this->wpdb->prefix . 'mbawoo_reports_attributed_order';
		if ( ! $this->table_exists( $lookup ) || ! $this->table_exists( $attributed ) ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from trusted $wpdb->prefix; ids + dates bound below.
		$sql  = "SELECT COALESCE( SUM( l.product_qty ), 0 )
				FROM {$lookup} l
				INNER JOIN {$attributed} a ON a.order_id = l.order_id
				WHERE a.opportunity_id = %d
				  AND a.created_at >= %s AND a.created_at < %s
				  AND l.product_id IN ({$placeholders})";
		$args = array_merge( array( $opportunity_id, $since, $until ), $ids );

		return (int) $this->wpdb->get_var( $this->wpdb->prepare( $sql, $args ) );
	}

	/**
	 * Every unit of the bundle's products the store sold in [since, until),
	 * attributed or not, from the WooCommerce analytics lookup table. Only
	 * the conversion proxy's denominator; never shown as the bundle's units.
	 * Returns 0 when the bundle has no products or the lookup table is absent.
	 *
	 * @param int[] $product_ids
	 */
	private function units_sold( array $product_ids, string $since, string $until ): int {
		$ids = $this->positive_ids( $product_ids );
		if ( $ids === array() ) {
			return 0;
		}
		$table = $this->wpdb->prefix . 'wc_order_product_lookup';
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; ids + dates bound below.
		$sql  = "SELECT COALESCE( SUM( product_qty ), 0 )
				FROM {$table}
				WHERE product_id IN ({$placeholders})
				  AND date_created >= %s AND date_created < %s";
		$args = array_merge( $ids, array( $since, $until ) );

		return (int) $this->wpdb->get_var( $this->wpdb->prepare( $sql, $args ) );
	}

	/**
	 * Count of distinct completed orders in [since, until) that contained the
	 * bundle's anchor product (the first product id). This is the attach-rate
	 * denominator: the share of anchor sales that pulled the whole bundle.
	 * Returns 0 when there is no anchor or the lookup table is absent.
	 *
	 * @param int[] $product_ids
	 */
	private function anchor_order_count( array $product_ids, string $since, string $until ): int {
		$ids = $this->positive_ids( $product_ids );
		if ( $ids === array() ) {
			return 0;
		}
		$anchor = $ids[0];
		$table  = $this->wpdb->prefix . 'wc_order_product_lookup';
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; values bound below.
		$sql = "SELECT COUNT( DISTINCT order_id )
				FROM {$table}
				WHERE product_id = %d
				  AND date_created >= %s AND date_created < %s";

		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare( $sql, $anchor, $since, $until )
		);
	}

	/**
	 * Store-wide completed-order count in [since, until), the fallback attach
	 * denominator for bundles with no resolvable anchor. Tries the HPOS order
	 * table first, falling back to the legacy posts table, matching
	 * Mining\OrderExtractor's dual-path read. Returns 0 on any failure.
	 */
	private function store_completed_order_count( string $since, string $until ): int {
		$prefix    = $this->wpdb->prefix;
		$hpos      = $prefix . 'wc_orders';
		$statuses  = self::COMPLETED_STATUSES;
		$status_in = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		if ( $this->table_exists( $hpos ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; values bound below.
			$sql  = "SELECT COUNT(*)
					FROM {$hpos}
					WHERE status IN ({$status_in})
					  AND date_created_gmt >= %s AND date_created_gmt < %s";
			$args = array_merge( $statuses, array( $since, $until ) );
		} else {
			$statuses_wp = array_map( static fn ( string $s ): string => 'wc-' . $s, $statuses );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- posts table from $wpdb; values bound below.
			$sql  = "SELECT COUNT(*)
					FROM {$this->wpdb->posts}
					WHERE post_type = 'shop_order'
					  AND post_status IN ({$status_in})
					  AND post_date_gmt >= %s AND post_date_gmt < %s";
			$args = array_merge( $statuses_wp, array( $since, $until ) );
		}

		return (int) $this->wpdb->get_var( $this->wpdb->prepare( $sql, $args ) );
	}

	/**
	 * Newest attributed-order created_at for the bundle's opportunity, or
	 * null when the bundle has never sold. Lifetime (not windowed), matching
	 * the BC lastSold definition.
	 */
	private function last_sold( int $opportunity_id ): ?string {
		if ( $opportunity_id <= 0 ) {
			return null;
		}
		$table = $this->wpdb->prefix . 'mbawoo_reports_attributed_order';
		$value = $this->wpdb->get_var(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; value bound below.
				"SELECT created_at FROM {$table}
				 WHERE opportunity_id = %d
				 ORDER BY created_at DESC, id DESC
				 LIMIT 1",
				$opportunity_id
			)
		);
		$value = is_string( $value ) ? trim( $value ) : '';
		return $value === '' ? null : $value;
	}

	/**
	 * Roll the per-bundle rows into the dashboard summary.
	 *
	 * @param array<int, array{opportunity_id:int, name:string, revenue:float, estimated_profit:float, profit_basis:string, attach_rate:?float}> $rows
	 * @return array{bundles_live:int, total_revenue:float, total_profit:float, profit_is_estimate:bool, average_attach_rate:?float, top_performer: array{opportunity_id:int, name:string, revenue:float}|null}
	 */
	private function build_summary( array $rows ): array {
		$total_revenue = 0.0;
		$total_profit  = 0.0;
		$attach_sum    = 0.0;
		$attach_count  = 0;
		$top_performer = null;

		$profit_is_estimate = false;

		foreach ( $rows as $row ) {
			$total_revenue += (float) $row['revenue'];
			$total_profit  += (float) $row['estimated_profit'];
			// A bundle that earned nothing adds nothing to the total, so
			// only a bundle with revenue can make the total an estimate.
			if ( (float) $row['revenue'] > 0.0 && $row['profit_basis'] !== self::BASIS_COST ) {
				$profit_is_estimate = true;
			}
			if ( $row['attach_rate'] !== null ) {
				$attach_sum += (float) $row['attach_rate'];
				++$attach_count;
			}
			if ( $top_performer === null || (float) $row['revenue'] > $top_performer['revenue'] ) {
				$top_performer = array(
					'opportunity_id' => (int) $row['opportunity_id'],
					'name'           => (string) $row['name'],
					'revenue'        => (float) $row['revenue'],
				);
			}
		}

		// A top performer with zero revenue is not a meaningful highlight;
		// only surface one once at least one bundle has sold.
		if ( $top_performer !== null && $top_performer['revenue'] <= 0.0 ) {
			$top_performer = null;
		}

		return array(
			'bundles_live'        => count( $rows ),
			'total_revenue'       => $total_revenue,
			'total_profit'        => $total_profit,
			'profit_is_estimate'  => $profit_is_estimate,
			'average_attach_rate' => $attach_count > 0 ? $attach_sum / $attach_count : null,
			'top_performer'       => $top_performer,
		);
	}

	/**
	 * Build a human-readable bundle name from product titles when the
	 * proposal carries no proposed_name. Falls back to a generic label.
	 *
	 * @param int[] $product_ids
	 */
	private function name_from_products( array $product_ids ): string {
		$labels = array();
		foreach ( $this->positive_ids( $product_ids ) as $id ) {
			$labels[] = ReportBuilder::product_name( $id );
			if ( count( $labels ) >= 3 ) {
				break;
			}
		}
		if ( $labels === array() ) {
			return __( 'Unnamed bundle', 'marketbasketanalysis' );
		}
		return implode( ' + ', $labels );
	}

	/**
	 * Decode the proposal's JSON int[] product-id column into a deduped,
	 * positive-only int list. Order is preserved so index 0 is a stable
	 * anchor.
	 *
	 * @return int[]
	 */
	private function decode_product_ids( string $raw ): array {
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		return $this->positive_ids( $decoded );
	}

	/**
	 * Coerce an arbitrary list into a deduped, positive-only int list,
	 * preserving first-seen order.
	 *
	 * @param array<int|string, mixed> $ids
	 * @return int[]
	 */
	private function positive_ids( array $ids ): array {
		$clean = array();
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) && ! ( is_string( $id ) && ctype_digit( $id ) ) ) {
				continue;
			}
			$int = (int) $id;
			if ( $int > 0 ) {
				$clean[ $int ] = $int;
			}
		}
		return array_values( $clean );
	}

	/** Clamp a fraction into the [0, 1] band. */
	private function clamp_fraction( float $value ): float {
		if ( ! is_finite( $value ) ) {
			return self::DEFAULT_MARGIN_FRACTION;
		}
		return min( 1.0, max( 0.0, $value ) );
	}

	/** The current price for a single WC product id, or 0.0 when unknown. */
	private function product_price( int $product_id ): float {
		if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return 0.0;
		}
		$product = \wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return 0.0;
		}
		return (float) $product->get_price();
	}

	/** The store's configured currency, falling back to USD. */
	private function store_currency(): string {
		$currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
		return $currency === '' ? 'USD' : $currency;
	}

	/**
	 * Cached SHOW TABLES check, mirroring Mining\OrderExtractor: the result
	 * lives in the WP object cache for an hour so repeated reads in one
	 * render do not re-issue the round-trip.
	 */
	private function table_exists( string $table ): bool {
		$cache_key = 'perf_table_exists:' . $table;
		$cached    = wp_cache_get( $cache_key, self::TABLE_EXISTS_CACHE_GROUP );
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
		wp_cache_set(
			$cache_key,
			$exists ? '1' : '0',
			self::TABLE_EXISTS_CACHE_GROUP,
			self::TABLE_EXISTS_TTL_SECONDS
		);
		return $exists;
	}
}
