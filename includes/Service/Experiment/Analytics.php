<?php
/**
 * Results rollup + lift math for the merchant-run Experiments product,
 * WC port.
 *
 * Two stats, identical to the checkout-bundle Analytics so the numbers
 * read the same across every MBA A/B surface:
 *   - 2-proportion z-test on the conversion-rate difference. Wald
 *     interval at 95% confidence, expressed as a relative percentage of
 *     control's rate; significant iff the CI does not span zero.
 *   - 95% CI on the AOV (mean line-item value) difference between arms.
 *
 * Per-arm window queries read the fbt_recs surface's own tracking
 * tables (recommendation_impression + recommendation_conversion). The
 * window floors at the experiment's started_at (so pre-start exposures
 * never leak in) and ceilings at stopped_at for a stopped test (so the
 * numbers freeze at stop time), mirroring the Shopify getResults
 * behavior.
 *
 * The pure stat-math methods are static so the test suite can hit them
 * without a DB.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Experiment;

defined( 'ABSPATH' ) || exit;

final class Analytics {

	public const ARM_TREATMENT = 'treatment';
	public const ARM_CONTROL   = 'control';

	private const Z_95 = 1.96;

	public function __construct(
		private readonly \wpdb $wpdb
	) {}

	/**
	 * Per-arm summary stats for one fbt_recs experiment over its window.
	 *
	 * @param array<string, mixed> $experiment Record from Experiment::get().
	 * @return array<int, array{
	 *   arm: string, impressions: int, conversions: int,
	 *   conversion_rate: float, aov: float, revenue: float
	 * }>
	 */
	public function get_arm_summary( array $experiment ): array {
		$experiment_id     = (int) ( $experiment['experiment_id'] ?? 0 );
		$store_id          = (int) ( $experiment['store_id'] ?? 0 );
		[ $since, $until ] = self::window_bounds( $experiment );

		$impression_table = $this->wpdb->prefix . 'mbawoo_reports_recommendation_impression';
		$conversion_table = $this->wpdb->prefix . 'mbawoo_reports_recommendation_conversion';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$impression_rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT arm_id, COUNT(*) AS n
				 FROM {$impression_table}
				 WHERE experiment_id = %d AND store_id = %d
				   AND impressed_at >= %s AND impressed_at < %s
				 GROUP BY arm_id",
				$experiment_id,
				$store_id,
				$since,
				$until
			),
			ARRAY_A
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$conversion_rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT arm_id, COUNT(*) AS n, COALESCE(SUM(line_item_value), 0) AS revenue
				 FROM {$conversion_table}
				 WHERE experiment_id = %d AND store_id = %d
				   AND converted_at >= %s AND converted_at < %s
				 GROUP BY arm_id",
				$experiment_id,
				$store_id,
				$since,
				$until
			),
			ARRAY_A
		);

		$impressions = array(
			self::ARM_TREATMENT => 0,
			self::ARM_CONTROL   => 0,
		);
		foreach ( (array) $impression_rows as $row ) {
			$arm = (string) ( $row['arm_id'] ?? '' );
			if ( isset( $impressions[ $arm ] ) ) {
				$impressions[ $arm ] = (int) $row['n'];
			}
		}
		$conversions = array(
			self::ARM_TREATMENT => 0,
			self::ARM_CONTROL   => 0,
		);
		$revenue     = array(
			self::ARM_TREATMENT => 0.0,
			self::ARM_CONTROL   => 0.0,
		);
		foreach ( (array) $conversion_rows as $row ) {
			$arm = (string) ( $row['arm_id'] ?? '' );
			if ( isset( $conversions[ $arm ] ) ) {
				$conversions[ $arm ] = (int) $row['n'];
				$revenue[ $arm ]     = (float) $row['revenue'];
			}
		}

		$out = array();
		foreach ( array( self::ARM_TREATMENT, self::ARM_CONTROL ) as $arm ) {
			$n     = (int) $impressions[ $arm ];
			$k     = (int) $conversions[ $arm ];
			$rev   = (float) $revenue[ $arm ];
			$out[] = array(
				'arm'             => $arm,
				'impressions'     => $n,
				'conversions'     => $k,
				'conversion_rate' => $n > 0 ? $k / $n : 0.0,
				'aov'             => $k > 0 ? $rev / $k : 0.0,
				'revenue'         => $rev,
			);
		}
		return $out;
	}

	/**
	 * Resolve [since, until] window strings for an experiment. Floor =
	 * started_at (or created_at if never started); ceiling = stopped_at
	 * (or now for a live test).
	 *
	 * @param array<string, mixed> $experiment
	 * @return array{0: string, 1: string}
	 */
	private static function window_bounds( array $experiment ): array {
		$started = (string) ( $experiment['started_at'] ?? '' );
		$created = (string) ( $experiment['created_at'] ?? '' );
		$stopped = (string) ( $experiment['stopped_at'] ?? '' );
		$since   = '' !== $started ? $started : ( '' !== $created ? $created : '1970-01-01 00:00:00' );
		// Add a second so the "< until" half-open bound still counts a
		// row stamped at the exact stop moment.
		$until = '' !== $stopped
			? gmdate( 'Y-m-d H:i:s', strtotime( $stopped . ' UTC' ) + 1 )
			: gmdate( 'Y-m-d H:i:s', time() + 1 );
		return array( $since, $until );
	}

	/**
	 * Find one arm's summary row by arm id, defaulting to zeros.
	 *
	 * @param array<int, array<string, mixed>> $arms
	 * @return array{impressions: int, conversions: int, aov: float}
	 */
	public static function find_arm( array $arms, string $arm_id ): array {
		foreach ( $arms as $row ) {
			if ( ( $row['arm'] ?? '' ) === $arm_id ) {
				return array(
					'impressions' => (int) ( $row['impressions'] ?? 0 ),
					'conversions' => (int) ( $row['conversions'] ?? 0 ),
					'aov'         => (float) ( $row['aov'] ?? 0.0 ),
				);
			}
		}
		return array(
			'impressions' => 0,
			'conversions' => 0,
			'aov'         => 0.0,
		);
	}

	/**
	 * 2-proportion z-test on conversion rate. Wald CI at 95%, expressed
	 * as a relative percentage of control's rate. Byte-for-byte the same
	 * math as Service\Checkout\Analytics::two_prop_lift.
	 *
	 * @param array{impressions: int, conversions: int} $treatment
	 * @param array{impressions: int, conversions: int} $control
	 * @return array{lift_pct: float, lower_pct: float, upper_pct: float, significant: bool}|null
	 */
	public static function two_prop_lift( array $treatment, array $control ): ?array {
		$n_t = (int) $treatment['impressions'];
		$n_c = (int) $control['impressions'];
		if ( 0 === $n_t || 0 === $n_c ) {
			return null;
		}
		$p_t = ( (int) $treatment['conversions'] ) / $n_t;
		$p_c = ( (int) $control['conversions'] ) / $n_c;
		if ( $p_c <= 0.0 ) {
			return null;
		}
		$lift    = ( $p_t - $p_c ) / $p_c;
		$se_diff = sqrt( ( $p_t * ( 1 - $p_t ) ) / $n_t + ( $p_c * ( 1 - $p_c ) ) / $n_c );
		$lower_d = ( $p_t - $p_c ) - self::Z_95 * $se_diff;
		$upper_d = ( $p_t - $p_c ) + self::Z_95 * $se_diff;
		$lower_p = ( $lower_d / $p_c ) * 100.0;
		$upper_p = ( $upper_d / $p_c ) * 100.0;
		return array(
			'lift_pct'    => $lift * 100.0,
			'lower_pct'   => $lower_p,
			'upper_pct'   => $upper_p,
			'significant' => $lower_p > 0 || $upper_p < 0,
		);
	}

	/**
	 * 95% CI on the AOV difference between arms. Uses the conservative
	 * Var(X) <= mean^2 estimate (wider-than-true CI) since we only roll
	 * up the per-arm mean. Null if either arm has fewer than 2
	 * conversions. Matches Service\Checkout\Analytics::aov_lift.
	 *
	 * @param array{conversions: int, aov: float} $treatment
	 * @param array{conversions: int, aov: float} $control
	 * @return array{aov_delta: float, lower_delta: float, upper_delta: float, significant: bool}|null
	 */
	public static function aov_lift( array $treatment, array $control ): ?array {
		$k_t = (int) $treatment['conversions'];
		$k_c = (int) $control['conversions'];
		if ( $k_t < 2 || $k_c < 2 ) {
			return null;
		}
		$a_t   = (float) $treatment['aov'];
		$a_c   = (float) $control['aov'];
		$delta = $a_t - $a_c;
		$se    = sqrt( ( $a_t * $a_t ) / $k_t + ( $a_c * $a_c ) / $k_c );
		$lower = $delta - self::Z_95 * $se;
		$upper = $delta + self::Z_95 * $se;
		return array(
			'aov_delta'   => $delta,
			'lower_delta' => $lower,
			'upper_delta' => $upper,
			'significant' => $lower > 0 || $upper < 0,
		);
	}
}
