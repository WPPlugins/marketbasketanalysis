<?php
/**
 * Drift auto-trigger - WC port of #26 Wave 2.
 *
 * Hooked into the wp_cron mining-job-complete handler. When a shop has
 * hosted HUI enabled, we run the local FP-growth path on the same
 * dataset, call compare(), and persist a DriftReport row. If divergence
 * > 20% we surface a row in the existing admin drift dashboard.
 *
 * Email alerting is INTENTIONALLY SKIPPED in this port - replicating
 * per-platform email infra is scope creep; the dashboard is the
 * merchant-facing channel until a unified notification service lands.
 *
 * WC has no `mbawoo_drift_report` postmeta / custom table yet; the
 * persistence call writes to a single transient + an action hook so
 * downstream code can pick it up without this class hard-coding a
 * schema. A follow-up will replace the transient with a real table.
 *
 * Frequency cap: at most one DriftReport per site per 7 days. Lives
 * here rather than in the cron handler so a manual admin click can
 * still bypass it.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Mining;

use MarketBasketAnalysis\WooCommerce\FeatureFlags;

defined( 'ABSPATH' ) || exit;

final class DriftAutoTrigger {

	public const DRIFT_CAP_SECONDS     = 7 * 24 * 60 * 60;
	public const DRIFT_ALERT_THRESHOLD = 0.2;

	private const TRANSIENT_PREFIX = 'mbawoo_drift_last_run_';

	/**
	 * Pure comparator. Returns the {shared, localOnly, hostedOnly,
	 * topKDifference} counts.
	 *
	 * @param array<int, array{items: array<int, string>, utility_rank?: int}> $local_result
	 * @param array<int, array{items: array<int, string>, utility_rank?: int}> $hosted_result
	 * @return array{sharedItemsets: int, localOnly: int, hostedOnly: int, topKDifference: int}
	 */
	public static function compare( array $local_result, array $hosted_result ): array {
		$local_by_key  = array();
		$hosted_by_key = array();

		foreach ( $local_result as $idx => $row ) {
			$key                  = self::key_of( $row['items'] ?? array() );
			$local_by_key[ $key ] = isset( $row['utility_rank'] ) ? (int) $row['utility_rank'] : $idx + 1;
		}
		foreach ( $hosted_result as $idx => $row ) {
			$key                   = self::key_of( $row['items'] ?? array() );
			$hosted_by_key[ $key ] = isset( $row['utility_rank'] ) ? (int) $row['utility_rank'] : $idx + 1;
		}

		$shared      = 0;
		$local_only  = 0;
		$hosted_only = 0;
		$top_k_diff  = 0;

		foreach ( $local_by_key as $key => $local_rank ) {
			if ( ! isset( $hosted_by_key[ $key ] ) ) {
				++$local_only;
				continue;
			}
			++$shared;
			if ( $hosted_by_key[ $key ] !== $local_rank ) {
				++$top_k_diff;
			}
		}
		foreach ( $hosted_by_key as $key => $hosted_rank ) {
			if ( ! isset( $local_by_key[ $key ] ) ) {
				++$hosted_only;
			}
		}

		return array(
			'sharedItemsets' => $shared,
			'localOnly'      => $local_only,
			'hostedOnly'     => $hosted_only,
			'topKDifference' => $top_k_diff,
		);
	}

	/**
	 * Run compare() + record the result if the 7-day cap allows.
	 * Returns the structured outcome the caller can log.
	 *
	 * @param array<int, array{items: array<int, string>, utility_rank?: int}> $local_result
	 * @param array<int, array{items: array<int, string>, utility_rank?: int}> $hosted_result
	 * @return array{recorded: bool, report?: array<string, int>, divergenceTotal?: float, alerted: bool, suppressedUntil?: int}
	 */
	public function maybe_record_drift(
		string $site_key,
		array $local_result,
		array $hosted_result,
		?int $now = null
	): array {
		if ( ! FeatureFlags::drift_alerts_enabled() ) {
			return array(
				'recorded' => false,
				'alerted'  => false,
			);
		}
		$now ??= time();

		$last = $this->last_run_at( $site_key );
		if ( $last > 0 && ( $now - $last ) < self::DRIFT_CAP_SECONDS ) {
			return array(
				'recorded'        => false,
				'alerted'         => false,
				'suppressedUntil' => $last + self::DRIFT_CAP_SECONDS,
			);
		}

		$report     = self::compare( $local_result, $hosted_result );
		$divergence = self::compute_divergence( $report );
		$alerted    = $divergence > self::DRIFT_ALERT_THRESHOLD;

		// Persistence: write a transient so the absence of a custom
		// table doesn't block the call site, AND fire an action hook
		// so the admin dashboard can pick up the latest report.
		// Follow-up will swap the transient for a proper $wpdb write.
		$this->mark_run( $site_key, $now );
		if ( function_exists( 'do_action' ) ) {
			\do_action(
				'mbawoo_mining_drift_report',
				$site_key,
				$report,
				$divergence,
				$alerted
			);
		}

		return array(
			'recorded'        => true,
			'report'          => $report,
			'divergenceTotal' => $divergence,
			'alerted'         => $alerted,
		);
	}

	/* --------------------------------------------------------- */

	/**
	 * @param array<string, int> $report
	 */
	private static function compute_divergence( array $report ): float {
		$union = ( $report['sharedItemsets'] ?? 0 )
			+ ( $report['localOnly'] ?? 0 )
			+ ( $report['hostedOnly'] ?? 0 );
		if ( $union <= 0 ) {
			return 0.0;
		}
		$numerator = ( $report['localOnly'] ?? 0 )
			+ ( $report['hostedOnly'] ?? 0 )
			+ ( $report['topKDifference'] ?? 0 );
		$v         = $numerator / $union;
		if ( ! is_finite( $v ) ) {
			return 0.0;
		}
		return max( 0.0, min( 1.0, $v ) );
	}

	private function last_run_at( string $site_key ): int {
		if ( ! function_exists( 'get_transient' ) ) {
			return 0;
		}
		$val = \get_transient( self::TRANSIENT_PREFIX . md5( $site_key ) );
		return is_numeric( $val ) ? (int) $val : 0;
	}

	private function mark_run( string $site_key, int $ts ): void {
		if ( ! function_exists( 'set_transient' ) ) {
			return;
		}
		\set_transient(
			self::TRANSIENT_PREFIX . md5( $site_key ),
			$ts,
			self::DRIFT_CAP_SECONDS
		);
	}

	/**
	 * @param array<int, string> $items
	 */
	private static function key_of( array $items ): string {
		$copy = $items;
		sort( $copy );
		return implode( '', $copy );
	}
}
