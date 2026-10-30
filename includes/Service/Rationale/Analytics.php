<?php
/**
 * Rationale A/B + i18n analytics aggregation queries.
 *
 * Ported from packages/shopify/app/services/rationale/analytics.server.ts
 * (#12 Phase 2B, multi-platform parity).
 *
 * Three rollups:
 *   1. arm_summary  - impressions, conversions, conversion rate, AOV,
 *                     lift % with 95% CI per arm.
 *   2. top_converting_rationales - sentence text ranked by conversion
 *                     count for the window.
 *   3. locale_breakdown - impressions + conversions per locale.
 *
 * z-test math: pooled-variance two-proportion form, 95% CI on the
 * absolute conversion-rate difference (z* = 1.96). Same as the TS port.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Rationale;

defined( 'ABSPATH' ) || exit;

final class Analytics {

	public function __construct(
		private readonly \wpdb $wpdb
	) {}

	private function imp_table(): string {
		return $this->wpdb->prefix . 'mbawoo_rationale_impression';
	}
	private function conv_table(): string {
		return $this->wpdb->prefix . 'mbawoo_rationale_conversion';
	}
	private function exp_table(): string {
		return $this->wpdb->prefix . 'mbawoo_rationale_experiment';
	}

	/**
	 * Per-arm summary for a date window.
	 *
	 * @return array{
	 *   arms: list<array{arm_id: string, impressions: int, conversions: int, conversion_rate: float, aov: float}>,
	 *   lift: array{relative: float, absolute: float, ci95_lower: float, ci95_upper: float}|null
	 * }
	 */
	public function get_arm_summary( string $since, string $until ): array {
		$imp_rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT arm_id, COUNT(*) AS c
				 FROM {$this->imp_table()}
				 WHERE impressed_at >= %s AND impressed_at < %s
				 GROUP BY arm_id",
				$since,
				$until
			),
			ARRAY_A
		) ?: array();

		$conv_rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT arm_id, line_item_value
				 FROM {$this->conv_table()}
				 WHERE converted_at >= %s AND converted_at < %s",
				$since,
				$until
			),
			ARRAY_A
		) ?: array();

		$imp_by_arm = array();
		foreach ( $imp_rows as $r ) {
			$imp_by_arm[ (string) $r['arm_id'] ] = (int) $r['c'];
		}

		$conv_by_arm = array();
		foreach ( $conv_rows as $r ) {
			$arm = (string) $r['arm_id'];
			if ( ! isset( $conv_by_arm[ $arm ] ) ) {
				$conv_by_arm[ $arm ] = array(
					'count' => 0,
					'sum'   => 0.0,
				);
			}
			$conv_by_arm[ $arm ]['count'] += 1;
			$conv_by_arm[ $arm ]['sum']   += (float) $r['line_item_value'];
		}

		$all_arms = array_unique( array_merge( array_keys( $imp_by_arm ), array_keys( $conv_by_arm ) ) );
		sort( $all_arms );

		$arms = array();
		foreach ( $all_arms as $arm_id ) {
			$impressions = $imp_by_arm[ $arm_id ] ?? 0;
			$conv        = $conv_by_arm[ $arm_id ] ?? array(
				'count' => 0,
				'sum'   => 0.0,
			);
			$arms[]      = array(
				'arm_id'          => $arm_id,
				'impressions'     => $impressions,
				'conversions'     => $conv['count'],
				'conversion_rate' => $impressions > 0 ? $conv['count'] / $impressions : 0.0,
				'aov'             => $conv['count'] > 0 ? $conv['sum'] / $conv['count'] : 0.0,
			);
		}

		// Lift block: need both treatment and control rows with impressions.
		$exp = $this->wpdb->get_row(
			"SELECT treatment_arm, control_arm
			 FROM {$this->exp_table()}
			 LIMIT 1",
			ARRAY_A
		);

		$lift = null;
		if ( is_array( $exp ) ) {
			$treatment = self::find_arm( $arms, (string) $exp['treatment_arm'] );
			$control   = self::find_arm( $arms, (string) $exp['control_arm'] );
			if ( null !== $treatment && null !== $control && $treatment['impressions'] > 0 && $control['impressions'] > 0 ) {
				$lift = self::compute_lift( $treatment, $control );
			}
		}

		return array(
			'arms' => $arms,
			'lift' => $lift,
		);
	}

	/**
	 * Two-proportion z-test on conversion rates. Pooled-variance form,
	 * 95% CI (z* = 1.96). Exposed for unit tests.
	 *
	 * @param array{impressions: int, conversions: int} $treatment
	 * @param array{impressions: int, conversions: int} $control
	 * @return array{relative: float, absolute: float, ci95_lower: float, ci95_upper: float}
	 */
	public static function compute_lift( array $treatment, array $control ): array {
		$p_t      = $treatment['conversions'] / $treatment['impressions'];
		$p_c      = $control['conversions'] / $control['impressions'];
		$absolute = $p_t - $p_c;
		$relative = $p_c > 0 ? $absolute / $p_c : 0.0;

		$pooled = ( $treatment['conversions'] + $control['conversions'] )
			/ ( $treatment['impressions'] + $control['impressions'] );
		$se     = sqrt(
			$pooled * ( 1 - $pooled ) *
			( 1.0 / $treatment['impressions'] + 1.0 / $control['impressions'] )
		);
		$margin = 1.96 * $se;
		return array(
			'relative'   => $relative,
			'absolute'   => $absolute,
			'ci95_lower' => $absolute - $margin,
			'ci95_upper' => $absolute + $margin,
		);
	}

	/**
	 * Top-converting rationales ranked by conversion count.
	 *
	 * @return list<array{sentence: string, product_a_id: int, product_b_id: int, locale: string, conversions: int}>
	 */
	public function get_top_converting_rationales( string $since, string $until, int $limit = 20 ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT c.product_a_id, c.product_b_id, COUNT(*) AS cnt,
				        (
				          SELECT i2.sentence FROM {$this->imp_table()} i2
				           WHERE i2.product_a_id = c.product_a_id
				             AND i2.product_b_id = c.product_b_id
				           ORDER BY i2.impressed_at DESC LIMIT 1
				        ) AS sentence,
				        (
				          SELECT i3.locale FROM {$this->imp_table()} i3
				           WHERE i3.product_a_id = c.product_a_id
				             AND i3.product_b_id = c.product_b_id
				           ORDER BY i3.impressed_at DESC LIMIT 1
				        ) AS locale
				 FROM {$this->conv_table()} c
				 WHERE c.converted_at >= %s AND c.converted_at < %s
				 GROUP BY c.product_a_id, c.product_b_id
				 ORDER BY cnt DESC
				 LIMIT %d",
				$since,
				$until,
				$limit
			),
			ARRAY_A
		) ?: array();

		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'sentence'     => (string) ( $r['sentence'] ?? '' ),
				'product_a_id' => (int) $r['product_a_id'],
				'product_b_id' => (int) $r['product_b_id'],
				'locale'       => (string) ( $r['locale'] ?? 'en' ),
				'conversions'  => (int) $r['cnt'],
			);
		}
		return $out;
	}

	/**
	 * Impressions + conversions rolled up by locale.
	 *
	 * @return list<array{locale: string, impressions: int, conversions: int, conversion_rate: float}>
	 */
	public function get_locale_breakdown( string $since, string $until ): array {
		$imps = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT locale, COUNT(*) AS c
				 FROM {$this->imp_table()}
				 WHERE impressed_at >= %s AND impressed_at < %s
				 GROUP BY locale",
				$since,
				$until
			),
			ARRAY_A
		) ?: array();

		$convs = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT (
				   SELECT i.locale FROM {$this->imp_table()} i
				    WHERE i.session_id = c.session_id
				      AND i.product_a_id = c.product_a_id
				      AND i.product_b_id = c.product_b_id
				    ORDER BY i.impressed_at DESC LIMIT 1
				 ) AS locale, COUNT(*) AS cnt
				 FROM {$this->conv_table()} c
				 WHERE c.converted_at >= %s AND c.converted_at < %s
				 GROUP BY locale",
				$since,
				$until
			),
			ARRAY_A
		) ?: array();

		$imp_by_locale = array();
		foreach ( $imps as $r ) {
			$imp_by_locale[ (string) $r['locale'] ] = (int) $r['c'];
		}
		$conv_by_locale = array();
		foreach ( $convs as $r ) {
			$loc                    = (string) ( $r['locale'] ?? 'en' );
			$conv_by_locale[ $loc ] = (int) $r['cnt'];
		}
		$locales = array_unique( array_merge( array_keys( $imp_by_locale ), array_keys( $conv_by_locale ) ) );

		$out = array();
		foreach ( $locales as $loc ) {
			$impressions = $imp_by_locale[ $loc ] ?? 0;
			$conversions = $conv_by_locale[ $loc ] ?? 0;
			$out[]       = array(
				'locale'          => $loc,
				'impressions'     => $impressions,
				'conversions'     => $conversions,
				'conversion_rate' => $impressions > 0 ? $conversions / $impressions : 0.0,
			);
		}
		usort( $out, static fn( $a, $b ) => $b['impressions'] <=> $a['impressions'] );
		return $out;
	}

	/**
	 * @param list<array<string, mixed>> $arms
	 * @return array{impressions: int, conversions: int}|null
	 */
	private static function find_arm( array $arms, string $arm_id ): ?array {
		foreach ( $arms as $a ) {
			if ( $a['arm_id'] === $arm_id ) {
				return array(
					'impressions' => $a['impressions'],
					'conversions' => $a['conversions'],
				);
			}
		}
		return null;
	}
}
