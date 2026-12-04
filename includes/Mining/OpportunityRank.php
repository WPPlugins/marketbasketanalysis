<?php
/**
 * The evidence floor and the rank order of the opportunity list.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

/**
 * A pair bought together once is a coincidence, not a pattern. With a cost
 * on file, one such order holding an expensive product yields a large profit
 * per month; with no cost, the lift fallback favors rare pairs. So a pair
 * needs MIN_PAIR_ORDERS_FOR_RANK orders together before it ranks. The rule
 * is the same on every platform.
 *
 * Rank order (pinned rows always lead, in this same order among themselves):
 *
 *   1. TIER_PROFIT       at or above the floor, positive profit: profit, highest first
 *   2. TIER_ZERO_PROFIT  at or above the floor, cost known, profit of zero: lift
 *   3. TIER_NO_COST      at or above the floor, no cost on file: lift
 *   4. TIER_LOW_EVIDENCE below the floor: order count, then lift
 *
 * The pair order count is derived, not stored: the rule's support (a
 * fraction of the analyzed orders) times the orders the job analyzed,
 * rounded (OpportunityProfit::times_bought_together()). It is the same
 * number the list prints as "Bought together N times". The floor is applied
 * when the list is read, so rows stored by an earlier run are covered
 * without mining again.
 *
 * A row below the floor never shows a profit figure, on any plan.
 *
 * ONE ROW PER PAIR. Mining stores a pair once per direction (A with B, and
 * B with A), because the storefront needs both. The list shows each
 * unordered set of products once (dedupe()): it keeps the direction with
 * the higher profit per month, or the higher lift when neither has a
 * figure, and carries the other direction along as `alternates` for the
 * row's Details. Nothing is deleted and the storefront reads what it read
 * before. Counts, and the Free plan's top rows, count these rows.
 *
 * AI SUGGESTIONS. A pair suggested by AI (Mining\PairSource::AI) has no
 * order evidence, so the floor does not apply to it and it is in none of
 * the four tiers. It is TIER_AI: always after every order-based row, by
 * the model's confidence, never among the Free plan's top rows.
 *
 * Pure: no WordPress or WooCommerce calls.
 */
final class OpportunityRank {

	/** Orders a pair needs together before it ranks and shows a profit figure. */
	public const MIN_PAIR_ORDERS_FOR_RANK = 3;

	public const TIER_PROFIT       = 1;
	public const TIER_ZERO_PROFIT  = 2;
	public const TIER_NO_COST      = 3;
	public const TIER_LOW_EVIDENCE = 4;
	public const TIER_AI           = 5;

	/** True when a pair has enough orders together to rank. */
	public static function meets_floor( int $pair_orders ): bool {
		return $pair_orders >= self::MIN_PAIR_ORDERS_FOR_RANK;
	}

	/**
	 * The rank tier of one pair.
	 *
	 * @param int   $pair_orders Orders that contained the whole pairing.
	 * @param float $profit      The stored profit per month.
	 * @param bool  $cost_known  Whether the recommended product has a cost on file.
	 */
	public static function tier( int $pair_orders, float $profit, bool $cost_known ): int {
		if ( ! self::meets_floor( $pair_orders ) ) {
			return self::TIER_LOW_EVIDENCE;
		}
		if ( $profit > 0.0 ) {
			return self::TIER_PROFIT;
		}
		return $cost_known ? self::TIER_ZERO_PROFIT : self::TIER_NO_COST;
	}

	/**
	 * The profit figure a row may show: its stored figure at or above the
	 * floor, nothing below it.
	 *
	 * @param float $profit      The stored profit per month.
	 * @param int   $pair_orders Orders that contained the whole pairing.
	 */
	public static function shown_profit( float $profit, int $pair_orders ): float {
		return self::meets_floor( $pair_orders ) && $profit > 0.0 ? $profit : 0.0;
	}

	/**
	 * Add `pair_orders` and `rank_tier` to each opportunity row.
	 *
	 * @param array<int, array<string, mixed>> $rows         Opportunity rows joined to their rules.
	 * @param int                              $transactions Orders the rows' job analyzed.
	 * @param array<int, float>                $costs        Unit cost by product id; a product without one is absent.
	 * @return array<int, array<string, mixed>>
	 */
	public static function annotate( array $rows, int $transactions, array $costs ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( PairSource::is_ai( $row ) ) {
				// No order held this pair; whatever support the row stores
				// is not a count of orders.
				$row['pair_orders'] = 0;
				$row['rank_tier']   = self::TIER_AI;
				$out[]              = $row;
				continue;
			}
			$pair_orders        = OpportunityProfit::times_bought_together( (float) ( $row['support'] ?? 0 ), $transactions );
			$consequent_id      = (int) ( $row['consequent_id'] ?? 0 );
			$row['pair_orders'] = $pair_orders;
			$row['rank_tier']   = self::tier(
				$pair_orders,
				(float) ( $row['estimated_profit'] ?? 0 ),
				isset( $costs[ $consequent_id ] ) && $costs[ $consequent_id ] > 0.0
			);
			$out[]              = $row;
		}
		return $out;
	}

	/**
	 * The products of a row as one key, whatever the direction: the sorted
	 * ids of its antecedent and its consequent.
	 *
	 * @param array<string, mixed> $row An opportunity row joined to its rule.
	 */
	public static function set_key( array $row ): string {
		$decoded = json_decode( (string) ( $row['antecedent_json'] ?? '[]' ), true );
		$ids     = is_array( $decoded ) ? array_map( 'intval', $decoded ) : array();
		$ids[]   = (int) ( $row['consequent_id'] ?? 0 );
		$ids     = array_values( array_unique( $ids ) );
		sort( $ids, SORT_NUMERIC );
		return implode( ',', $ids );
	}

	/**
	 * One row per unordered set of products. Of the directions stored for
	 * a set, the kept one is: a pinned direction if the merchant pinned
	 * one; else the higher profit per month a row may show; else the
	 * higher lift; else the higher confidence; else the older row. The
	 * other directions ride along as `alternates`.
	 *
	 * The order of first appearance is kept; rank the result afterwards.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows from annotate().
	 * @return array<int, array<string, mixed>>
	 */
	public static function dedupe( array $rows ): array {
		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ self::set_key( $row ) ][] = $row;
		}
		$out = array();
		foreach ( $groups as $group ) {
			if ( count( $group ) > 1 ) {
				usort( $group, array( self::class, 'better_direction' ) );
			}
			$kept               = array_shift( $group );
			$kept['alternates'] = $group;
			$out[]              = $kept;
		}
		return $out;
	}

	/**
	 * Order two directions of the same set, the one to show first.
	 *
	 * @param array<string, mixed> $a Row from annotate().
	 * @param array<string, mixed> $b Row from annotate().
	 */
	public static function better_direction( array $a, array $b ): int {
		// Order evidence beats a suggestion, should both exist for a set.
		$ai = (int) PairSource::is_ai( $a ) <=> (int) PairSource::is_ai( $b );
		if ( $ai !== 0 ) {
			return $ai;
		}
		$pinned = (int) ( $b['override_pinned'] ?? 0 ) <=> (int) ( $a['override_pinned'] ?? 0 );
		if ( $pinned !== 0 ) {
			return $pinned;
		}
		$profit = self::shown_profit( (float) ( $b['estimated_profit'] ?? 0 ), (int) ( $b['pair_orders'] ?? 0 ) )
			<=> self::shown_profit( (float) ( $a['estimated_profit'] ?? 0 ), (int) ( $a['pair_orders'] ?? 0 ) );
		if ( $profit !== 0 ) {
			return $profit;
		}
		$lift = (float) ( $b['lift'] ?? 0 ) <=> (float) ( $a['lift'] ?? 0 );
		if ( $lift !== 0 ) {
			return $lift;
		}
		$confidence = (float) ( $b['confidence'] ?? 0 ) <=> (float) ( $a['confidence'] ?? 0 );
		if ( $confidence !== 0 ) {
			return $confidence;
		}
		return (int) ( $a['opportunity_id'] ?? 0 ) <=> (int) ( $b['opportunity_id'] ?? 0 );
	}

	/** True when a row from annotate() is an AI suggestion. */
	public static function is_ai_row( array $row ): bool {
		return self::TIER_AI === (int) ( $row['rank_tier'] ?? 0 );
	}

	/**
	 * The ranked list: order-based rows first (pinned rows leading, then
	 * the four tiers), then the AI suggestions (pinned first, then by the
	 * model's confidence).
	 *
	 * @param array<int, array<string, mixed>> $rows Rows from annotate().
	 * @return array<int, array<string, mixed>>
	 */
	public static function rank( array $rows ): array {
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$ai = (int) self::is_ai_row( $a ) <=> (int) self::is_ai_row( $b );
				if ( $ai !== 0 ) {
					return $ai;
				}
				$pinned = (int) ( $b['override_pinned'] ?? 0 ) <=> (int) ( $a['override_pinned'] ?? 0 );
				return $pinned !== 0 ? $pinned : self::compare( $a, $b );
			}
		);
		return $rows;
	}

	/**
	 * The list as the Free plan sees it. The top $preview rows of the rank
	 * lead and are the only rows whose profit figure shows; they are taken
	 * from the rows at or above the floor. Then every other row: pinned
	 * first, the rest at or above the floor by lift, the rows below the
	 * floor last by order count then lift. AI suggestions come after all
	 * of those and are never among the top rows.
	 *
	 * @param array<int, array<string, mixed>> $rows    Rows from annotate().
	 * @param int                              $preview How many rows show their profit figure.
	 * @return array{rows: array<int, array<string, mixed>>, preview_ids: array<int, true>}
	 */
	public static function free_preview( array $rows, int $preview ): array {
		$eligible = array_values(
			array_filter(
				$rows,
				static fn ( array $row ): bool => self::has_order_evidence( $row )
			)
		);
		usort( $eligible, array( self::class, 'compare' ) );
		$top = array_slice( $eligible, 0, max( 0, $preview ) );

		$preview_ids = array();
		foreach ( $top as $row ) {
			$preview_ids[ (int) ( $row['opportunity_id'] ?? 0 ) ] = true;
		}

		$rest = array_values(
			array_filter(
				$rows,
				static fn ( array $row ): bool => ! isset( $preview_ids[ (int) ( $row['opportunity_id'] ?? 0 ) ] )
			)
		);
		usort(
			$rest,
			static function ( array $a, array $b ): int {
				$ai = (int) self::is_ai_row( $a ) <=> (int) self::is_ai_row( $b );
				if ( $ai !== 0 ) {
					return $ai;
				}
				$pinned = (int) ( $b['override_pinned'] ?? 0 ) <=> (int) ( $a['override_pinned'] ?? 0 );
				if ( $pinned !== 0 ) {
					return $pinned;
				}
				if ( self::is_ai_row( $a ) ) {
					return self::compare( $a, $b );
				}
				$a_low = (int) ( $a['rank_tier'] ?? self::TIER_LOW_EVIDENCE ) === self::TIER_LOW_EVIDENCE;
				$b_low = (int) ( $b['rank_tier'] ?? self::TIER_LOW_EVIDENCE ) === self::TIER_LOW_EVIDENCE;
				if ( $a_low !== $b_low ) {
					return $a_low ? 1 : -1;
				}
				if ( $a_low ) {
					$orders = (int) ( $b['pair_orders'] ?? 0 ) <=> (int) ( $a['pair_orders'] ?? 0 );
					if ( $orders !== 0 ) {
						return $orders;
					}
				}
				return self::by_lift( $a, $b );
			}
		);

		return array(
			'rows'        => array_merge( $top, $rest ),
			'preview_ids' => $preview_ids,
		);
	}

	/** True when a row from annotate() is order-based and at or above the floor. */
	public static function has_order_evidence( array $row ): bool {
		$tier = (int) ( $row['rank_tier'] ?? self::TIER_LOW_EVIDENCE );
		return self::TIER_LOW_EVIDENCE !== $tier && self::TIER_AI !== $tier;
	}

	/**
	 * The rows Home may show among its top opportunities: while any pair at
	 * or above the floor exists, only those; a store whose pairs are all
	 * below the floor sees them. AI suggestions are never among them (Home
	 * lists those in their own group).
	 *
	 * @param array<int, array<string, mixed>> $ranked Rows from rank().
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_home( array $ranked ): array {
		$orders   = array_values( array_filter( $ranked, static fn ( array $row ): bool => ! self::is_ai_row( $row ) ) );
		$eligible = array_values( array_filter( $orders, static fn ( array $row ): bool => self::has_order_evidence( $row ) ) );
		return $eligible !== array() ? $eligible : $orders;
	}

	/**
	 * The AI suggestions of a ranked list, in order.
	 *
	 * @param array<int, array<string, mixed>> $ranked Rows from rank().
	 * @return array<int, array<string, mixed>>
	 */
	public static function ai_rows( array $ranked ): array {
		return array_values( array_filter( $ranked, static fn ( array $row ): bool => self::is_ai_row( $row ) ) );
	}

	/**
	 * What the list holds, for the one notice above it and for the column
	 * that replaces the profit column when no row has a figure.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows from annotate(), one per pair.
	 * @return array{pairs:int, ai:int, with_profit:int, cost_known:int, low_evidence:int}
	 */
	public static function summary( array $rows ): array {
		$summary = array(
			'pairs'        => 0,
			'ai'           => 0,
			'with_profit'  => 0,
			'cost_known'   => 0,
			'low_evidence' => 0,
		);
		foreach ( $rows as $row ) {
			$tier = (int) ( $row['rank_tier'] ?? self::TIER_LOW_EVIDENCE );
			if ( self::TIER_AI === $tier ) {
				++$summary['ai'];
				continue;
			}
			++$summary['pairs'];
			if ( self::TIER_PROFIT === $tier ) {
				++$summary['with_profit'];
				++$summary['cost_known'];
			} elseif ( self::TIER_ZERO_PROFIT === $tier ) {
				++$summary['cost_known'];
			} elseif ( self::TIER_LOW_EVIDENCE === $tier ) {
				++$summary['low_evidence'];
			}
		}
		return $summary;
	}

	/**
	 * Order two rows by tier, then by the tier's own key.
	 *
	 * @param array<string, mixed> $a Row from annotate().
	 * @param array<string, mixed> $b Row from annotate().
	 */
	public static function compare( array $a, array $b ): int {
		$a_tier = (int) ( $a['rank_tier'] ?? self::TIER_LOW_EVIDENCE );
		$b_tier = (int) ( $b['rank_tier'] ?? self::TIER_LOW_EVIDENCE );
		if ( $a_tier !== $b_tier ) {
			return $a_tier <=> $b_tier;
		}
		if ( $a_tier === self::TIER_PROFIT ) {
			$profit = (float) ( $b['estimated_profit'] ?? 0 ) <=> (float) ( $a['estimated_profit'] ?? 0 );
			if ( $profit !== 0 ) {
				return $profit;
			}
		}
		if ( $a_tier === self::TIER_LOW_EVIDENCE ) {
			$orders = (int) ( $b['pair_orders'] ?? 0 ) <=> (int) ( $a['pair_orders'] ?? 0 );
			if ( $orders !== 0 ) {
				return $orders;
			}
		}
		if ( $a_tier === self::TIER_AI ) {
			$confidence = (float) ( $b['confidence'] ?? 0 ) <=> (float) ( $a['confidence'] ?? 0 );
			return $confidence !== 0 ? $confidence : (int) ( $a['opportunity_id'] ?? 0 ) <=> (int) ( $b['opportunity_id'] ?? 0 );
		}
		return self::by_lift( $a, $b );
	}

	/**
	 * Lift, highest first; then score; then the older row.
	 *
	 * @param array<string, mixed> $a Opportunity row.
	 * @param array<string, mixed> $b Opportunity row.
	 */
	private static function by_lift( array $a, array $b ): int {
		$lift = (float) ( $b['lift'] ?? 0 ) <=> (float) ( $a['lift'] ?? 0 );
		if ( $lift !== 0 ) {
			return $lift;
		}
		$score = (float) ( $b['score'] ?? 0 ) <=> (float) ( $a['score'] ?? 0 );
		if ( $score !== 0 ) {
			return $score;
		}
		return (int) ( $a['opportunity_id'] ?? 0 ) <=> (int) ( $b['opportunity_id'] ?? 0 );
	}
}
