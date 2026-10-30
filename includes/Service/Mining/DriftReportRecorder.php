<?php
/**
 * Drift-report writer + reader.
 *
 * Replaces the transient-only stopgap {@see DriftAutoTrigger} documents by
 * persisting every recorded local-vs-hosted comparison into the
 * wp_mbawoo_reports_drift_report table. It listens on the existing
 * `mbawoo_mining_drift_report` action DriftAutoTrigger already fires
 * ($site_key, $report, $divergence, $alerted), so no change to the
 * trigger is needed.
 *
 * Two admin surfaces read this one table:
 *   - the Drift alerts page lists rows whose divergence exceeds the 20%
 *     alert threshold (DriftAutoTrigger::DRIFT_ALERT_THRESHOLD);
 *   - the Hosted mining page's "Latest drift report" card reads the most
 *     recent row regardless of divergence.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Mining;

defined( 'ABSPATH' ) || exit;

final class DriftReportRecorder {

	public function __construct( private readonly \wpdb $wpdb ) {}

	public function register_hooks(): void {
		add_action( 'mbawoo_mining_drift_report', array( $this, 'on_drift_report' ), 10, 4 );
	}

	/**
	 * Persist a drift comparison from the action payload. Never throws.
	 *
	 * @param string             $site_key   Ignored (single-tenant WC).
	 * @param array<string, int> $report     compare() breakdown counts.
	 * @param float              $divergence Normalized 0..1 divergence.
	 * @param bool               $alerted    Whether it crossed the threshold.
	 */
	public function on_drift_report( string $site_key, array $report, float $divergence, bool $alerted ): void {
		try {
			$this->record( $report, $divergence );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- telemetry must never break a mining run.
			// Swallowed: the pages carry neutral empty states.
		}
	}

	/**
	 * Insert one drift-report row. Public so a call site (or a unit test)
	 * can persist a comparison directly.
	 *
	 * @param array<string, int> $report compare() breakdown counts.
	 */
	public function record( array $report, float $divergence ): void {
		$shared      = max( 0, (int) ( $report['sharedItemsets'] ?? 0 ) );
		$local_only  = max( 0, (int) ( $report['localOnly'] ?? 0 ) );
		$hosted_only = max( 0, (int) ( $report['hostedOnly'] ?? 0 ) );
		$top_k       = max( 0, (int) ( $report['topKDifference'] ?? 0 ) );

		$this->wpdb->insert(
			$this->wpdb->prefix . 'mbawoo_reports_drift_report',
			array(
				'shared_itemsets'  => $shared,
				'local_only'       => $local_only,
				'hosted_only'      => $hosted_only,
				'top_k_difference' => $top_k,
				'divergence_total' => max( 0.0, min( 1.0, $divergence ) ),
				'rule_summary'     => self::build_summary( $shared, $local_only, $hosted_only, $top_k ),
				'recorded_at'      => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%d', '%d', '%f', '%s', '%s' )
		);
	}

	/**
	 * Alerts above the 20% divergence threshold, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function recent_alerts( int $limit = 50 ): array {
		$limit = max( 1, min( 200, $limit ) );
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT recorded_at, divergence_total, rule_summary
				 FROM %i WHERE divergence_total > %f
				 ORDER BY recorded_at DESC, id DESC LIMIT %d',
				$this->wpdb->prefix . 'mbawoo_reports_drift_report',
				DriftAutoTrigger::DRIFT_ALERT_THRESHOLD,
				$limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The most recent drift report, regardless of divergence, for the
	 * Hosted mining page card. Null when none has been recorded.
	 *
	 * @return array<string, mixed>|null
	 */
	public function latest_report(): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT shared_itemsets, local_only, hosted_only, top_k_difference, divergence_total, rule_summary, recorded_at
				 FROM %i ORDER BY recorded_at DESC, id DESC LIMIT 1',
				$this->wpdb->prefix . 'mbawoo_reports_drift_report'
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Human-readable breakdown line, mirroring the Shopify buildSummary:
	 * "3 local-only, 2 hosted-only, 1 rank swaps"; falls back to
	 * "shared=N" when every divergence bucket is empty.
	 */
	public static function build_summary( int $shared, int $local_only, int $hosted_only, int $top_k ): string {
		$parts = array();
		if ( $local_only > 0 ) {
			$parts[] = sprintf( '%d local-only', $local_only );
		}
		if ( $hosted_only > 0 ) {
			$parts[] = sprintf( '%d hosted-only', $hosted_only );
		}
		if ( $top_k > 0 ) {
			$parts[] = sprintf( '%d rank swaps', $top_k );
		}
		if ( $parts === array() ) {
			return sprintf( 'shared=%d', $shared );
		}
		return implode( ', ', $parts );
	}
}
