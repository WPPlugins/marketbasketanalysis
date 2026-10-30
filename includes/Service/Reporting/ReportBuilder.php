<?php
/**
 * Reports surface builder.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Reporting;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Repository\AttributedOrderRepository;
use MarketBasketAnalysis\WooCommerce\Repository\JobRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;

/**
 * Produces the four report shapes the Reports admin page exposes, all
 * from EXISTING store data (wp_mbawoo_jobs / wp_mbawoo_rules /
 * wp_mbawoo_opportunities + the new wp_mbawoo_reports_attributed_order table),
 * with no remote calls:
 *
 *   1. executive: recommendations generated / accepted, orders influenced,
 *      attributed + estimated revenue and profit, and top bundles. Wraps
 *      the trial-value service (ValueReport) and folds in the opportunity
 *      artifacts that surround it.
 *   2. bundle_pipeline: the funnel from opportunities by status -> bundles
 *      promoted -> attributed orders the bundle path drove.
 *   3. margin_impact: the estimated profit lift per active opportunity,
 *      ranked, with the store's scoring + margin assumptions.
 *   4. window_comparison: per-pair support / lift across the two latest
 *      complete mining jobs, so a merchant can see how an affinity moved
 *      between runs.
 *
 * Product names resolve from the WooCommerce catalog (wc_get_product:
 * title, falling back to SKU then "#id"). The currency is the predominant
 * currency across the store's attributed orders (the same heuristic the
 * value service uses), so a single symbol renders without a per-currency
 * group-by.
 *
 * Every builder is best-effort: a store with no data yields a populated
 * shape with empty rows + zeros (never a throw), so the page can show an
 * empty state instead of crashing. Pure aggregation.
 *
 * WooCommerce port of
 * packages/bigcommerce/app/services/reporting/reportBuilder.server.ts +
 * reportShapes.ts.
 */
final class ReportBuilder {

	public const TYPE_EXECUTIVE         = 'executive';
	public const TYPE_BUNDLE_PIPELINE   = 'bundle_pipeline';
	public const TYPE_MARGIN_IMPACT     = 'margin_impact';
	public const TYPE_WINDOW_COMPARISON = 'window_comparison';

	/** How many rows the row-based reports cap at, to keep exports bounded. */
	private const ROW_CAP = 50;

	/** The four report kinds the surface exposes, in display order. */
	public const TYPES = array(
		self::TYPE_EXECUTIVE,
		self::TYPE_BUNDLE_PIPELINE,
		self::TYPE_MARGIN_IMPACT,
		self::TYPE_WINDOW_COMPARISON,
	);

	// ─── Drill-down metric keys ──────────────────────────────────────────
	//
	// Each key names ONE non-zero stat card on a report tab. The breakdown
	// for that key lists the underlying records that make up the number,
	// sourced from the SAME tenant reads the matching report card already
	// aggregates, so a drill-down can never show a number the card did not.
	// WooCommerce port of the BC reportShapes.ts MetricKey union.

	// Executive summary cells.
	public const METRIC_EXEC_RECOMMENDATIONS_GENERATED = 'exec_recommendations_generated';
	public const METRIC_EXEC_RECOMMENDATIONS_ACCEPTED  = 'exec_recommendations_accepted';
	public const METRIC_EXEC_ORDERS_INFLUENCED         = 'exec_orders_influenced';
	public const METRIC_EXEC_ATTRIBUTED_REVENUE        = 'exec_attributed_revenue';
	public const METRIC_EXEC_ESTIMATED_PROFIT          = 'exec_estimated_profit';
	public const METRIC_EXEC_BUNDLES_PUBLISHED         = 'exec_bundles_published';
	// Bundle pipeline cells.
	public const METRIC_PIPELINE_TOTAL_OPPORTUNITIES       = 'pipeline_total_opportunities';
	public const METRIC_PIPELINE_BUNDLES_PUBLISHED         = 'pipeline_bundles_published';
	public const METRIC_PIPELINE_OPPORTUNITIES_DISMISSED   = 'pipeline_opportunities_dismissed';
	public const METRIC_PIPELINE_BUNDLE_ATTRIBUTED_ORDERS  = 'pipeline_bundle_attributed_orders';
	public const METRIC_PIPELINE_BUNDLE_ATTRIBUTED_REVENUE = 'pipeline_bundle_attributed_revenue';
	// Margin impact cell.
	public const METRIC_MARGIN_TOTAL_PROFIT = 'margin_total_profit';

	/** Every drillable metric key, in card order across the four tabs. */
	public const METRIC_KEYS = array(
		self::METRIC_EXEC_RECOMMENDATIONS_GENERATED,
		self::METRIC_EXEC_RECOMMENDATIONS_ACCEPTED,
		self::METRIC_EXEC_ORDERS_INFLUENCED,
		self::METRIC_EXEC_ATTRIBUTED_REVENUE,
		self::METRIC_EXEC_ESTIMATED_PROFIT,
		self::METRIC_EXEC_BUNDLES_PUBLISHED,
		self::METRIC_PIPELINE_TOTAL_OPPORTUNITIES,
		self::METRIC_PIPELINE_BUNDLES_PUBLISHED,
		self::METRIC_PIPELINE_OPPORTUNITIES_DISMISSED,
		self::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_ORDERS,
		self::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_REVENUE,
		self::METRIC_MARGIN_TOTAL_PROFIT,
	);

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly AttributedOrderRepository $attributed,
		private readonly ValueReport $value
	) {}

	/** Human-readable label for a report type. */
	public static function label( string $type ): string {
		switch ( self::normalize_type( $type ) ) {
			case self::TYPE_BUNDLE_PIPELINE:
				return __( 'Bundle pipeline', 'marketbasketanalysis' );
			case self::TYPE_MARGIN_IMPACT:
				return __( 'Margin impact', 'marketbasketanalysis' );
			case self::TYPE_WINDOW_COMPARISON:
				return __( 'Window comparison', 'marketbasketanalysis' );
			case self::TYPE_EXECUTIVE:
			default:
				return __( 'Executive summary', 'marketbasketanalysis' );
		}
	}

	/** Coerce an arbitrary string into a known report type (default executive). */
	public static function normalize_type( string $type ): string {
		return in_array( $type, self::TYPES, true ) ? $type : self::TYPE_EXECUTIVE;
	}

	/**
	 * Coerce an arbitrary string into a known drillable metric key, or
	 * return null when it is not one. The drill-down page treats null as a
	 * 404, so an unknown / tampered ?metric= can never reach a builder.
	 */
	public static function normalize_metric_key( string $metric ): ?string {
		return in_array( $metric, self::METRIC_KEYS, true ) ? $metric : null;
	}

	/**
	 * Which report tab a metric belongs to, for the drill-down back link.
	 * Mirrors the BC METRIC_REPORT_TYPE map.
	 */
	public static function metric_report_type( string $metric ): string {
		switch ( self::normalize_metric_key( $metric ) ) {
			case self::METRIC_PIPELINE_TOTAL_OPPORTUNITIES:
			case self::METRIC_PIPELINE_BUNDLES_PUBLISHED:
			case self::METRIC_PIPELINE_OPPORTUNITIES_DISMISSED:
			case self::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_ORDERS:
			case self::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_REVENUE:
				return self::TYPE_BUNDLE_PIPELINE;
			case self::METRIC_MARGIN_TOTAL_PROFIT:
				return self::TYPE_MARGIN_IMPACT;
			default:
				return self::TYPE_EXECUTIVE;
		}
	}

	/**
	 * Human label for a drillable metric (matches the stat-card label so the
	 * drill-down header agrees with the card the merchant clicked). Mirrors
	 * the BC METRIC_LABELS map.
	 */
	public static function metric_label( string $metric ): string {
		switch ( self::normalize_metric_key( $metric ) ) {
			case self::METRIC_EXEC_RECOMMENDATIONS_GENERATED:
				return __( 'Recommendations generated', 'marketbasketanalysis' );
			case self::METRIC_EXEC_RECOMMENDATIONS_ACCEPTED:
				return __( 'Recommendations accepted', 'marketbasketanalysis' );
			case self::METRIC_EXEC_ORDERS_INFLUENCED:
				return __( 'Orders influenced', 'marketbasketanalysis' );
			case self::METRIC_EXEC_ATTRIBUTED_REVENUE:
				return __( 'Attributed revenue', 'marketbasketanalysis' );
			case self::METRIC_EXEC_ESTIMATED_PROFIT:
				return __( 'Estimated profit lift', 'marketbasketanalysis' );
			case self::METRIC_EXEC_BUNDLES_PUBLISHED:
			case self::METRIC_PIPELINE_BUNDLES_PUBLISHED:
				return __( 'Bundles published', 'marketbasketanalysis' );
			case self::METRIC_PIPELINE_TOTAL_OPPORTUNITIES:
				return __( 'Opportunities', 'marketbasketanalysis' );
			case self::METRIC_PIPELINE_OPPORTUNITIES_DISMISSED:
				return __( 'Opportunities dismissed', 'marketbasketanalysis' );
			case self::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_ORDERS:
				return __( 'Bundle-attributed orders', 'marketbasketanalysis' );
			case self::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_REVENUE:
				return __( 'Bundle-attributed revenue', 'marketbasketanalysis' );
			case self::METRIC_MARGIN_TOTAL_PROFIT:
				return __( 'Total estimated profit lift', 'marketbasketanalysis' );
			default:
				return __( 'Metric breakdown', 'marketbasketanalysis' );
		}
	}

	/**
	 * Build the requested report (and only that one) plus the shared meta.
	 * The other report fields stay null so the page / export carries just
	 * the selected shape, matching the BC ReportBundle contract.
	 *
	 * @param array{since:string, until:string, days:int}|null $window
	 * @return array<string, mixed>
	 */
	public function build( string $type, ?array $window = null, ?int $now_ts = null ): array {
		$type   = self::normalize_type( $type );
		$now_ts = $now_ts ?? time();
		$window = $window ?? ValueReport::default_window( $now_ts );

		// The value report carries the currency + the headline figures the
		// executive view reuses; it is cheap and always safe to compute and
		// resolves the predominant currency for the meta on every report.
		$value = $this->value->compute( $window );

		$bundle = array(
			'meta'              => array(
				'type'         => $type,
				'label'        => self::label( $type ),
				'generated_at' => gmdate( 'Y-m-d H:i:s', $now_ts ),
				'window_days'  => (int) $window['days'],
				'currency'     => (string) $value['currency'],
			),
			'executive'         => null,
			'bundle_pipeline'   => null,
			'margin_impact'     => null,
			'window_comparison' => null,
		);

		switch ( $type ) {
			case self::TYPE_EXECUTIVE:
				$bundle['executive'] = $this->build_executive( $window, $value );
				break;
			case self::TYPE_BUNDLE_PIPELINE:
				$bundle['bundle_pipeline'] = $this->build_bundle_pipeline( $window );
				break;
			case self::TYPE_MARGIN_IMPACT:
				$bundle['margin_impact'] = $this->build_margin_impact();
				break;
			case self::TYPE_WINDOW_COMPARISON:
				$bundle['window_comparison'] = $this->build_window_comparison();
				break;
		}

		return $bundle;
	}

	// ─── Executive summary ───────────────────────────────────────────────

	/**
	 * @param array{since:string, until:string, days:int} $window
	 * @param array<string, mixed>                        $value
	 * @return array<string, mixed>
	 */
	private function build_executive( array $window, array $value ): array {
		$opps_table = $this->wpdb->prefix . 'mbawoo_opportunities';

		// Accepted recommendations: opportunities promoted to a bundle.
		$accepted = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; value bound below.
				"SELECT COUNT(*) FROM {$opps_table} WHERE action = %s AND override_dismissed = 0",
				OpportunityRepository::ACTION_BUNDLE
			)
		);

		// Estimated lift summed across the active recommendations. WC stores
		// the scorer's estimate in estimated_profit; we surface it as both
		// the revenue and profit lift line (there is no separate revenue
		// column), with the implied margin derived per row in margin_impact.
		$est_profit = (float) $this->wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from trusted $wpdb->prefix; no user input.
			"SELECT COALESCE( SUM( estimated_profit ), 0 ) FROM {$opps_table} WHERE override_dismissed = 0"
		);

		return array(
			'recommendations_generated' => (int) $value['recommendations_generated'],
			'recommendations_accepted'  => $accepted,
			'orders_influenced'         => (int) $value['orders_influenced'],
			'attributed_revenue'        => (float) $value['attributed_revenue'],
			'estimated_monthly_profit'  => $est_profit,
			'bundles_published'         => (int) $value['bundles_published'],
			'top_bundles'               => $this->top_bundles( $window ),
		);
	}

	/**
	 * The top bundle opportunities by attributed performance, then
	 * estimated profit. Names resolve from the consequent product. Joins
	 * each opportunity through to its attributed orders in the window.
	 *
	 * @param array{since:string, until:string, days:int} $window
	 * @return array<int, array{opportunity_id:int, product_name:string, action:string, orders_influenced:int, attributed_revenue:float, estimated_profit:float}>
	 */
	private function top_bundles( array $window ): array {
		$opps_table  = $this->wpdb->prefix . 'mbawoo_opportunities';
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from trusted $wpdb->prefix; values bound below.
				"SELECT o.opportunity_id, o.action, o.estimated_profit, r.consequent_id
				 FROM {$opps_table} AS o
				 INNER JOIN {$rules_table} AS r ON r.rule_id = o.rule_id
				 WHERE o.action = %s AND o.override_dismissed = 0
				 ORDER BY o.override_pinned DESC, o.score DESC
				 LIMIT %d",
				OpportunityRepository::ACTION_BUNDLE,
				self::ROW_CAP
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		if ( $rows === array() ) {
			return array();
		}

		$opportunity_ids = array();
		foreach ( $rows as $row ) {
			$opportunity_ids[] = (int) $row['opportunity_id'];
		}
		$perf = $this->attributed->performance_by_opportunity( $opportunity_ids, $window['since'], $window['until'] );

		$out = array();
		foreach ( $rows as $row ) {
			$opp_id   = (int) $row['opportunity_id'];
			$row_perf = $perf[ $opp_id ] ?? array(
				'orders'  => 0,
				'revenue' => 0.0,
			);
			$out[]    = array(
				'opportunity_id'     => $opp_id,
				'product_name'       => self::product_name( (int) $row['consequent_id'] ),
				'action'             => (string) $row['action'],
				'orders_influenced'  => (int) $row_perf['orders'],
				'attributed_revenue' => (float) $row_perf['revenue'],
				'estimated_profit'   => (float) $row['estimated_profit'],
			);
		}

		// Best first: attributed revenue, then orders, then estimated profit.
		usort(
			$out,
			static function ( array $a, array $b ): int {
				if ( $a['attributed_revenue'] !== $b['attributed_revenue'] ) {
					return $b['attributed_revenue'] <=> $a['attributed_revenue'];
				}
				if ( $a['orders_influenced'] !== $b['orders_influenced'] ) {
					return $b['orders_influenced'] <=> $a['orders_influenced'];
				}
				return $b['estimated_profit'] <=> $a['estimated_profit'];
			}
		);

		return array_slice( $out, 0, 10 );
	}

	// ─── Bundle pipeline ─────────────────────────────────────────────────

	/**
	 * @param array{since:string, until:string, days:int} $window
	 * @return array<string, mixed>
	 */
	private function build_bundle_pipeline( array $window ): array {
		$opps_table = $this->wpdb->prefix . 'mbawoo_opportunities';

		// Opportunities grouped by action (bundle vs cross_sell), among the
		// non-dismissed set. status alone is not the operator-facing axis on
		// WC; action is (it splits the grid), so we group on it, matching the
		// pipeline funnel's intent.
		$action_rows = $this->wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from trusted $wpdb->prefix; no user input.
			"SELECT action, COUNT(*) AS cnt FROM {$opps_table} WHERE override_dismissed = 0 GROUP BY action",
			ARRAY_A
		);
		$by_action = array();
		$total     = 0;
		foreach ( (array) $action_rows as $row ) {
			$count       = (int) $row['cnt'];
			$by_action[] = array(
				'status' => (string) $row['action'],
				'count'  => $count,
			);
			$total      += $count;
		}
		usort(
			$by_action,
			static fn( array $a, array $b ): int => $b['count'] <=> $a['count']
		);

		$bundles_published = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; value bound below.
				"SELECT COUNT(*) FROM {$opps_table} WHERE action = %s AND override_dismissed = 0",
				OpportunityRepository::ACTION_BUNDLE
			)
		);
		$dismissed = (int) $this->wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from trusted $wpdb->prefix; no user input.
			"SELECT COUNT(*) FROM {$opps_table} WHERE override_dismissed = 1"
		);

		$bundle_orders = $this->attributed->aggregate_window_by_type(
			AttributedOrderRepository::TYPE_BUNDLE_PROMOTION,
			$window['since'],
			$window['until']
		);

		return array(
			'opportunities_by_action'   => $by_action,
			'total_opportunities'       => $total,
			'bundles_published'         => $bundles_published,
			'opportunities_dismissed'   => $dismissed,
			'bundle_attributed_orders'  => (int) $bundle_orders['orders'],
			'bundle_attributed_revenue' => (float) $bundle_orders['revenue'],
		);
	}

	// ─── Margin impact ───────────────────────────────────────────────────

	/**
	 * @return array<string, mixed>
	 */
	private function build_margin_impact(): array {
		$opps_table  = $this->wpdb->prefix . 'mbawoo_opportunities';
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';

		$scoring_mode = (string) get_option( 'mbawoo_default_scoring_mode', 'revenue' );
		$cost_mode    = (string) get_option( 'mbawoo_default_cost_mode', 'none' );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from trusted $wpdb->prefix; value bound below.
				"SELECT o.opportunity_id, o.action, o.score, o.estimated_profit, r.consequent_id, r.confidence, r.lift
				 FROM {$opps_table} AS o
				 INNER JOIN {$rules_table} AS r ON r.rule_id = o.rule_id
				 WHERE o.override_dismissed = 0
				 ORDER BY o.estimated_profit DESC, o.score DESC
				 LIMIT %d",
				self::ROW_CAP
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();

		$out          = array();
		$total_profit = 0.0;
		$rank         = 0;
		foreach ( $rows as $row ) {
			++$rank;
			$profit        = (float) $row['estimated_profit'];
			$total_profit += $profit;
			$out[]         = array(
				'opportunity_id'   => (int) $row['opportunity_id'],
				'rank'             => $rank,
				'action'           => (string) $row['action'],
				'product_name'     => self::product_name( (int) $row['consequent_id'] ),
				'confidence'       => (float) $row['confidence'],
				'lift'             => (float) $row['lift'],
				'estimated_profit' => $profit,
			);
		}

		return array(
			'scoring_mode'           => $scoring_mode,
			'cost_mode'              => $cost_mode,
			'total_estimated_profit' => $total_profit,
			'rows'                   => $out,
		);
	}

	// ─── Window comparison ───────────────────────────────────────────────

	/**
	 * @return array<string, mixed>
	 */
	private function build_window_comparison(): array {
		$jobs_table  = $this->wpdb->prefix . 'mbawoo_jobs';
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';

		// The two latest COMPLETE jobs. The later one is the comparison; the
		// earlier one is the baseline.
		$jobs = $this->wpdb->get_results(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; value bound below.
				"SELECT job_id, created_at, window_days FROM {$jobs_table}
				 WHERE status = %s
				 ORDER BY finished_at DESC, job_id DESC
				 LIMIT 2",
				JobRepository::STATUS_DONE
			),
			ARRAY_A
		);
		$jobs = is_array( $jobs ) ? $jobs : array();

		$compare_job = isset( $jobs[0] ) ? $this->job_info( $jobs[0] ) : null;
		$base_job    = isset( $jobs[1] ) ? $this->job_info( $jobs[1] ) : null;

		if ( $compare_job === null || $base_job === null ) {
			return array(
				'base_job'    => $base_job,
				'compare_job' => $compare_job,
				'rows'        => array(),
			);
		}

		$base_index    = $this->pair_index( (int) $base_job['job_id'], $rules_table );
		$compare_index = $this->pair_index( (int) $compare_job['job_id'], $rules_table );

		$keys = array();
		foreach ( array_keys( $base_index ) as $k ) {
			$keys[ $k ] = true;
		}
		foreach ( array_keys( $compare_index ) as $k ) {
			$keys[ $k ] = true;
		}

		$rows = array();
		foreach ( array_keys( $keys ) as $key ) {
			$b      = $base_index[ $key ] ?? null;
			$c      = $compare_index[ $key ] ?? null;
			$source = $c ?? $b;
			if ( $source === null ) {
				continue;
			}
			$lift_delta = ( $b !== null && $c !== null ) ? ( $c['lift'] - $b['lift'] ) : null;
			$rows[]     = array(
				'pair_key'        => (string) $key,
				'antecedent_name' => (string) $source['antecedent_name'],
				'consequent_name' => (string) $source['consequent_name'],
				'base_support'    => $b !== null ? $b['support'] : null,
				'base_lift'       => $b !== null ? $b['lift'] : null,
				'compare_support' => $c !== null ? $c['support'] : null,
				'compare_lift'    => $c !== null ? $c['lift'] : null,
				'lift_delta'      => $lift_delta,
			);
		}

		// Largest absolute lift move first; pairs present in only one run
		// (no delta) sort after the movers, by whichever lift they have.
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$am = $a['lift_delta'] === null ? -1.0 : abs( (float) $a['lift_delta'] );
				$bm = $b['lift_delta'] === null ? -1.0 : abs( (float) $b['lift_delta'] );
				if ( $am !== $bm ) {
					return $bm <=> $am;
				}
				$al = $a['compare_lift'] ?? $a['base_lift'] ?? 0.0;
				$bl = $b['compare_lift'] ?? $b['base_lift'] ?? 0.0;
				return $bl <=> $al;
			}
		);

		return array(
			'base_job'    => $base_job,
			'compare_job' => $compare_job,
			'rows'        => array_slice( $rows, 0, self::ROW_CAP ),
		);
	}

	/**
	 * Index a job's single-antecedent (pair) rules by a stable pair key
	 * (antecedent product name -> consequent product name). Keeping the
	 * strongest rule (highest lift) per key within the job, so the SAME
	 * products line up across two jobs. Only pair rules are compared
	 * because their product-to-product affinity is what a merchant tracks
	 * run-to-run; multi-item antecedents have no stable pair key.
	 *
	 * @return array<string, array{antecedent_name:string, consequent_name:string, support:float, lift:float}>
	 */
	private function pair_index( int $job_id, string $rules_table ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; values bound below.
				"SELECT antecedent_single_id, consequent_id, support, lift
				 FROM {$rules_table}
				 WHERE job_id = %d AND antecedent_single_id > 0
				 ORDER BY lift DESC
				 LIMIT 500",
				$job_id
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();

		$index = array();
		foreach ( $rows as $row ) {
			$a_name = self::product_name( (int) $row['antecedent_single_id'] );
			$c_name = self::product_name( (int) $row['consequent_id'] );
			$key    = $a_name . ' -> ' . $c_name;
			$lift   = (float) $row['lift'];
			if ( isset( $index[ $key ] ) && $index[ $key ]['lift'] >= $lift ) {
				continue;
			}
			$index[ $key ] = array(
				'antecedent_name' => $a_name,
				'consequent_name' => $c_name,
				'support'         => (float) $row['support'],
				'lift'            => $lift,
			);
		}
		return $index;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{job_id:int, seq:int, created_at:string, window_days:int}
	 */
	private function job_info( array $row ): array {
		$job_id = (int) $row['job_id'];
		return array(
			'job_id'      => $job_id,
			'seq'         => $this->job_seq( $job_id ),
			'created_at'  => (string) $row['created_at'],
			'window_days' => (int) $row['window_days'],
		);
	}

	/**
	 * Friendly creation-rank for a job (oldest = 1), matching the Jobs
	 * list-table numbering so the comparison header agrees with the grid.
	 */
	private function job_seq( int $job_id ): int {
		$jobs_table = $this->wpdb->prefix . 'mbawoo_jobs';
		$created_at = $this->wpdb->get_var(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; value bound below.
				"SELECT created_at FROM {$jobs_table} WHERE job_id = %d",
				$job_id
			)
		);
		if ( $created_at === null ) {
			return 0;
		}
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; values bound below.
				"SELECT COUNT(*) FROM {$jobs_table}
				 WHERE created_at < %s OR ( created_at = %s AND job_id <= %d )",
				$created_at,
				$created_at,
				$job_id
			)
		);
	}

	/**
	 * Resolve a WC product id to a display name: title, falling back to
	 * the SKU, then "#id". Static so the comparison index + top bundles
	 * share one resolver.
	 */
	public static function product_name( int $product_id ): string {
		if ( $product_id <= 0 ) {
			return '#0';
		}
		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product instanceof \WC_Product ) {
				$title = trim( (string) $product->get_name() );
				if ( $title !== '' ) {
					return $title;
				}
				$sku = trim( (string) $product->get_sku() );
				if ( $sku !== '' ) {
					return $sku;
				}
			}
		}
		return '#' . $product_id;
	}

	// ─── Metric drill-down (breakdown) ───────────────────────────────────

	/**
	 * A single breakdown column descriptor. Right-aligns every non-text
	 * column so the detail table reads like the report tables. Mirrors the
	 * BC BreakdownColumn shape.
	 *
	 * @return array{key:string, label:string, format:string, right_align:bool}
	 */
	private static function col( string $key, string $label, string $format ): array {
		return array(
			'key'         => $key,
			'label'       => $label,
			'format'      => $format,
			'right_align' => $format !== 'text',
		);
	}

	/**
	 * Build the row-level breakdown behind a single metric stat card. The
	 * rows come from the SAME tenant reads the matching report builder uses
	 * (AttributedOrderRepository recent_in_window / performance_by_opportunity;
	 * OpportunityRepository tables; the rules + jobs reads behind window
	 * comparison), so a drill-down can NEVER show a number the card did not.
	 * Best-effort: an empty store yields an empty `rows` array, never a throw.
	 *
	 * The caller (the drill-down page) owns the non-zero gate: ReportsPage
	 * only links a card whose value is > 0, so a zero card never reaches this
	 * builder through the UI. Calling it directly for a zero metric simply
	 * returns an empty breakdown.
	 *
	 * WooCommerce port of the BC buildBreakdown() in reportBuilder.server.ts.
	 *
	 * @param array{since:string, until:string, days:int}|null $window
	 * @return array<string, mixed>
	 */
	public function build_breakdown( string $metric, ?array $window = null, ?int $now_ts = null ): array {
		$metric = self::normalize_metric_key( $metric ) ?? self::METRIC_EXEC_RECOMMENDATIONS_GENERATED;
		$now_ts = $now_ts ?? time();
		$window = $window ?? ValueReport::default_window( $now_ts );

		$report_type = self::metric_report_type( $metric );
		$label       = self::metric_label( $metric );

		// Resolve the predominant currency the same way build() does, so
		// money columns render with the same symbol as the report card.
		$value    = $this->value->compute( $window );
		$currency = (string) $value['currency'];

		$breakdown                = $this->dispatch_breakdown( $metric, $label, $report_type, $window );
		$breakdown['currency']    = $currency;
		$breakdown['window_days'] = (int) $window['days'];
		return $breakdown;
	}

	/**
	 * Route a metric key to its breakdown builder.
	 *
	 * @param array{since:string, until:string, days:int} $window
	 * @return array<string, mixed>
	 */
	private function dispatch_breakdown( string $metric, string $label, string $report_type, array $window ): array {
		switch ( $metric ) {
			case self::METRIC_EXEC_RECOMMENDATIONS_GENERATED:
				return $this->breakdown_opportunities(
					$metric,
					$label,
					$report_type,
					false,
					null,
					__( 'The active opportunities the app has surfaced for this store.', 'marketbasketanalysis' )
				);
			case self::METRIC_PIPELINE_TOTAL_OPPORTUNITIES:
				return $this->breakdown_opportunities(
					$metric,
					$label,
					$report_type,
					false,
					null,
					__( 'Every active opportunity the app has produced for this store.', 'marketbasketanalysis' )
				);
			case self::METRIC_EXEC_RECOMMENDATIONS_ACCEPTED:
			case self::METRIC_EXEC_BUNDLES_PUBLISHED:
			case self::METRIC_PIPELINE_BUNDLES_PUBLISHED:
				return $this->breakdown_opportunities(
					$metric,
					$label,
					$report_type,
					false,
					OpportunityRepository::ACTION_BUNDLE,
					__( 'The opportunities you promoted to a bundle.', 'marketbasketanalysis' )
				);
			case self::METRIC_PIPELINE_OPPORTUNITIES_DISMISSED:
				return $this->breakdown_opportunities(
					$metric,
					$label,
					$report_type,
					true,
					null,
					__( 'The opportunities you dismissed (suppressed) on the grid.', 'marketbasketanalysis' )
				);
			case self::METRIC_EXEC_ORDERS_INFLUENCED:
			case self::METRIC_EXEC_ATTRIBUTED_REVENUE:
				return $this->breakdown_attributed_orders( $metric, $label, $report_type, $window, null );
			case self::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_ORDERS:
			case self::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_REVENUE:
				return $this->breakdown_attributed_orders(
					$metric,
					$label,
					$report_type,
					$window,
					AttributedOrderRepository::TYPE_BUNDLE_PROMOTION
				);
			case self::METRIC_EXEC_ESTIMATED_PROFIT:
			case self::METRIC_MARGIN_TOTAL_PROFIT:
			default:
				return $this->breakdown_estimated_profit( $metric, $label, $report_type );
		}
	}

	/**
	 * Opportunities behind the recommendation-count / bundles-published /
	 * dismissed cells. Reads the SAME wp_mbawoo_opportunities + wp_mbawoo_rules
	 * join the report builders use. `$dismissed` selects the dismissed set
	 * (else the active set); `$action`, when given, scopes to one action
	 * (bundle). The headline value is the row count.
	 *
	 * @return array<string, mixed>
	 */
	private function breakdown_opportunities(
		string $metric,
		string $label,
		string $report_type,
		bool $dismissed,
		?string $action,
		string $description
	): array {
		$opps_table  = $this->wpdb->prefix . 'mbawoo_opportunities';
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';

		$where = $dismissed ? 'o.override_dismissed = 1' : 'o.override_dismissed = 0';
		if ( $action !== null ) {
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from trusted $wpdb->prefix; where clause is a fixed literal; value bound below.
					"SELECT o.opportunity_id, o.action, o.score, o.estimated_profit, r.consequent_id, r.confidence, r.lift
					 FROM {$opps_table} AS o
					 INNER JOIN {$rules_table} AS r ON r.rule_id = o.rule_id
					 WHERE {$where} AND o.action = %s
					 ORDER BY o.override_pinned DESC, o.score DESC
					 LIMIT %d",
					$action,
					self::ROW_CAP
				),
				ARRAY_A
			);
		} else {
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from trusted $wpdb->prefix; where clause is a fixed literal; value bound below.
					"SELECT o.opportunity_id, o.action, o.score, o.estimated_profit, r.consequent_id, r.confidence, r.lift
					 FROM {$opps_table} AS o
					 INNER JOIN {$rules_table} AS r ON r.rule_id = o.rule_id
					 WHERE {$where}
					 ORDER BY o.override_pinned DESC, o.score DESC
					 LIMIT %d",
					self::ROW_CAP
				),
				ARRAY_A
			);
		}
		$rows = is_array( $rows ) ? $rows : array();

		$out  = array();
		$rank = 0;
		foreach ( $rows as $row ) {
			++$rank;
			$out[] = array(
				'rank'       => $rank,
				'product'    => self::product_name( (int) $row['consequent_id'] ),
				'action'     => (string) $row['action'],
				'confidence' => round( (float) $row['confidence'] * 100, 1 ),
				'score'      => round( (float) $row['score'], 2 ),
			);
		}

		return self::breakdown_envelope(
			$metric,
			$report_type,
			$label,
			count( $out ),
			$description,
			array(
				self::col( 'rank', __( 'Rank', 'marketbasketanalysis' ), 'number' ),
				self::col( 'product', __( 'Recommended product', 'marketbasketanalysis' ), 'text' ),
				self::col( 'action', __( 'Action', 'marketbasketanalysis' ), 'text' ),
				self::col( 'confidence', __( 'Confidence', 'marketbasketanalysis' ), 'percent' ),
				self::col( 'score', __( 'Score', 'marketbasketanalysis' ), 'number' ),
			),
			$out
		);
	}

	/**
	 * Attributed-order rows behind the orders-influenced / attributed-revenue
	 * cells. Reads the SAME wp_mbawoo_reports_attributed_order rows the value /
	 * pipeline reports aggregate via AttributedOrderRepository::recent_in_window.
	 * `$attribution_type === null` keeps every type (the executive cells);
	 * the bundle type scopes to the bundle path (the pipeline cells), matching
	 * each card's own aggregate exactly. The headline value is the revenue sum
	 * for a revenue metric, else the row count.
	 *
	 * @param array{since:string, until:string, days:int} $window
	 * @return array<string, mixed>
	 */
	private function breakdown_attributed_orders(
		string $metric,
		string $label,
		string $report_type,
		array $window,
		?string $attribution_type
	): array {
		$orders = $this->attributed->recent_in_window( $window['since'], $window['until'], self::ROW_CAP );

		$is_revenue = self::METRIC_EXEC_ATTRIBUTED_REVENUE === $metric
			|| self::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_REVENUE === $metric;

		$out     = array();
		$count   = 0;
		$revenue = 0.0;
		foreach ( $orders as $order ) {
			$type = AttributedOrderRepository::normalize_type( (string) $order['attribution_type'] );
			if ( $attribution_type !== null && $type !== AttributedOrderRepository::normalize_type( $attribution_type ) ) {
				continue;
			}
			++$count;
			$revenue += (float) $order['revenue'];
			$out[]    = array(
				'order'   => '#' . (int) $order['order_id'],
				'revenue' => (float) $order['revenue'],
				'type'    => $type === AttributedOrderRepository::TYPE_BUNDLE_PROMOTION
					? __( 'Bundle promotion', 'marketbasketanalysis' )
					: __( 'Recommended pair', 'marketbasketanalysis' ),
				'date'    => substr( (string) $order['created_at'], 0, 10 ),
			);
		}

		$description = $is_revenue
			? __( 'The attributed orders that make up this revenue, newest first.', 'marketbasketanalysis' )
			: __( 'The attributed orders counted in this window, newest first.', 'marketbasketanalysis' );

		return self::breakdown_envelope(
			$metric,
			$report_type,
			$label,
			$is_revenue ? $revenue : $count,
			$description,
			array(
				self::col( 'order', __( 'Order', 'marketbasketanalysis' ), 'text' ),
				self::col( 'revenue', __( 'Revenue', 'marketbasketanalysis' ), 'money' ),
				self::col( 'type', __( 'Attribution', 'marketbasketanalysis' ), 'text' ),
				self::col( 'date', __( 'Date', 'marketbasketanalysis' ), 'text' ),
			),
			$out
		);
	}

	/**
	 * Per-opportunity estimated profit lift behind the executive
	 * estimated-profit card and the margin-impact total. Reuses the SAME
	 * active-opportunity + rules join the margin builder uses; the headline
	 * value is the summed estimated profit.
	 *
	 * @return array<string, mixed>
	 */
	private function breakdown_estimated_profit( string $metric, string $label, string $report_type ): array {
		$opps_table  = $this->wpdb->prefix . 'mbawoo_opportunities';
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from trusted $wpdb->prefix; value bound below.
				"SELECT o.opportunity_id, o.action, o.score, o.estimated_profit, r.consequent_id, r.confidence, r.lift
				 FROM {$opps_table} AS o
				 INNER JOIN {$rules_table} AS r ON r.rule_id = o.rule_id
				 WHERE o.override_dismissed = 0
				 ORDER BY o.estimated_profit DESC, o.score DESC
				 LIMIT %d",
				self::ROW_CAP
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();

		$out   = array();
		$total = 0.0;
		$rank  = 0;
		foreach ( $rows as $row ) {
			++$rank;
			$profit = (float) $row['estimated_profit'];
			$total += $profit;
			$out[]  = array(
				'rank'             => $rank,
				'product'          => self::product_name( (int) $row['consequent_id'] ),
				'action'           => (string) $row['action'],
				'lift'             => round( (float) $row['lift'], 2 ),
				'estimated_profit' => $profit,
			);
		}

		return self::breakdown_envelope(
			$metric,
			$report_type,
			$label,
			$total,
			__( 'The per-opportunity profit-lift estimates that sum to this projection.', 'marketbasketanalysis' ),
			array(
				self::col( 'rank', __( 'Rank', 'marketbasketanalysis' ), 'number' ),
				self::col( 'product', __( 'Recommended product', 'marketbasketanalysis' ), 'text' ),
				self::col( 'action', __( 'Action', 'marketbasketanalysis' ), 'text' ),
				self::col( 'lift', __( 'Lift', 'marketbasketanalysis' ), 'number' ),
				self::col( 'estimated_profit', __( 'Estimated profit', 'marketbasketanalysis' ), 'money' ),
			),
			$out
		);
	}

	/**
	 * Assemble the common breakdown envelope. Currency + window_days are
	 * filled in by build_breakdown after the dispatch returns.
	 *
	 * @param array<int, array{key:string, label:string, format:string, right_align:bool}> $columns
	 * @param array<int, array<string, mixed>>                                              $rows
	 * @return array<string, mixed>
	 */
	private static function breakdown_envelope(
		string $metric,
		string $report_type,
		string $label,
		float $value,
		string $description,
		array $columns,
		array $rows
	): array {
		return array(
			'metric'      => $metric,
			'report_type' => $report_type,
			'label'       => $label,
			'currency'    => '',
			'window_days' => 0,
			'value'       => $value,
			'description' => $description,
			'columns'     => $columns,
			'rows'        => $rows,
		);
	}
}
