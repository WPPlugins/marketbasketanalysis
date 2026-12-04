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

use MarketBasketAnalysis\WooCommerce\Cost\CostResolver;
use MarketBasketAnalysis\WooCommerce\Mining\OpportunityProfit;
use MarketBasketAnalysis\WooCommerce\Mining\OpportunityRank;

defined( 'ABSPATH' ) || exit;

final class OpportunityRepository {

	private const CHUNK_SIZE = 500;

	public const ACTION_BUNDLE     = 'bundle';
	public const ACTION_CROSS_SELL = 'cross_sell';

	public const STATUS_PROPOSED  = 'proposed';
	public const STATUS_APPROVED  = 'approved';
	public const STATUS_DISMISSED = 'dismissed';

	/**
	 * The latest job's active rows, annotated and ranked; null until read.
	 * Dropped whenever a pin or a dismissal changes.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $ranked = null;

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

	/**
	 * The ranked list: pinned rows first, then the four rank tiers of
	 * Mining\OpportunityRank. Pairs with at least
	 * OpportunityRank::MIN_PAIR_ORDERS_FOR_RANK orders together come first
	 * (by profit, then the rows with a profit of zero, then the rows with
	 * no cost set, by lift); pairs below that floor come last, by order
	 * count then lift. Each row carries `pair_orders` and `rank_tier`.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_top( int $limit = 50, int $offset = 0 ): array {
		return array_slice( $this->ranked_rows(), max( 0, $offset ), max( 0, $limit ) );
	}

	/**
	 * The rows Home picks its top opportunities from, in rank order. A pair
	 * below the evidence floor is left out while any pair at or above the
	 * floor exists.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_for_home( int $limit ): array {
		return array_slice( OpportunityRank::for_home( $this->ranked_rows() ), 0, max( 0, $limit ) );
	}

	/**
	 * Every active row of the latest done job, annotated with its pair
	 * order count and rank tier, in rank order. The floor is applied here,
	 * at read time, from the stored support and the job's order count, so
	 * rows stored by an earlier run need no new run. A job keeps at most
	 * the promoter's top 1,000 rows, so the rank is done in memory.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function ranked_rows(): array {
		if ( $this->ranked !== null ) {
			return $this->ranked;
		}
		$job_id = $this->latest_done_job_id();
		$rows   = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT o.*, r.antecedent_json, r.consequent_id, r.support, r.confidence, r.lift, r.source, r.ai_verdict, r.ai_reason
				FROM %i AS o
				INNER JOIN %i AS r ON r.rule_id = o.rule_id
				WHERE o.override_dismissed = 0 AND o.job_id = %d
				ORDER BY o.opportunity_id ASC',
				$this->table(),
				$this->wpdb->prefix . 'mbawoo_rules',
				$job_id
			),
			ARRAY_A
		);
		$rows   = is_array( $rows ) ? $rows : array();

		// A row with no profit figure is either "cost known, nothing to
		// earn" or "no cost set"; only the cost tells the two apart.
		$ids = array();
		foreach ( $rows as $row ) {
			if ( (float) ( $row['estimated_profit'] ?? 0 ) <= 0.0 && (int) ( $row['consequent_id'] ?? 0 ) > 0 ) {
				$ids[ (int) $row['consequent_id'] ] = (int) $row['consequent_id'];
			}
		}
		$costs = array();
		if ( $ids !== array() ) {
			try {
				$costs = ( new CostResolver( $this->wpdb ) )->get_costs( array_values( $ids ) );
			} catch ( \Throwable $e ) {
				$costs = array();
			}
		}

		// One row per pair (the stored A with B and B with A collapse to
		// the better direction), then the rank. Display only: no row is
		// deleted and the storefront reads the rules as before.
		$this->ranked = OpportunityRank::rank(
			OpportunityRank::dedupe(
				OpportunityRank::annotate( $rows, $this->job_transactions( $job_id ), $costs )
			)
		);
		return $this->ranked;
	}

	/**
	 * One opportunity joined to its rule, or null when it does not exist.
	 * Not scoped to the latest job: a row action carries an id the merchant
	 * was just shown.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find_with_rule( int $opportunity_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT o.*, r.antecedent_json, r.consequent_id, r.support, r.confidence, r.lift, r.source, r.ai_verdict, r.ai_reason
				FROM %i AS o
				INNER JOIN %i AS r ON r.rule_id = o.rule_id
				WHERE o.opportunity_id = %d',
				$this->table(),
				$this->wpdb->prefix . 'mbawoo_rules',
				$opportunity_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Orders analyzed by the latest done job: the denominator that turns a
	 * rule's support fraction back into "bought together N times".
	 */
	public function latest_job_transactions(): int {
		return $this->job_transactions( $this->latest_done_job_id() );
	}

	/** Orders analyzed by one job; 0 when the job is unknown. */
	public function job_transactions( int $job_id ): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT transactions_analyzed FROM %i WHERE job_id = %d',
				$this->wpdb->prefix . 'mbawoo_jobs',
				$job_id
			)
		);
	}

	/**
	 * The product ids of an opportunity row (antecedent then consequent),
	 * de-duplicated, positive only.
	 *
	 * @param array<string, mixed> $row A list_top() / find_with_rule() row.
	 * @return int[]
	 */
	public static function product_ids( array $row ): array {
		$decoded = json_decode( (string) ( $row['antecedent_json'] ?? '[]' ), true );
		$ids     = is_array( $decoded ) ? array_map( 'intval', $decoded ) : array();
		$ids[]   = (int) ( $row['consequent_id'] ?? 0 );
		return array_values(
			array_unique(
				array_filter( $ids, static fn ( int $v ): bool => $v > 0 )
			)
		);
	}

	/**
	 * How many orders in the mined window contained the whole pairing:
	 * support (a fraction of analyzed orders) times the orders analyzed,
	 * rounded. A row from the ranked lists already carries the count as
	 * `pair_orders`. This is the count the evidence floor is checked
	 * against.
	 *
	 * @param array<string, mixed> $row A list_top() / find_with_rule() row.
	 */
	public static function times_bought_together( array $row, int $transactions ): int {
		if ( isset( $row['pair_orders'] ) ) {
			return (int) $row['pair_orders'];
		}
		return OpportunityProfit::times_bought_together( (float) ( $row['support'] ?? 0 ), $transactions );
	}

	/**
	 * The list as the Free plan sees it: the top $preview opportunities of
	 * the rank lead (their profit figure is shown), then every other row
	 * by lift, with the pairs below the evidence floor last. The preview
	 * rows are taken only from pairs at or above the floor. Same rows as
	 * list_top(), different order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_free_preview( int $limit, int $offset, int $preview ): array {
		$list = OpportunityRank::free_preview( $this->ranked_rows(), $preview );
		return array_slice( $list['rows'], max( 0, $offset ), max( 0, $limit ) );
	}

	/**
	 * The opportunity ids whose profit figure the Free plan shows: the
	 * leading rows of list_free_preview().
	 *
	 * @return array<int, true>
	 */
	public function free_preview_ids( int $preview ): array {
		return OpportunityRank::free_preview( $this->ranked_rows(), $preview )['preview_ids'];
	}

	/**
	 * How many opportunities the list holds: distinct pairs, AI suggestions
	 * included. A pair stored in both directions counts once.
	 */
	public function count_active(): int {
		return count( $this->ranked_rows() );
	}

	/**
	 * What the list holds (OpportunityRank::summary()): order-based pairs,
	 * AI suggestions, and how many pairs have a profit figure, a known
	 * cost, or too few orders to rank.
	 *
	 * @return array{pairs:int, ai:int, with_profit:int, cost_known:int, low_evidence:int}
	 */
	public function summary(): array {
		return OpportunityRank::summary( $this->ranked_rows() );
	}

	/**
	 * The AI suggestions Home lists in their own group.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_ai( int $limit ): array {
		return array_slice( OpportunityRank::ai_rows( $this->ranked_rows() ), 0, max( 0, $limit ) );
	}

	/**
	 * The given opportunity ids plus, for each, the ids of the same set of
	 * products stored in another direction in the same job. The list shows
	 * a pair once, so hiding it has to hide every direction; otherwise the
	 * other direction takes its place in the list.
	 *
	 * @param int[] $opportunity_ids
	 * @return int[]
	 */
	public function with_other_directions( array $opportunity_ids ): array {
		$ids = $this->normalize_ids( $opportunity_ids );
		if ( $ids === array() ) {
			return array();
		}
		$out = array_fill_keys( $ids, true );
		foreach ( $ids as $id ) {
			$row = $this->find_with_rule( $id );
			if ( $row === null ) {
				continue;
			}
			$key      = OpportunityRank::set_key( $row );
			$products = self::product_ids( $row );
			$siblings = $this->wpdb->get_results(
				$this->wpdb->prepare(
					'SELECT o.opportunity_id, r.antecedent_json, r.consequent_id
					FROM %i AS o
					INNER JOIN %i AS r ON r.rule_id = o.rule_id
					WHERE o.job_id = %d AND r.consequent_id IN (' . implode( ', ', array_fill( 0, count( $products ), '%d' ) ) . ')',
					array_merge(
						array( $this->table(), $this->wpdb->prefix . 'mbawoo_rules', (int) ( $row['job_id'] ?? 0 ) ),
						$products
					)
				),
				ARRAY_A
			);
			foreach ( is_array( $siblings ) ? $siblings : array() as $sibling ) {
				if ( OpportunityRank::set_key( $sibling ) === $key ) {
					$out[ (int) $sibling['opportunity_id'] ] = true;
				}
			}
		}
		return array_keys( $out );
	}

	public function set_pinned( int $opportunity_id, bool $pinned ): void {
		$this->ranked = null;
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
		$this->ranked = null;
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
		$this->ranked = null;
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
		$this->ranked = null;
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
