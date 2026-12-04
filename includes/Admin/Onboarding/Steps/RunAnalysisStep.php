<?php
/**
 * RUN step body: THE METRICS-FIRST OPENER (welcome + first analysis on one
 * screen).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding\Steps;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Admin\LlmKeyWalkthrough;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\StepRenderContext;

/**
 * WooCommerce port of the LATER onboarding-v2 BigCommerce RunAnalysisStep
 * (packages/bigcommerce/app/components/onboarding/steps/RunAnalysisStep.tsx +
 * StoreMetricsBlock + MiningProgress). The zero-decision activation starts the
 * first mining run on its own, so a fresh store's opener leads with what we can
 * SEE about the store, not a button:
 *
 *   - a short "what is happening and why" line,
 *   - the store-metrics cell: completed orders / order-history span / customers
 *     tiles + a verdict (shown only when orders are insufficient or unreadable)
 *     + the AI-features list on the LEFT, and the live mining status + progress
 *     bar on the RIGHT (auto-started into the live view when the auto-run's job
 *     is already in flight, with a "started on its own" explanation),
 *   - the activity cell below: a fixed-height scrolling LIVE ACTIVITY card + a
 *     WHILE YOU WAIT carousel,
 *   - the collapsible "Show technical details" disclosure after a run settles,
 *   - the low-order soft fork (use AI now vs wait and re-run later) when the
 *     completed-order count is KNOWN and below the threshold, and
 *   - the OPTIONAL AI-key card (the LlmKeyWalkthrough).
 *
 * NO auto-advance: the hub's forward button ("Show product bundles") stays
 * hidden until the run completes, then the run JS reveals it; the merchant
 * clicks through once results are ready (the LATER BC route shape).
 *
 * DIVERGENCES from BC (stated):
 *   - No engine-picker "Advanced options" drawer: the WC plugin configures its
 *     default engine on the Settings page, and the hub run uses it.
 *   - No Stop / "Continue with results so far" controls: the WC in-hub run has
 *     no cancellation path, so the in-flight copy does not promise one.
 *   - The AI-key setup is the shared LlmKeyWalkthrough (deep-linking to the
 *     Settings AI tab) rather than an inline key form.
 *   - The WHILE YOU WAIT carousel is text-only (no inline SVG graphics) and the
 *     completion "strongest pairs" reveal is kept (BC dropped it).
 */
final class RunAnalysisStep implements StepRenderer {

	public function render( StepRenderContext $context ): void {
		$signals = $context->signals;
		$helpers = $context->helpers;
		$metrics = $context->store_metrics;

		$run_in_flight = $context->run_in_flight;
		$run_complete  = $signals->has_completed_job && ! $run_in_flight;
		$ran_but_none  = $run_complete && $signals->active_opps === 0;

		// The low-order soft fork (spec Case B): only when the order count is
		// KNOWN and below the threshold, and no run is in flight.
		$low_order_visible = $signals->order_count !== null
			&& ! $signals->has_enough_orders
			&& ! $run_in_flight;

		// WHAT IS HAPPENING AND WHY: the former welcome pitch, framed as the
		// self-explanatory opener line.
		echo '<p style="font-size:1.05em;color:#1d2327;margin-top:0;"><strong>'
			. esc_html__( 'MarketBasketAnalysis finds what your customers buy together, ranks it by profit, sells it as bundles and storefront recommendations, and shows the profit it earns.', 'marketbasketanalysis' )
			. '</strong></p>';

		if ( $run_in_flight ) {
			$this->render_in_flight_copy( $context );
		} elseif ( $run_complete ) {
			echo '<p>' . esc_html__( 'Your analysis is done. See your opportunities, ranked by profit.', 'marketbasketanalysis' ) . '</p>';
		} else {
			$this->render_idle_copy( $context );
		}

		// LOW-ORDER FORK: lead with the metrics cell (its verdict explains the
		// AI path), then the two explicit choices.
		if ( $low_order_visible ) {
			if ( $metrics !== null ) {
				$helpers->store_metrics_block( $metrics );
			}
			if ( $ran_but_none ) {
				$helpers->callout_warn( __( 'A job ran but found no pairs yet. With a small order history that is expected; use AI pairing below, or wait and re-run as orders come in.', 'marketbasketanalysis' ) );
			}
			$this->render_analysis_log( $context->analysis_log );
			$this->render_low_order_fork( $context );
			return;
		}

		if ( $ran_but_none ) {
			$helpers->callout_warn( __( 'A job ran but found no pairs yet. You likely need more multi-item order volume, or you can lower the thresholds in Settings and run again.', 'marketbasketanalysis' ) );
		}

		// DEFAULT VIEW: the metrics-first opener. The run status + progress bar
		// live in the metrics cell's right column; the live activity + carousel
		// sit below. When the auto-run's job is already in flight the panel
		// autostarts (button hidden); when a completed job exists the status
		// shows a static green "Analysis complete" (no button). Only a store that
		// has run nothing yet (or a no-pairs re-run) shows the Run button.
		$helpers->inline_run(
			array(
				'run_label'     => $ran_but_none
					? __( 'Run the analysis again', 'marketbasketanalysis' )
					: __( 'Run your first analysis', 'marketbasketanalysis' ),
				'running_label' => __( 'Analyzing your store', 'marketbasketanalysis' ),
				'done_label'    => __( 'Your analysis is done. Your opportunities are ready.', 'marketbasketanalysis' ),
				'jobs_url'      => $context->jobs_url,
				'autostart'     => $run_in_flight,
				'run_complete'  => $run_complete && ! $ran_but_none,
				'no_cost'       => $run_complete && ! $ran_but_none && $context->no_cost,
				'metrics'       => $metrics,
			)
		);

		// Post-run transparency: the collapsible analysis log keeps the run's
		// diagnostic feed reachable after the live panel goes away.
		if ( ! $run_in_flight ) {
			$this->render_analysis_log( $context->analysis_log );
		}

		// MERGED WELCOME: the optional AI pairing card. Below the run block so the
		// analysis stays front and center; hidden once a key is connected or once
		// setup has moved past the run.
		if ( ! $signals->llm_key_configured && ! $run_complete ) {
			echo '<div style="margin-top:1em;">';
			echo '<p style="margin:0 0 0.25em;font-weight:600;color:#1d2327;">' . esc_html__( 'Connect your AI key (optional)', 'marketbasketanalysis' ) . '</p>';
			echo '<p style="margin:0 0 0.5em;color:#3c434a;">' . esc_html__( 'Your own key adds AI suggestions for products with no order history yet, and AI-written bundle copy. Order-based pairs need no key, and you can add one any time from Settings.', 'marketbasketanalysis' ) . '</p>';
			LlmKeyWalkthrough::render(
				array(
					'heading'      => __( 'Bring your own AI key in four quick steps', 'marketbasketanalysis' ),
					'intro'        => __( 'Bring your own Anthropic or OpenAI key. Your data and your spend stay yours.', 'marketbasketanalysis' ),
					'refresh_note' => false,
				)
			);
			echo '</div>';
		}
	}

	/**
	 * In-flight copy: what the run is doing right now, plus the auto-start
	 * explanation when the zero-decision activation (not a click) enqueued this
	 * run. Mirrors the BC runInProgress branch.
	 */
	private function render_in_flight_copy( StepRenderContext $context ): void {
		$signals = $context->signals;

		echo '<p style="margin-top:0;">';
		if ( $context->auto_started ) {
			echo esc_html__( 'Your first analysis started on its own when you opened this screen, so there is nothing to set up.', 'marketbasketanalysis' ) . ' ';
		}
		if ( $signals->order_count !== null && $signals->order_count > 0 ) {
			printf(
				esc_html(
					/* translators: %s: number of completed orders in the trailing 90 days */
					_n(
						'We are scanning your %s completed order from the last 90 days for products that sell together, and ranking the strongest pairs into bundle picks for the next step.',
						'We are scanning your %s completed orders from the last 90 days for products that sell together, and ranking the strongest pairs into bundle picks for the next step.',
						(int) $signals->order_count,
						'marketbasketanalysis'
					)
				),
				esc_html( number_format_i18n( (int) $signals->order_count ) )
			);
		} else {
			esc_html_e( 'We are scanning your recent orders for products that sell together, and ranking the strongest pairs into bundle picks for the next step.', 'marketbasketanalysis' );
		}
		echo ' ' . esc_html__( 'This takes about a minute for most stores. You can keep this tab open and watch, or come back; the analysis keeps running either way.', 'marketbasketanalysis' );
		echo '</p>';
	}

	/**
	 * Idle copy (no run yet): what the run does + the order-count acknowledgement.
	 * Mirrors the BC idle branch, minus the stop-anytime promise (the WC in-hub
	 * run has no Stop control).
	 */
	private function render_idle_copy( StepRenderContext $context ): void {
		$signals = $context->signals;

		echo '<p>';
		if ( $signals->order_count !== null && $signals->order_count > 0 ) {
			printf(
				esc_html(
					/* translators: %s: number of completed orders in the trailing 90 days */
					_n(
						'We found %s completed order from the last 90 days, ready to analyze.',
						'We found %s completed orders from the last 90 days, ready to analyze.',
						(int) $signals->order_count,
						'marketbasketanalysis'
					)
				),
				esc_html( number_format_i18n( (int) $signals->order_count ) )
			);
			echo ' ';
		}
		echo esc_html__( 'We scan your completed orders to find the products your customers buy together, then rank them so you can turn the strongest pairs into bundles. A run takes about a minute for most stores.', 'marketbasketanalysis' );
		echo '</p>';
	}

	/**
	 * The collapsible "Show technical details" disclosure: the run's diagnostic events
	 * (orders scanned, pairs evaluated, skips) stay reachable after the live
	 * progress panel goes away. Renders nothing when the run recorded no events.
	 *
	 * @param array<int, array<string, mixed>> $events Newest first.
	 */
	private function render_analysis_log( array $events ): void {
		if ( $events === array() ) {
			return;
		}
		echo '<details style="margin:0.75em 0;">';
		echo '<summary style="cursor:pointer;color:#2271b1;font-size:13px;">' . esc_html__( 'Show technical details', 'marketbasketanalysis' ) . '</summary>';
		echo '<ul style="list-style:none;margin:0.5em 0 0;padding:0.6em 0.75em;border:1px solid #e3e6f0;border-radius:4px;background:#f6f7f7;max-height:260px;overflow-y:auto;font-size:12px;">';
		foreach ( $events as $event ) {
			printf(
				'<li style="padding:0.15em 0;color:#3c434a;"><span style="color:#646970;">%s</span> %s</li>',
				esc_html( (string) ( $event['ts'] ?? '' ) ),
				esc_html( (string) ( $event['message'] ?? '' ) )
			);
		}
		echo '</ul>';
		echo '</details>';
	}

	/**
	 * The low-order soft fork (spec Case B): two explicit choices instead of a
	 * dead end or a hard block. WC port of the BC LowOrderNextSteps card.
	 */
	private function render_low_order_fork( StepRenderContext $context ): void {
		$signals = $context->signals;
		$helpers = $context->helpers;

		echo '<p>' . esc_html__( 'Your store has a small order history right now, so order mining alone finds only a handful of pairs. Here is what each choice does; pick how you want to continue.', 'marketbasketanalysis' ) . '</p>';

		// Choice A: AI catalog pairing, right here.
		echo '<div style="border:1px solid #e3e6f0;border-radius:4px;padding:0.9em 1em;margin:0 0 0.75em;background:#fff;">';
		echo '<div style="font-weight:600;color:#1d2327;">' . esc_html__( 'Use AI to suggest bundles', 'marketbasketanalysis' ) . '</div>';
		echo '<p style="margin:0.3em 0 0.6em;color:#646970;font-size:13px;">' . esc_html__( 'Bring your own Anthropic or OpenAI key and we pair your catalog into bundles right now, no order history needed. This is the fastest way to get recommendations on a new store.', 'marketbasketanalysis' ) . '</p>';
		if ( ! $signals->llm_key_configured ) {
			LlmKeyWalkthrough::render(
				array(
					'heading'      => __( 'Generate bundles with AI, no order history needed', 'marketbasketanalysis' ),
					'intro'        => __( 'MarketBasketAnalysis uses an AI key you bring yourself to pair your catalog into bundles, so you get recommendations on day one without waiting for sales data. Set it up in four quick steps:', 'marketbasketanalysis' ),
					'refresh_note' => false,
				)
			);
			echo '<p style="margin:0.5em 0 0;color:#646970;font-size:13px;">' . esc_html__( 'Once your key is saved, come back here and the AI run unlocks below.', 'marketbasketanalysis' ) . '</p>';
		} else {
			$helpers->inline_run(
				array(
					'run_label'     => __( 'Pair your catalog with AI', 'marketbasketanalysis' ),
					'running_label' => __( 'Generating AI pairing from your catalog', 'marketbasketanalysis' ),
					'done_label'    => __( 'Your AI bundles are ready. Review them in the next step.', 'marketbasketanalysis' ),
					'jobs_url'      => $context->jobs_url,
					'engine'        => 'ai_catalog',
				)
			);
		}
		echo '</div>';

		// Choice B: continue setup now, mine again later. Marks the run step
		// handled (the only key the set-step whitelist accepts) and advances to
		// widget setup.
		echo '<div style="border:1px solid #e3e6f0;border-radius:4px;padding:0.9em 1em;margin:0 0 0.5em;background:#fff;">';
		echo '<div style="font-weight:600;color:#1d2327;">' . esc_html__( 'Wait and re-run later', 'marketbasketanalysis' ) . '</div>';
		echo '<p style="margin:0.3em 0 0.6em;color:#646970;font-size:13px;">' . esc_html__( 'Finish the rest of setup now. The analysis runs again on its own as new orders come in, and you can start a run any time from the Jobs page.', 'marketbasketanalysis' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;">';
		wp_nonce_field( \MarketBasketAnalysis\WooCommerce\Admin\OnboardingHub::NONCE_SET_STEP );
		echo '<input type="hidden" name="action" value="' . esc_attr( \MarketBasketAnalysis\WooCommerce\Admin\OnboardingHub::ACTION_SET_STEP ) . '" />';
		echo '<input type="hidden" name="step" value="widget" />';
		echo '<input type="hidden" name="mark_done" value="run" />';
		echo '<button type="submit" class="button">' . esc_html__( 'Continue setup', 'marketbasketanalysis' ) . '</button>';
		echo '</form>';
		echo '</div>';
	}
}
