<?php
/**
 * CRUD over wp_mbawoo_opportunities. Opportunities are promoted rules:
 * scored, classified (bundle / cross_sell), and shown to operators
 * in the admin.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Repository;

defined( 'ABSPATH' ) || exit;

final class OpportunityRepository {

	private const CHUNK_SIZE = 500;

	public const ACTION_BUNDLE     = 'bundle';
	public const ACTION_CROSS_SELL = 'cross_sell';

	public const STATUS_PROPOSED  = 'proposed';
	public const STATUS_APPROVED  = 'approved';
	public const STATUS_DISMISSED = 'dismissed';

	public function __construct( private readonly \wpdb $wpdb ) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_opportunities';
	}

	/**
	 * @param array<int, array{rule_id: int, action: string, score: float, estimated_profit: float}> $opportunities
	 */
	public function insert_for_job( int $job_id, array $opportunities ): int {
		if ( $opportunities === array() ) {
			return 0;
		}
		$inserted = 0;
		foreach ( array_chunk( $opportunities, self::CHUNK_SIZE ) as $chunk ) {
			$placeholders = array();
			$values       = array();
			foreach ( $chunk as $opp ) {
				$placeholders[] = '(%d, %d, %s, %f, %f, %s)';
				array_push(
					$values,
					$job_id,
					(int) $opp['rule_id'],
					(string) $opp['action'],
					(float) $opp['score'],
					(float) $opp['estimated_profit'],
					self::STATUS_PROPOSED
				);
			}
			$sql    = "INSERT INTO {$this->table()}
				(job_id, rule_id, action, score, estimated_profit, status)
				VALUES " . implode( ', ', $placeholders );
			$result = $this->wpdb->query( $this->wpdb->prepare( $sql, $values ) );
			if ( is_int( $result ) || is_string( $result ) ) {
				$inserted += (int) $result;
			}
		}
		return $inserted;
	}

	public function delete_for_job( int $job_id ): void {
		$this->wpdb->delete( $this->table(), array( 'job_id' => $job_id ), array( '%d' ) );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	/**
	 * Latest done job's id, the scope for every merchant-facing read.
	 * Without this scope the grid aggregates every historical run and a
	 * re-mine shows each surviving pair once per job (the same
	 * unscoped-aggregate defect class the Shopify app fixed in its
	 * reports route). 0 when no job has completed yet.
	 */
	private function latest_done_job_id(): int {
		$jobs_table = $this->wpdb->prefix . 'mbawoo_jobs';
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT MAX(job_id) FROM %i WHERE status = 'done'",
				$jobs_table
			)
		);
	}

	public function list_top( int $limit = 50, int $offset = 0 ): array {
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';
		$opps_table  = $this->table();
		$sql         = 'SELECT o.*, r.antecedent_json, r.consequent_id, r.support, r.confidence, r.lift
				FROM %i AS o
				INNER JOIN %i AS r ON r.rule_id = o.rule_id
				WHERE o.override_dismissed = 0 AND o.job_id = %d
				ORDER BY o.override_pinned DESC, o.score DESC
				LIMIT %d OFFSET %d';
		$rows        = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, $opps_table, $rules_table, $this->latest_done_job_id(), $limit, max( 0, $offset ) ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	public function count_active(): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE override_dismissed = 0 AND job_id = %d',
				$this->table(),
				$this->latest_done_job_id()
			)
		);
	}

	public function set_pinned( int $opportunity_id, bool $pinned ): void {
		$this->wpdb->update(
			$this->table(),
			array( 'override_pinned' => $pinned ? 1 : 0 ),
			array( 'opportunity_id' => $opportunity_id ),
			array( '%d' ),
			array( '%d' )
		);
		// override_pinned drives the recommendation ORDER BY, so a pin
		// change must invalidate the warm single-product caches or the
		// new ordering wouldn't surface for up to the 5-minute TTL.
		\MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver::flush_recommendation_cache();
	}

	public function set_dismissed( int $opportunity_id, bool $dismissed ): void {
		$this->wpdb->update(
			$this->table(),
			array( 'override_dismissed' => $dismissed ? 1 : 0 ),
			array( 'opportunity_id' => $opportunity_id ),
			array( '%d' ),
			array( '%d' )
		);
		// override_dismissed gates which rules the storefront returns;
		// flush so a dismissal (suppression) isn't masked by a warm
		// cache. The REST endpoint shares the same generation salt, so
		// this one flush covers both surfaces.
		\MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver::flush_recommendation_cache();
	}

	/**
	 * Bulk-feature a set of opportunities as bundles. Sets each row's
	 * action to 'bundle' and lifts any prior dismissal, mirroring the
	 * BigCommerce "Bundle selected" bulk action (operatorStatus =>
	 * bundled). A bundled opportunity is, by definition, surfaced, so a
	 * row that was previously dismissed is un-dismissed in the same
	 * update. Returns the number of rows changed.
	 *
	 * @param int[] $opportunity_ids
	 */
	public function bulk_bundle( array $opportunity_ids ): int {
		$ids = $this->normalize_ids( $opportunity_ids );
		if ( $ids === array() ) {
			return 0;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = "UPDATE {$this->table()}
			SET action = %s, override_dismissed = 0
			WHERE opportunity_id IN ({$placeholders})";
		$args         = array_merge( array( self::ACTION_BUNDLE ), $ids );
		$updated      = $this->wpdb->query( $this->wpdb->prepare( $sql, $args ) );
		// action + override_dismissed both feed the storefront ordering /
		// visibility, so a successful bundle must drop the warm caches.
		if ( is_int( $updated ) && $updated > 0 ) {
			\MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver::flush_recommendation_cache();
		}
		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Bulk dismiss (suppress) or reactivate a set of opportunities by
	 * flipping override_dismissed. Mirrors the BigCommerce "Dismiss
	 * selected" / "Reactivate selected" bulk actions. Returns the number
	 * of rows changed.
	 *
	 * @param int[] $opportunity_ids
	 */
	public function bulk_set_dismissed( array $opportunity_ids, bool $dismissed ): int {
		$ids = $this->normalize_ids( $opportunity_ids );
		if ( $ids === array() ) {
			return 0;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = "UPDATE {$this->table()}
			SET override_dismissed = %d
			WHERE opportunity_id IN ({$placeholders})";
		$args         = array_merge( array( $dismissed ? 1 : 0 ), $ids );
		$updated      = $this->wpdb->query( $this->wpdb->prepare( $sql, $args ) );
		if ( is_int( $updated ) && $updated > 0 ) {
			\MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver::flush_recommendation_cache();
		}
		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Coerce a raw id list (often straight off a $_POST array) into a
	 * de-duplicated list of positive ints. Anything non-numeric or <= 0
	 * is dropped so the IN () clause can never be fed garbage.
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
