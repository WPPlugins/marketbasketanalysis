<?php
/**
 * REVIEW step body: the value loop's payoff. Renders the merchant's top
 * profit-ranked opportunities inline with the six aha moments layered on:
 *
 *   - aha #2 / B8: each pick's projected $/mo value, LABELLED as profit vs
 *     revenue so a revenue figure is never shown styled as profit;
 *   - aha #3: a plain-English "why this rec" gloss off the same confidence;
 *   - the value loop's create + see-it-live: a link to the Bundle Proposals
 *     review surface to approve a pick into a live bundle (where the editable
 *     AI copy is saved BEFORE the bundle is created/enabled, B6/B7), and after
 *     a bundle is live a per-row storefront deep-link to view THAT bundle (B5);
 *   - aha #4: the first MBA-attributed order, as live proof of value;
 *   - aha #5: a taste-of-pro locked card gated on the W1 tier gate;
 *   - aha #6: a catalog-enrichment teaser with the cached suggestion count.
 *
 * WooCommerce port of packages/bigcommerce/app/components/onboarding/steps/
 * ReviewStep.tsx. The BC build pushes a bundle inline from this step; the WC
 * build sends the merchant to the Bundle Proposals page for the approve + copy
 * edit, so there is ONE code path for bundle creation (the approve flow), which
 * is exactly where the B6/B7 save-before-create + persisted description live.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding\Steps;

use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\StepRenderContext;

defined( 'ABSPATH' ) || exit;

final class ReviewStep implements StepRenderer {

	public function render( StepRenderContext $context ): void {
		$signals = $context->signals;
		$helpers = $context->helpers;
		$locked  = ! ( $signals->has_completed_job || $signals->llm_key_configured );

		// Zero-decision install: when the auto-run (or any run) just finished
		// and the hub advanced here, open with the completion beat before the
		// how-to copy, so the transition reads as "done, here are results".
		// Mirrors the BC ReviewStep opener.
		if ( $signals->has_completed_job ) {
			echo '<p style="font-weight:600;color:#1d2327;margin-top:0;">' . esc_html__( 'Analysis complete. Here is what we found.', 'marketbasketanalysis' ) . '</p>';
		}

		// RESULTS-METRICS BLOCK (the LATER BC ResultsMetricsBlock): open with a
		// high-level count of what the analysis generated (pairings found, bundle
		// opportunities, and the TOTAL estimated monthly lift across ALL active
		// opportunities) plus a value statement, mirroring the opener's metrics
		// cell so "what we see" and "what we found" read as one system. Only when
		// a completed run produced content, so the numbers are always real.
		if ( $signals->has_completed_job && $context->results_metrics !== null ) {
			$helpers->results_metrics_block( $context->results_metrics );
		}

		echo '<p>' . esc_html__( 'This is where you turn the analysis into money: review your profit-ranked opportunities and approve the best ones as a bundle, a real cross-sell your shoppers see. Each pick comes with marketing copy you can edit before it goes live.', 'marketbasketanalysis' ) . '</p>';

		// AHA #4: first attributed order proof.
		$helpers->first_attributed( $context->first_attributed );

		if ( $locked ) {
			$helpers->callout_warn( __( 'Run an analysis or add an AI key first to populate opportunities to review.', 'marketbasketanalysis' ) );
			return;
		}

		$opps = $context->top_opportunities;
		if ( $opps === array() ) {
			echo '<p style="color:#646970;font-size:13px;">' . esc_html__( 'No opportunities yet. Once a run surfaces pairs, your top picks show here.', 'marketbasketanalysis' ) . '</p>';
			$helpers->cta( $context->opportunities_url, __( 'Open opportunities', 'marketbasketanalysis' ), true );
		} else {
			printf(
				'<p style="margin:0 0 0.5em;color:#646970;font-size:13px;">%s</p>',
				esc_html(
					sprintf(
						/* translators: %d: number of top picks shown */
						_n( 'Your top %d pick, ranked by profit. Approve it as a bundle below.', 'Your top %d picks, ranked by profit. Approve any one as a bundle below.', count( $opps ), 'marketbasketanalysis' ),
						count( $opps )
					)
				)
			);
			$helpers->top_opportunities( $opps );

			// The value loop's "create" + "see it live": approve a pick into a
			// live bundle on the Bundle Proposals review surface (where the
			// editable AI copy + save-before-approve flow live), then watch it on
			// the storefront. The store-wide anchor deep-link renders only once a
			// bundle is live; per-row B5 links render on each bundled pick above.
			printf(
				'<p style="margin-top:1em;"><a class="button button-primary" href="%s">%s</a> <a href="%s" style="margin-left:0.5em;">%s</a></p>',
				esc_url( $context->proposals_url ),
				esc_html__( 'Approve a bundle and edit its copy', 'marketbasketanalysis' ),
				esc_url( $context->opportunities_url ),
				esc_html__( 'View all opportunities', 'marketbasketanalysis' )
			);
			$helpers->bundle_live_link( $context->bundle_storefront_url );
		}

		// AHA #5 + #6. Past the locked early-return, so the store has run a job
		// or has an AI key.
		$helpers->catalog_enrichment_teaser( $context->thin_description_count );
	}
}
