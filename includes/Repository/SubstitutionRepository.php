<?php
/**
 * Repository for the mbawoo_substitutions table.
 *
 * One row per (job_id, product_id, substitute_product_id). The
 * builder produces up to TOP_K_PER_ITEM rows per product per job;
 * the repository persists them with bulk inserts.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Repository;

defined( 'ABSPATH' ) || exit;

final class SubstitutionRepository {

	/**
	 * The operator's per-pairing override, mirroring
	 * Opportunity.operatorStatus. ACTIVE pairings show on the storefront
	 * substitute widget + the public /v1/substitutions endpoint; DISMISSED
	 * pairings are suppressed from both surfaces but stay visible (greyed)
	 * in the admin so an operator can restore them.
	 */
	public const STATUS_ACTIVE    = 'active';
	public const STATUS_DISMISSED = 'dismissed';

	public function __construct(
		private readonly \wpdb $wpdb
	) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_substitutions';
	}

	/**
	 * Bulk-insert. Chunks at 500 rows to stay under MySQL's
	 * max_allowed_packet on shared hosts. Idempotent within a job_id:
	 * pre-deletes any existing rows for the job before insert (same
	 * pattern as RuleRepository).
	 *
	 * @param int $job_id
	 * @param array<int, array{
	 *   product_id: int,
	 *   substitute_product_id: int,
	 *   score: float,
	 *   context_overlap: float,
	 *   co_occurrence: float,
	 *   same_category: bool,
	 *   reason: string
	 * }> $rows
	 */
	public function insert_for_job( int $job_id, array $rows ): int {
		$this->delete_for_job( $job_id );
		if ( $rows === array() ) {
			return 0;
		}

		$total  = 0;
		$chunks = array_chunk( $rows, 500 );
		$table  = $this->table();
		foreach ( $chunks as $chunk ) {
			$placeholders = array();
			$values       = array();
			foreach ( $chunk as $r ) {
				$placeholders[] = '(%d, %d, %d, %f, %f, %f, %d, %s)';
				array_push(
					$values,
					$job_id,
					(int) $r['product_id'],
					(int) $r['substitute_product_id'],
					(float) $r['score'],
					(float) $r['context_overlap'],
					(float) $r['co_occurrence'],
					(bool) $r['same_category'] ? 1 : 0,
					(string) $r['reason']
				);
			}
			$sql      = "INSERT INTO {$table} ( job_id, product_id, substitute_product_id, score, context_overlap, co_occurrence, same_category, reason ) VALUES "
				. implode( ', ', $placeholders );
			$prepared = $this->wpdb->prepare( $sql, $values );
			$result   = $this->wpdb->query( $prepared );
			if ( false !== $result ) {
				$total += (int) $result;
			}
		}
		return $total;
	}

	/**
	 * Batch variant of top_for_product: returns top-k substitutes for
	 * MANY products in a single query, keyed by source product_id. Used
	 * by the feed builder to avoid one SELECT per product (N+1). The
	 * per-product ordering + top-k truncation match top_for_product
	 * exactly (ORDER BY score DESC, then the same k cap applied in PHP),
	 * so a caller gets the identical rows it would have gotten from k
	 * individual top_for_product() calls — just batched.
	 *
	 * @param int   $job_id
	 * @param int[] $product_ids
	 * @param int   $limit  per-product top-k
	 * @return array<int, array<int, array{
	 *   substitute_product_id: int,
	 *   score: float,
	 *   reason: string,
	 *   context_overlap: float,
	 *   co_occurrence: float,
	 *   same_category: bool
	 * }>>
	 */
	public function top_for_products( int $job_id, array $product_ids, int $limit ): array {
		$product_ids = array_values( array_unique( array_map( 'intval', $product_ids ) ) );
		if ( $product_ids === array() || $limit <= 0 ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );
		// Order by product then score so we can slice the top-k per
		// product in one in-PHP pass while preserving the same score-DESC
		// ranking top_for_product produces. product_id ASC in the outer
		// sort only groups rows; it doesn't affect each product's top-k.
		// operator_status = 'active' excludes operator-dismissed pairings
		// so the feed / storefront widget never surface a suppressed
		// substitute. The set of rows narrows; the per-row shape is
		// unchanged.
		$sql = "SELECT product_id, substitute_product_id, score, reason, context_overlap, co_occurrence, same_category
				FROM {$this->table()}
				WHERE job_id = %d
				  AND product_id IN ($placeholders)
				  AND operator_status = %s
				ORDER BY product_id ASC, score DESC";

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				$sql,
				array_merge( array( $job_id ), $product_ids, array( self::STATUS_ACTIVE ) )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$pid = (int) $row['product_id'];
			if ( isset( $out[ $pid ] ) && count( $out[ $pid ] ) >= $limit ) {
				continue; // already have this product's top-k
			}
			$out[ $pid ][] = array(
				'substitute_product_id' => (int) $row['substitute_product_id'],
				'score'                 => (float) $row['score'],
				'reason'                => (string) $row['reason'],
				'context_overlap'       => (float) $row['context_overlap'],
				'co_occurrence'         => (float) $row['co_occurrence'],
				'same_category'         => (bool) ( (int) $row['same_category'] ),
			);
		}
		return $out;
	}

	public function delete_for_job( int $job_id ): int {
		$result = $this->wpdb->delete(
			$this->table(),
			array( 'job_id' => $job_id ),
			array( '%d' )
		);
		return $result === false ? 0 : (int) $result;
	}

	/**
	 * Top-k substitutes for a product within the latest done job.
	 *
	 * @return array<int, array{
	 *   substitute_product_id: int,
	 *   score: float,
	 *   reason: string,
	 *   context_overlap: float,
	 *   co_occurrence: float,
	 *   same_category: bool
	 * }>
	 */
	public function top_for_product( int $job_id, int $product_id, int $limit ): array {
		// operator_status = 'active' excludes operator-dismissed pairings
		// so the public /v1/substitutions endpoint + the storefront
		// substitute widget never surface a suppressed substitute. The set
		// of rows narrows; the per-row shape is unchanged.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT substitute_product_id, score, reason, context_overlap, co_occurrence, same_category
				 FROM {$this->table()}
				 WHERE job_id = %d
				   AND product_id = %d
				   AND operator_status = %s
				 ORDER BY score DESC
				 LIMIT %d",
				$job_id,
				$product_id,
				self::STATUS_ACTIVE,
				$limit
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'substitute_product_id' => (int) $row['substitute_product_id'],
				'score'                 => (float) $row['score'],
				'reason'                => (string) $row['reason'],
				'context_overlap'       => (float) $row['context_overlap'],
				'co_occurrence'         => (float) $row['co_occurrence'],
				'same_category'         => (bool) ( (int) $row['same_category'] ),
			);
		}
		return $out;
	}

	/**
	 * The job_id of the most-recently-finished mining run, or 0 when no
	 * job has completed. The admin grid + the storefront/REST surfaces all
	 * read substitutions from this single latest-done job so the operator
	 * is acting on exactly the rows that are live.
	 */
	public function latest_done_job_id(): int {
		$jobs_table = $this->wpdb->prefix . 'mbawoo_jobs';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from trusted $wpdb->prefix; no user input.
		$id = $this->wpdb->get_var(
			"SELECT job_id FROM {$jobs_table} WHERE status = 'done' ORDER BY finished_at DESC LIMIT 1"
		);
		return $id === null ? 0 : (int) $id;
	}

	/**
	 * Admin grid rows for one job: every (source -> substitute) pairing,
	 * INCLUDING operator-dismissed ones, so the operator can see + restore
	 * suppressed pairings. Ordered by source product then score DESC so
	 * each source product's top substitutes read together (the same
	 * grouping the read-only grid showed). Optionally filtered to a single
	 * operator_status ('active' / 'dismissed') for the status views.
	 *
	 * @param int    $job_id
	 * @param int    $limit
	 * @param int    $offset
	 * @param string $status_filter '' for all, or STATUS_ACTIVE / STATUS_DISMISSED
	 * @return array<int, array<string, mixed>>
	 */
	public function list_for_admin( int $job_id, int $limit, int $offset, string $status_filter = '' ): array {
		if ( $job_id <= 0 ) {
			return array();
		}
		$where = 'job_id = %d';
		$args  = array( $job_id );
		if ( $status_filter === self::STATUS_ACTIVE || $status_filter === self::STATUS_DISMISSED ) {
			$where .= ' AND operator_status = %s';
			$args[] = $status_filter;
		}
		$args[] = max( 1, $limit );
		$args[] = max( 0, $offset );
		$sql    = "SELECT substitution_id, job_id, product_id, substitute_product_id, score, reason, context_overlap, co_occurrence, same_category, operator_status
				FROM {$this->table()}
				WHERE {$where}
				ORDER BY product_id ASC, score DESC
				LIMIT %d OFFSET %d";
		$rows   = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $args ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count of pairings for one job, optionally narrowed to a status. Used
	 * for the list-table pagination + the status-filter view links.
	 */
	public function count_for_admin( int $job_id, string $status_filter = '' ): int {
		if ( $job_id <= 0 ) {
			return 0;
		}
		$where = 'job_id = %d';
		$args  = array( $job_id );
		if ( $status_filter === self::STATUS_ACTIVE || $status_filter === self::STATUS_DISMISSED ) {
			$where .= ' AND operator_status = %s';
			$args[] = $status_filter;
		}
		$sql = "SELECT COUNT(*) FROM {$this->table()} WHERE {$where}";
		return (int) $this->wpdb->get_var( $this->wpdb->prepare( $sql, $args ) );
	}

	/**
	 * Flip a single pairing's operator_status (dismiss / restore), the
	 * per-row equivalent of OpportunityRepository::set_dismissed. Returns
	 * true when a row was changed. Bumps the storefront/REST recommendation
	 * caches so the suppression (or restore) is visible immediately rather
	 * than after the warm-cache TTL.
	 */
	public function set_status( int $substitution_id, string $status ): bool {
		$status  = self::normalize_status( $status );
		$result  = $this->wpdb->update(
			$this->table(),
			array( 'operator_status' => $status ),
			array( 'substitution_id' => $substitution_id ),
			array( '%s' ),
			array( '%d' )
		);
		$changed = is_int( $result ) && $result > 0;
		if ( $changed ) {
			\MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver::flush_recommendation_cache();
		}
		return $changed;
	}

	/**
	 * Bulk dismiss / restore a set of pairings by flipping operator_status
	 * over an IN () clause, mirroring
	 * OpportunityRepository::bulk_set_dismissed. Returns the number of rows
	 * changed. Empty / all-invalid id lists short-circuit with no query.
	 *
	 * @param int[] $substitution_ids
	 */
	public function bulk_set_status( array $substitution_ids, string $status ): int {
		$ids = $this->normalize_ids( $substitution_ids );
		if ( $ids === array() ) {
			return 0;
		}
		$status       = self::normalize_status( $status );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = "UPDATE {$this->table()}
			SET operator_status = %s
			WHERE substitution_id IN ({$placeholders})";
		$args         = array_merge( array( $status ), $ids );
		$updated      = $this->wpdb->query( $this->wpdb->prepare( $sql, $args ) );
		// operator_status gates which pairings the storefront / REST return,
		// so a successful flip must drop the warm caches (shared generation
		// salt covers both surfaces).
		if ( is_int( $updated ) && $updated > 0 ) {
			\MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver::flush_recommendation_cache();
		}
		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Rows for a CSV export of the selected pairings. Returns the raw
	 * source/substitute product ids + score + reason + status for the given
	 * substitution_ids (any status), in the admin grid's order. The page
	 * resolves SKUs from the product ids when writing the CSV.
	 *
	 * @param int[] $substitution_ids
	 * @return array<int, array{substitution_id:int, product_id:int, substitute_product_id:int, score:float, reason:string, operator_status:string}>
	 */
	public function export_rows( array $substitution_ids ): array {
		$ids = $this->normalize_ids( $substitution_ids );
		if ( $ids === array() ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = "SELECT substitution_id, product_id, substitute_product_id, score, reason, operator_status
				FROM {$this->table()}
				WHERE substitution_id IN ({$placeholders})
				ORDER BY product_id ASC, score DESC";
		$rows         = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $ids ), ARRAY_A );
		$out          = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'substitution_id'       => (int) $row['substitution_id'],
				'product_id'            => (int) $row['product_id'],
				'substitute_product_id' => (int) $row['substitute_product_id'],
				'score'                 => (float) $row['score'],
				'reason'                => (string) $row['reason'],
				'operator_status'       => (string) $row['operator_status'],
			);
		}
		return $out;
	}

	/**
	 * Coerce a status string to one of the two valid values, defaulting to
	 * 'active' for anything unrecognized so a bad action name can never
	 * write an out-of-vocabulary status.
	 */
	private static function normalize_status( string $status ): string {
		return $status === self::STATUS_DISMISSED ? self::STATUS_DISMISSED : self::STATUS_ACTIVE;
	}

	/**
	 * Coerce a raw id list (often straight off a $_POST array) into a
	 * de-duplicated list of positive ints. Anything non-numeric or <= 0 is
	 * dropped so the IN () clause can never be fed garbage. Mirrors
	 * OpportunityRepository::normalize_ids.
	 *
	 * @param int[]|string[] $ids
	 * @return int[]
	 */
	private function normalize_ids( array $ids ): array {
		$clean = array();
		foreach ( $ids as $id ) {
			$int = (int) $id;
			if ( $int > 0 ) {
				$clean[ $int ] = $int;
			}
		}
		return array_values( $clean );
	}
}
