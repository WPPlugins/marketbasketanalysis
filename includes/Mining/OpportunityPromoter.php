<?php
/**
 * Promotes rules → opportunities. Reads back the rules the engine
 * just inserted (we need the rule_id, not just the rule payload),
 * scores them, classifies them as bundle or cross_sell, and inserts
 * to wp_mbawoo_opportunities.
 *
 * Kept separate from the engines so engine output stays pure
 * "rules + metrics" and isn't tangled with the scoring / promotion
 * pipeline. Same separation as in the Magento module.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

use MarketBasketAnalysis\WooCommerce\Cost\CostResolver;
use MarketBasketAnalysis\WooCommerce\Repository\BundleProposalRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;
use MarketBasketAnalysis\WooCommerce\Service\Mining\BundleProposalService;

defined( 'ABSPATH' ) || exit;

final class OpportunityPromoter {

	private const TOP_N = 1000;

	/** AI suggestions promoted per job, on top of TOP_N. */
	private const TOP_N_AI = 500;

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly OpportunityRepository $opportunities
	) {}

	/**
	 * @param int $job_id       The mining job whose rules to promote.
	 * @param int $transactions Orders the job analyzed; turns each rule's
	 *                          support back into an order count for the
	 *                          profit per month figure. 0 leaves profit unset.
	 */
	public function promote_for_job( int $job_id, int $transactions = 0 ): int {
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';
		$rows        = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT *
				 FROM {$rules_table}
				 WHERE job_id = %d",
				$job_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || $rows === array() ) {
			return 0;
		}

		// Resolve scoring mode once per job.
		$mode = (string) get_option( 'mbawoo_default_scoring_mode', 'revenue' );

		$opportunities = array();
		$ai_rows       = array();
		foreach ( $rows as $row ) {
			// An AI suggestion has no order statistics to score or to
			// estimate a profit from. It is promoted on the model's own
			// confidence (always below an order-based score, so the
			// storefront prefers real evidence) and carries no profit.
			if ( PairSource::is_ai( $row ) ) {
				$ai_rows[] = array(
					'rule_id'          => (int) $row['rule_id'],
					'action'           => OpportunityRepository::ACTION_CROSS_SELL,
					'score'            => max( 0.0, min( 1.0, (float) $row['confidence'] ) ),
					'estimated_profit' => 0.0,
				);
				continue;
			}
			$decoded     = json_decode( (string) $row['antecedent_json'], true );
			$antecedent  = is_array( $decoded ) ? $decoded : array();
			$itemset_len = count( $antecedent ) + 1; // antecedent + consequent

			$confidence    = (float) $row['confidence'];
			$lift          = (float) $row['lift'];
			$revenue_score = (float) ( $row['revenue_score'] ?? 0 );

			$score = $this->compute_score( $mode, $confidence, $lift, $revenue_score );

			$opportunities[] = array(
				'rule_id'          => (int) $row['rule_id'],
				'action'           => $itemset_len >= 3
					? OpportunityRepository::ACTION_BUNDLE
					: OpportunityRepository::ACTION_CROSS_SELL,
				'score'            => $score,
				// Filled in below, once the list is cut to the top N, so
				// cost and price are only looked up for rows that survive.
				'estimated_profit' => 0.0,
				'consequent_id'    => (int) $row['consequent_id'],
				'support'          => (float) $row['support'],
				'confidence'       => $confidence,
				'lift'             => $lift,
			);
		}

		// Sort by score desc and keep top-N. The wp_mbawoo_opportunities
		// table doesn't need to mirror every rule, we surface the
		// ones operators are most likely to act on.
		usort(
			$opportunities,
			static fn ( array $a, array $b ) => $b['score'] <=> $a['score']
		);
		$opportunities = array_slice( $opportunities, 0, self::TOP_N );
		$opportunities = $this->with_estimated_profit( $opportunities, $transactions, $this->window_days_for_job( $job_id ) );

		// AI suggestions ride alongside, outside the top-N cut, so a large
		// order-based run cannot crowd every suggestion out.
		usort(
			$ai_rows,
			static fn ( array $a, array $b ) => $b['score'] <=> $a['score']
		);
		$opportunities = array_merge( $opportunities, array_slice( $ai_rows, 0, self::TOP_N_AI ) );

		// Idempotent: wipe prior opportunities for this job before
		// re-inserting. Matches the rules-table semantics.
		$this->opportunities->delete_for_job( $job_id );
		$inserted = $this->opportunities->insert_for_job( $job_id, $opportunities );

		// Seed a pending bundle proposal for every promoted BUNDLE
		// opportunity (the merchant-reviewable approval workflow). Runs at
		// the very end of the promote step so the proposals exist as soon as
		// the mining run finishes. Best-effort: a proposal-seed failure never
		// breaks the run, and the seed is idempotent per opportunity.
		$this->seed_bundle_proposals( $job_id, $transactions );

		return $inserted;
	}

	/**
	 * Set each opportunity's profit figure: the estimated profit per month
	 * from recommending its product (Mining\OpportunityProfit). Cost comes
	 * from Cost\CostResolver (WooCommerce's native Cost of Goods Sold field,
	 * else the configured cost meta key); a product with no cost keeps 0.0,
	 * and the screens say why a row has no figure.
	 *
	 * Best-effort: a lookup failure leaves the figures at 0.0 and never
	 * breaks the mining run.
	 *
	 * @param array<int, array<string, mixed>> $opportunities Rows carrying consequent_id, support, confidence and lift.
	 * @param int                              $transactions  Orders the job analyzed.
	 * @param int                              $window_days   Days of orders the job covered.
	 * @return array<int, array<string, mixed>>
	 */
	private function with_estimated_profit( array $opportunities, int $transactions, int $window_days ): array {
		foreach ( array_keys( $opportunities ) as $index ) {
			$opportunities[ $index ]['estimated_profit'] = 0.0;
		}
		if ( $transactions <= 0 || $opportunities === array() ) {
			return $opportunities;
		}
		try {
			$ids   = array_values( array_unique( array_map( static fn ( array $o ): int => (int) $o['consequent_id'], $opportunities ) ) );
			$costs = ( new CostResolver( $this->wpdb ) )->get_costs( $ids );
			if ( $costs === array() ) {
				return $opportunities;
			}
			$prices = array();
			foreach ( array_keys( $costs ) as $product_id ) {
				$product               = wc_get_product( $product_id );
				$prices[ $product_id ] = $product instanceof \WC_Product ? (float) $product->get_price() : 0.0;
			}
			foreach ( $opportunities as $index => $opportunity ) {
				$product_id = (int) $opportunity['consequent_id'];
				if ( ! isset( $costs[ $product_id ] ) ) {
					continue;
				}
				$opportunities[ $index ]['estimated_profit'] = OpportunityProfit::estimate(
					(float) $opportunity['support'],
					$transactions,
					(float) $opportunity['confidence'],
					(float) $opportunity['lift'],
					$window_days,
					$prices[ $product_id ],
					$costs[ $product_id ]
				);
			}
		} catch ( \Throwable $e ) {
			return $opportunities;
		}
		return $opportunities;
	}

	/** Days of orders a job covered (its window_days), never below one. */
	private function window_days_for_job( int $job_id ): int {
		$days = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT window_days FROM %i WHERE job_id = %d',
				$this->wpdb->prefix . 'mbawoo_jobs',
				$job_id
			)
		);
		return max( 1, $days );
	}

	/**
	 * Restate the stored profit figures of the latest finished job under the
	 * current definition, without mining again. Rows mined before the figure
	 * became "estimated profit per month" hold a total over the whole mined
	 * window; everything needed to restate them (support, confidence, lift,
	 * the job's order count and window, today's price and cost) is already
	 * stored, so no schema change is involved. Bundles created from those
	 * opportunities get the same figure. Older jobs are left alone: the
	 * screens read the latest job only, and the next run replaces it anyway.
	 *
	 * Best-effort: returns the number of opportunities restated, 0 on any
	 * failure or when there is nothing to do.
	 */
	public function recompute_latest_job_profit(): int {
		try {
			$jobs_table  = $this->wpdb->prefix . 'mbawoo_jobs';
			$opps_table  = $this->wpdb->prefix . 'mbawoo_opportunities';
			$rules_table = $this->wpdb->prefix . 'mbawoo_rules';

			$job = $this->wpdb->get_row(
				$this->wpdb->prepare(
					'SELECT job_id, transactions_analyzed, window_days FROM %i WHERE status = %s ORDER BY job_id DESC LIMIT 1',
					$jobs_table,
					'done'
				),
				ARRAY_A
			);
			if ( ! is_array( $job ) ) {
				return 0;
			}
			$job_id = (int) $job['job_id'];

			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					'SELECT o.opportunity_id, o.estimated_profit, r.consequent_id, r.support, r.confidence, r.lift
					 FROM %i AS o
					 INNER JOIN %i AS r ON r.rule_id = o.rule_id
					 WHERE o.job_id = %d',
					$opps_table,
					$rules_table,
					$job_id
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || $rows === array() ) {
				return 0;
			}

			$stored = array();
			foreach ( $rows as $row ) {
				$stored[] = (float) $row['estimated_profit'];
			}
			$rows = $this->with_estimated_profit( $rows, (int) $job['transactions_analyzed'], max( 1, (int) $job['window_days'] ) );

			$proposals = $this->wpdb->prefix . 'mbawoo_reports_bundle_proposal';
			$changed   = 0;
			foreach ( $rows as $index => $row ) {
				$profit = (float) $row['estimated_profit'];
				if ( abs( $profit - $stored[ $index ] ) < 0.005 ) {
					continue;
				}
				$opportunity_id = (int) $row['opportunity_id'];
				$this->wpdb->update( $opps_table, array( 'estimated_profit' => $profit ), array( 'opportunity_id' => $opportunity_id ), array( '%f' ), array( '%d' ) );
				// The bundle made from this opportunity carries a copy.
				$this->wpdb->update( $proposals, array( 'est_profit_lift' => $profit > 0.0 ? $profit : null ), array( 'opportunity_id' => $opportunity_id ), array( '%f' ), array( '%d' ) );
				++$changed;
			}
			return $changed;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Create a pending bundle proposal for every bundle-action opportunity in
	 * this job that does not already have one. Reads the freshly-inserted
	 * opportunities back (joined to their rules) so each proposal can resolve
	 * its product ids + a templated name, then defers to
	 * BundleProposalService::create_pending_proposal for the idempotent
	 * persist + initial audit row.
	 *
	 * The opportunity_id carried on each proposal is nullable in the schema,
	 * so a proposal a merchant later approves / rejects survives the next
	 * run's per-job opportunity wipe; the idempotency check here keys on the
	 * still-live opportunity_id of the current run.
	 *
	 * Best-effort throughout: any failure is swallowed so the mining run is
	 * never broken by the review-pipeline seed.
	 *
	 * @param int $job_id       The mining job whose bundle opportunities to seed.
	 * @param int $transactions Orders the job analyzed, for the evidence floor.
	 */
	private function seed_bundle_proposals( int $job_id, int $transactions ): void {
		try {
			$opps_table  = $this->wpdb->prefix . 'mbawoo_opportunities';
			$rules_table = $this->wpdb->prefix . 'mbawoo_rules';

			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT o.opportunity_id, o.estimated_profit, r.antecedent_json, r.consequent_id, r.support
					 FROM {$opps_table} AS o
					 INNER JOIN {$rules_table} AS r ON r.rule_id = o.rule_id
					 WHERE o.job_id = %d
					   AND o.action = %s
					   AND o.override_dismissed = 0",
					$job_id,
					OpportunityRepository::ACTION_BUNDLE
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || $rows === array() ) {
				return;
			}

			$service = new BundleProposalService(
				new BundleProposalRepository( $this->wpdb ),
				$this->opportunities
			);

			$discount_type  = self::resolve_discount_type();
			$discount_value = self::default_discount_value();

			foreach ( $rows as $row ) {
				$opportunity_id = (int) $row['opportunity_id'];
				if ( $opportunity_id <= 0 ) {
					continue;
				}

				$decoded     = json_decode( (string) $row['antecedent_json'], true );
				$antecedent  = is_array( $decoded ) ? array_map( 'intval', $decoded ) : array();
				$product_ids = array_values(
					array_unique(
						array_merge( $antecedent, array( (int) $row['consequent_id'] ) )
					)
				);
				$product_ids = array_values(
					array_filter( $product_ids, static fn ( int $v ): bool => $v > 0 )
				);
				// A real bundle needs at least two distinct products; skip
				// cross-sell-shaped single-product rows.
				if ( count( $product_ids ) < 2 ) {
					continue;
				}

				$shown = OpportunityRank::shown_profit(
					(float) $row['estimated_profit'],
					OpportunityProfit::times_bought_together( (float) $row['support'], $transactions )
				);
				$service->create_pending_proposal(
					$opportunity_id,
					$product_ids,
					self::proposed_name( $product_ids ),
					$discount_type,
					$discount_value,
					// The stored profit per month. Null when there is none, or
					// when the pair is below the evidence floor
					// (OpportunityRank), so the bundle shows no figure
					// instead of one built on too few orders.
					$shown > 0.0 ? $shown : null,
					null
				);
			}
		} catch ( \Throwable $e ) {
			// Best-effort: the review-pipeline seed must never break a run.
			return;
		}
	}

	/**
	 * Resolve the configured bundle discount type. The free tier only stores
	 * a percent (mbawoo_bundle_discount_pct), so this is "percent" today; kept
	 * as a method so a future fixed-amount setting has a single hook point.
	 */
	public static function resolve_discount_type(): string {
		return BundleProposalService::DISCOUNT_PERCENT;
	}

	/**
	 * The discount a new bundle starts with: the configured bundle discount
	 * percent, or 10 when none is set.
	 */
	public static function default_discount_value(): float {
		$value = (float) get_option( 'mbawoo_bundle_discount_pct', '0' );
		return $value > 0.0 ? $value : 10.0;
	}

	/**
	 * Build a templated, merchant-facing bundle name from the product ids,
	 * preferring WC product titles when resolvable. Present tense, no
	 * em-dashes; capped to the proposed_name column width.
	 *
	 * @param int[] $product_ids
	 */
	public static function proposed_name( array $product_ids ): string {
		$labels = array();
		foreach ( array_slice( $product_ids, 0, 3 ) as $id ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
			if ( $product instanceof \WC_Product ) {
				$title = trim( (string) $product->get_name() );
				if ( $title !== '' ) {
					$labels[] = $title;
					continue;
				}
			}
			$labels[] = '#' . (int) $id;
		}
		$name = 'Bundle: ' . implode( ' + ', $labels );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $name, 0, 191 );
		}
		return substr( $name, 0, 191 );
	}

	/**
	 * Compute a 0..100 opportunity score per the configured mode.
	 *
	 * The challenge: count-based engines (fp_growth, sql_pairs)
	 * don't populate revenue_score (it stays at the schema default of
	 * 0). For those, any mode but the statistical fallback would
	 * produce all-zero scores, which is useless.
	 *
	 * Behavior:
	 *   revenue: order by revenue_score when present, else fall
	 *            back to confidence-times-lift (capped). HUI gets
	 *            real revenue ranking; non-HUI gets the stat score
	 *            so the page still shows meaningful sort order.
	 *   profit:  alias for revenue today. Diverges when HUI runs
	 *            with cost_mode != 'none' because that's already
	 *            margin-adjusted in revenue_score.
	 *   hybrid:  blend revenue with stat score, 50/50. Falls back
	 *            to pure stat when revenue is 0.
	 */
	private function compute_score(
		string $mode,
		float $confidence,
		float $lift,
		float $revenue_score
	): float {
		// Stat score: confidence x lift, scaled to 0..100 with soft
		// cap at lift=5 so a single rare-but-strong rule doesn't
		// dominate the sort order entirely.
		$stat = min( 100.0, $confidence * min( $lift, 5.0 ) * 20.0 );

		// Normalize revenue_score into the same 0..100 space as stat.
		// Empirically: dividing by 10 puts typical HUI revenue scores
		// from a wp-env smooth-generator catalog ($1k-$100k) into a
		// usable 0..100 range with the same soft cap.
		$revenue_normalized = $revenue_score > 0.0
			? min( 100.0, $revenue_score / 10.0 )
			: 0.0;

		return match ( $mode ) {
			'revenue' => $revenue_normalized > 0.0 ? $revenue_normalized : $stat,
			'profit'  => $revenue_normalized > 0.0 ? $revenue_normalized : $stat,
			'hybrid'  => $revenue_normalized > 0.0
				? ( 0.5 * $revenue_normalized ) + ( 0.5 * $stat )
				: $stat,
			default   => $stat,
		};
	}
}
