<?php
/**
 * CRUD over wp_mbawoo_jobs. The thinnest possible repository — just
 * enough to keep `$wpdb` calls out of the engine/runner code.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Repository;

use MarketBasketAnalysis\WooCommerce\Mining\MiningConfig;
use MarketBasketAnalysis\WooCommerce\Mining\MiningMetrics;

defined( 'ABSPATH' ) || exit;

final class JobRepository {

	public const STATUS_QUEUED  = 'queued';
	public const STATUS_RUNNING = 'running';
	public const STATUS_DONE    = 'done';
	public const STATUS_FAILED  = 'failed';

	public function __construct( private readonly \wpdb $wpdb ) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_jobs';
	}

	/**
	 * Create a fresh job row. Returns the new job_id, or 0 on failure.
	 *
	 * @param array{
	 *   engine: string,
	 *   window_days: int,
	 *   min_support: float,
	 *   min_confidence: float,
	 *   min_lift: float,
	 *   max_itemset_size: int,
	 *   max_rules: int
	 * } $args
	 */
	public function create( array $args ): int {
		$inserted = $this->wpdb->insert(
			$this->table(),
			array(
				'engine'           => $args['engine'],
				'status'           => self::STATUS_QUEUED,
				'window_days'      => $args['window_days'],
				'min_support'      => $args['min_support'],
				'min_confidence'   => $args['min_confidence'],
				'min_lift'         => $args['min_lift'],
				'max_itemset_size' => $args['max_itemset_size'],
				'max_rules'        => $args['max_rules'],
			),
			array( '%s', '%s', '%d', '%f', '%f', '%f', '%d', '%d' )
		);
		return $inserted ? (int) $this->wpdb->insert_id : 0;
	}

	public function mark_running( int $job_id ): bool {
		// Atomic-claim semantics: only flip from queued → running.
		// Concurrent dispatchers can't both claim the same job.
		$updated = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table()}
				 SET status = %s, started_at = %s
				 WHERE job_id = %d AND status = %s",
				self::STATUS_RUNNING,
				current_time( 'mysql', true ),
				$job_id,
				self::STATUS_QUEUED
			)
		);
		return (int) $updated === 1;
	}

	/**
	 * Record the best-effort denominator for the live progress bar: the
	 * number of transactions the run will process. Written once, right
	 * after the extract stage, so the Jobs-page poller can render a
	 * determinate bar. Mirrors the BigCommerce MiningJob.totalOrders
	 * write. Best-effort: a write failure leaves the column at 0 and the
	 * bar renders indeterminate.
	 */
	public function set_total_transactions( int $job_id, int $total ): void {
		$this->wpdb->update(
			$this->table(),
			array( 'total_transactions' => max( 0, $total ) ),
			array( 'job_id' => $job_id ),
			array( '%d' ),
			array( '%d' )
		);
	}

	/**
	 * Advance the live progress counter as the run moves through its
	 * stages. Mirrors the BigCommerce MiningJob.processedOrders write
	 * inside runJob. Clamped to >= 0; callers tick it up monotonically.
	 */
	public function set_processed_transactions( int $job_id, int $processed ): void {
		$this->wpdb->update(
			$this->table(),
			array( 'processed_transactions' => max( 0, $processed ) ),
			array( 'job_id' => $job_id ),
			array( '%d' ),
			array( '%d' )
		);
	}

	/**
	 * Lightweight progress snapshot for the Jobs-page AJAX poller. Only
	 * the columns the progress panel needs, so the poll stays cheap even
	 * at a 2s cadence. Returns null when the job id is unknown.
	 *
	 * @return array{
	 *   status: string,
	 *   total: int,
	 *   processed: int,
	 *   rules_emitted: int,
	 *   transactions_analyzed: int,
	 *   error_message: string
	 * }|null
	 */
	public function get_progress( int $job_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT status, total_transactions, processed_transactions,
						rules_emitted, transactions_analyzed, error_message
				 FROM {$this->table()} WHERE job_id = %d",
				$job_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'status'                => (string) ( $row['status'] ?? '' ),
			'total'                 => (int) ( $row['total_transactions'] ?? 0 ),
			'processed'             => (int) ( $row['processed_transactions'] ?? 0 ),
			'rules_emitted'         => (int) ( $row['rules_emitted'] ?? 0 ),
			'transactions_analyzed' => (int) ( $row['transactions_analyzed'] ?? 0 ),
			'error_message'         => (string) ( $row['error_message'] ?? '' ),
		);
	}

	public function mark_done( int $job_id, MiningMetrics $metrics, int $runtime_ms ): void {
		$this->wpdb->update(
			$this->table(),
			array(
				'status'                => self::STATUS_DONE,
				'finished_at'           => current_time( 'mysql', true ),
				'rules_emitted'         => $metrics->rules_emitted,
				'transactions_analyzed' => $metrics->transactions_analyzed,
				'runtime_ms'            => $runtime_ms,
			),
			array( 'job_id' => $job_id ),
			array( '%s', '%s', '%d', '%d', '%d' ),
			array( '%d' )
		);
	}

	public function mark_failed( int $job_id, string $error ): void {
		// Truncate the error message defensively so a 50KB stack
		// trace doesn't bloat the row.
		$error = mb_substr( $error, 0, 5000 );
		$this->wpdb->update(
			$this->table(),
			array(
				'status'        => self::STATUS_FAILED,
				'finished_at'   => current_time( 'mysql', true ),
				'error_message' => $error,
			),
			array( 'job_id' => $job_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	public function get( int $job_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table()} WHERE job_id = %d",
				$job_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Friendly creation-rank for a job ("Job #N"), counting how many
	 * jobs were created on or before this one (oldest = 1, newest =
	 * highest). Mirrors the rank the Jobs list table renders so the
	 * post-run notice and the grid agree on a job's number. Returns 0
	 * when the job id is unknown.
	 */
	public function seq_for( int $job_id ): int {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT created_at FROM {$this->table()} WHERE job_id = %d",
				$job_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return 0;
		}
		$created_at = (string) ( $row['created_at'] ?? '' );
		// Rank by creation, breaking ties on the monotonic auto-increment
		// id so the count matches the list table's ORDER BY exactly.
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table()}
				 WHERE created_at < %s
				    OR ( created_at = %s AND job_id <= %d )",
				$created_at,
				$created_at,
				$job_id
			)
		);
	}

	/**
	 * True when the most recent run (of any status) failed. The screens
	 * keep showing the run before it, and say so.
	 */
	public function latest_run_failed(): bool {
		$status = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT status FROM %i ORDER BY job_id DESC LIMIT 1',
				$this->table()
			)
		);
		return self::STATUS_FAILED === (string) $status;
	}

	/**
	 * True when at least one mining job has finished successfully. Used by
	 * the admin empty-state to distinguish "no job has run yet" from "a job
	 * ran but surfaced none of this", mirroring the BigCommerce
	 * jobs.length === 0 vs ran-empty gate.
	 */
	public function has_completed_job(): bool {
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table()} WHERE status = %s",
				self::STATUS_DONE
			)
		);
		return (int) $count > 0;
	}

	/**
	 * True when a job is queued or already running. The order-velocity
	 * auto-trigger checks this so it never stacks a second run on top of an
	 * in-flight one, matching the BigCommerce "no job already in flight"
	 * condition the webhook handler enforces.
	 */
	public function has_job_in_flight(): bool {
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table()} WHERE status IN ( %s, %s )",
				self::STATUS_QUEUED,
				self::STATUS_RUNNING
			)
		);
		return (int) $count > 0;
	}

	/**
	 * The finished_at timestamp (UTC MySQL datetime) of the most-recent
	 * completed job, or null when no job has finished yet. The order-velocity
	 * trigger counts new completed orders created after this instant to
	 * decide whether enough have accumulated since the last run.
	 */
	public function last_completed_finished_at(): ?string {
		$value = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT finished_at FROM {$this->table()}
				 WHERE status = %s AND finished_at IS NOT NULL
				 ORDER BY finished_at DESC LIMIT 1",
				self::STATUS_DONE
			)
		);
		if ( $value === null || $value === '' ) {
			return null;
		}
		return (string) $value;
	}

	public function to_config( array $row ): MiningConfig {
		return new MiningConfig(
			(int) $row['job_id'],
			(int) $row['window_days'],
			(int) $row['max_itemset_size'],
			(float) $row['min_support'],
			(float) $row['min_confidence'],
			(float) $row['min_lift'],
			(int) $row['max_rules']
		);
	}
}
