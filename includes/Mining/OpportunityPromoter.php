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

use MarketBasketAnalysis\WooCommerce\Repository\BundleProposalRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;
use MarketBasketAnalysis\WooCommerce\Service\Mining\BundleProposalService;

defined( 'ABSPATH' ) || exit;

final class OpportunityPromoter {

	private const TOP_N = 1000;

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly OpportunityRepository $opportunities
	) {}

	public function promote_for_job( int $job_id ): int {
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';
		$rows        = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT rule_id, antecedent_json, confidence, lift, revenue_score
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
		foreach ( $rows as $row ) {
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
				// v0.2: profit estimation requires per-rule cost data,
				// not just per-product. revenue_score on HUI with
				// cost_mode=product_meta is already cost-adjusted,
				// but we don't surface that as estimated_profit yet.
				// Tracked separately.
				'estimated_profit' => 0.0,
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

		// Idempotent: wipe prior opportunities for this job before
		// re-inserting. Matches the rules-table semantics.
		$this->opportunities->delete_for_job( $job_id );
		$inserted = $this->opportunities->insert_for_job( $job_id, $opportunities );

		// Seed a pending bundle proposal for every promoted BUNDLE
		// opportunity (the merchant-reviewable approval workflow). Runs at
		// the very end of the promote step so the proposals exist as soon as
		// the mining run finishes. Best-effort: a proposal-seed failure never
		// breaks the run, and the seed is idempotent per opportunity.
		$this->seed_bundle_proposals( $job_id );

		return $inserted;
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
	 */
	private function seed_bundle_proposals( int $job_id ): void {
		try {
			$opps_table  = $this->wpdb->prefix . 'mbawoo_opportunities';
			$rules_table = $this->wpdb->prefix . 'mbawoo_rules';

			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT o.opportunity_id, o.estimated_profit, r.antecedent_json, r.consequent_id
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
			$discount_value = (float) get_option( 'mbawoo_bundle_discount_pct', '0' );
			if ( $discount_value <= 0.0 ) {
				$discount_value = 10.0;
			}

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

				$service->create_pending_proposal(
					$opportunity_id,
					$product_ids,
					$this->proposed_name( $product_ids ),
					$discount_type,
					$discount_value,
					// estimated_profit is the per-opportunity profit lift the
					// promoter persisted (0.0 today on the count-based engines);
					// pass null when it is zero so the review card reads "no
					// price data" rather than "$0".
					( (float) $row['estimated_profit'] ) > 0.0 ? (float) $row['estimated_profit'] : null,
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
	private static function resolve_discount_type(): string {
		return BundleProposalService::DISCOUNT_PERCENT;
	}

	/**
	 * Build a templated, merchant-facing bundle name from the product ids,
	 * preferring WC product titles when resolvable. Present tense, no
	 * em-dashes; capped to the proposed_name column width.
	 *
	 * @param int[] $product_ids
	 */
	private function proposed_name( array $product_ids ): string {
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
