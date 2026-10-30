<?php
/**
 * Shared rendering primitives for the onboarding step bodies.
 *
 * The pieces every step body reuses: callouts, CTA buttons, the in-hub mining
 * run affordance, the review value-loop blocks (top opportunities, first
 * attributed proof, taste-of-pro, catalog-enrichment teaser), the explore-more
 * discovery list, the LLM-key walkthrough, and money formatting. Extracted out
 * of the old OnboardingHub monolith so each StepRenderer stays focused on its
 * own copy + flow and reads these through one helper.
 *
 * Every dynamic value is escaped at the point of output (esc_html / esc_attr /
 * esc_url / number_format_i18n). Present tense, no em-dashes in user copy.
 *
 * WooCommerce analog of the shared bits in the BigCommerce step components +
 * onboardingData / stepStyles helpers.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding\Steps;

use MarketBasketAnalysis\WooCommerce\Admin\AdminAssets;
use MarketBasketAnalysis\WooCommerce\Admin\ApiKeyAdminPage;
use MarketBasketAnalysis\WooCommerce\Admin\CatalogEnrichmentPage;
use MarketBasketAnalysis\WooCommerce\Admin\ExperimentsPage;
use MarketBasketAnalysis\WooCommerce\Admin\Help;
use MarketBasketAnalysis\WooCommerce\Admin\Kses;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\ResultsMetrics;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\StoreMetrics;
use MarketBasketAnalysis\WooCommerce\Admin\SettingsPage;
use MarketBasketAnalysis\WooCommerce\Admin\WeeklyPlanPage;

defined( 'ABSPATH' ) || exit;

final class StepRenderHelpers {

	/**
	 * A POST form carrying a `step` value (set-step). Style is "primary"
	 * (button-primary), "secondary" (plain button), or "link". $label_html is
	 * pre-escaped by the caller.
	 */
	public function step_button( string $action, string $nonce, string $step, string $label_html, string $style ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;display:inline;">';
		wp_nonce_field( $nonce );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		echo '<input type="hidden" name="step" value="' . esc_attr( $step ) . '" />';
		$this->print_button( $label_html, $style );
		echo '</form>';
	}

	/**
	 * A POST form with no step payload (set-ai-engine / dismiss / complete /
	 * restart). When $confirm_message is non-empty, the form carries it in a
	 * data-mbawoo-confirm attribute; assets/js/admin-confirm.js shows a
	 * confirm() on submit and aborts on cancel (used only by the destructive
	 * restart).
	 */
	public function button_form( string $action, string $nonce, string $label_html, string $style, string $confirm_message = '' ): void {
		if ( $confirm_message !== '' ) {
			AdminAssets::enqueue_script( AdminAssets::SCRIPT_CONFIRM );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;display:inline;" data-mbawoo-confirm="' . esc_attr( $confirm_message ) . '">';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;display:inline;">';
		}
		wp_nonce_field( $nonce );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		$this->print_button( $label_html, $style );
		echo '</form>';
	}

	/**
	 * Print a submit button in one of three styles. $label_html may carry an
	 * entity such as &rarr;; it is run through wp_kses() as it is printed.
	 */
	public function print_button( string $label_html, string $style ): void {
		if ( $style === 'link' ) {
			printf(
				'<button type="submit" class="button-link" style="background:none;border:none;color:#646970;text-decoration:underline;cursor:pointer;font-size:13px;padding:0;">%s</button>',
				wp_kses( $label_html, Kses::allowed() )
			);
			return;
		}
		printf(
			'<button type="submit" class="button %s">%s</button>',
			esc_attr( $style === 'primary' ? 'button-primary' : '' ),
			wp_kses( $label_html, Kses::allowed() )
		);
	}

	/** A primary or secondary CTA link styled as a WP button. $label is raw. */
	public function cta( string $url, string $label, bool $primary ): void {
		printf(
			'<p><a class="button %s" href="%s">%s</a></p>',
			esc_attr( $primary ? 'button-primary' : '' ),
			esc_url( $url ),
			esc_html( $label )
		);
	}

	/** A muted warning callout. $text is raw (escaped here). */
	public function callout_warn( string $text ): void {
		printf(
			'<p style="background:#fcf9e8;border:1px solid #f0e6a6;color:#674e00;border-radius:4px;padding:0.6em 0.8em;font-size:13px;line-height:1.5;">%s</p>',
			esc_html( $text )
		);
	}

	/**
	 * Render the in-hub mining run affordance, metrics-first: the WooCommerce
	 * analog of the BigCommerce RunAnalysisStep opener + MiningProgress. When a
	 * StoreMetrics is supplied the opener leads with a two-column metrics cell
	 * (completed orders / order-history span / customers + a verdict + the AI
	 * features list on the LEFT, the live mining status + progress bar on the
	 * RIGHT); below it an activity cell pairs a fixed-height scrolling LIVE
	 * ACTIVITY card with a WHILE YOU WAIT carousel. Everything is driven in place
	 * by assets/js/onboarding-run.js: clicking Run posts the run AJAX action,
	 * then the script polls the status action and fills the bar, phase label, and
	 * activity feed, so the merchant never leaves the hub. On the terminal done
	 * tick the status turns green ("Analysis complete", it STAYS visible) and the
	 * JS reveals the hub's forward button (no auto-advance).
	 *
	 * @param array{
	 *   run_label:string, running_label:string, done_label:string, jobs_url:string,
	 *   engine?:string, autostart?:bool, run_complete?:bool, metrics?:?StoreMetrics
	 * } $args run_label/running_label = button text; done_label = success line;
	 *         jobs_url = out-of-band fallback; engine (optional) rides the run POST
	 *         (whitelisted server-side) so a step can run ai_catalog without
	 *         flipping the store default; autostart = a run is ALREADY in flight
	 *         at render (the zero-decision auto-run) so the button starts hidden +
	 *         the panel polls immediately; run_complete = render the static green
	 *         "Analysis complete" state (a finished job, no live run); metrics =
	 *         the store metrics for the metrics-first cell (null = no metrics cell).
	 */
	public function inline_run( array $args ): void {
		// These four keys are required by the @param array shape, so a null
		// coalesce on them is redundant (phpstan nullCoalesce.offset).
		$run_label     = (string) $args['run_label'];
		$running_label = (string) $args['running_label'];
		$done_label    = (string) $args['done_label'];
		$jobs_url      = (string) $args['jobs_url'];
		$engine        = (string) ( $args['engine'] ?? '' );
		$autostart     = (bool) ( $args['autostart'] ?? false );
		$run_complete  = (bool) ( $args['run_complete'] ?? false );
		$metrics       = ( $args['metrics'] ?? null ) instanceof StoreMetrics ? $args['metrics'] : null;

		// The status panel shows whenever a run is live (autostart) OR already
		// finished (run_complete, static green). The activity + while-you-wait
		// cell shows only while a run is LIVE; a finished static render skips it.
		$status_open   = $autostart || $run_complete;
		$activity_open = $autostart;

		printf(
			'<div class="mbawoo-onboarding-run" style="margin:0.75em 0;" data-autostart="%s" data-complete="%s">',
			esc_attr( $autostart ? '1' : '0' ),
			esc_attr( $run_complete ? '1' : '0' )
		);

		// The run button + live status. With metrics, these sit in the RIGHT
		// column of the metrics cell; without, they stack on their own. The
		// button is hidden whenever the status panel is already showing.
		$button = sprintf(
			'<button type="button" class="button button-primary mbawoo-run-button" data-run-label="%1$s" data-running-label="%2$s"%3$s%4$s>%1$s</button>',
			esc_attr( $run_label ),
			esc_attr( $running_label ),
			'' !== $engine ? ' data-engine="' . esc_attr( $engine ) . '"' : '',
			$status_open ? ' hidden' : ''
		);
		$status = $this->mining_status_markup( $status_open, $run_complete );

		if ( $metrics !== null ) {
			$this->render_metrics_section( $metrics, $button . $status );
		} else {
			echo wp_kses( $button, Kses::allowed() );
			echo wp_kses( $status, Kses::allowed() );
		}

		// SECOND CELL: the live activity feed + the "while you wait" carousel,
		// both uniform cards, mirroring the BigCommerce MiningProgress body.
		// Hidden until a run is live / done, then revealed by the JS.
		printf(
			'<div class="mbawoo-run-activity"%s style="display:flex;flex-wrap:wrap;gap:1.1em;align-items:stretch;margin:1em 0 0;">',
			esc_attr( $activity_open ? '' : ' hidden' )
		);
		echo '<div style="flex:1 1 320px;min-width:0;">';
		$this->live_activity_card();
		echo '</div>';
		echo '<div style="flex:1 1 280px;min-width:0;">';
		$this->while_you_wait_carousel();
		echo '</div>';
		echo '</div>';

		printf(
			'<p class="mbawoo-run-done" hidden style="display:inline-block;margin:0.75em 0 0;padding:0.35em 0.6em;background:#e3f0e6;color:#0a6c2c;border-radius:4px;font-size:0.9em;">&#10003; %s</p>',
			esc_html( $done_label )
		);

		// Strongest-pairs reveal: hidden until the run completes, then filled in
		// place by the JS from the status poll's `pairs` payload. (WooCommerce
		// keeps this completion aha; the BigCommerce panel dropped it.)
		echo '<div class="mbawoo-run-pairs" hidden style="margin:0.85em 0 0;background:#f5f7ff;border:1px solid #d8e0ff;border-radius:4px;padding:0.85em 1em;">';
		echo '<div style="font-weight:600;color:#1a3a8f;margin-bottom:0.4em;">' . esc_html__( 'Your strongest pairs', 'marketbasketanalysis' ) . '</div>';
		echo '<ul class="mbawoo-run-pairs-list" style="list-style:none;margin:0;padding:0;line-height:1.6;"></ul>';
		echo '<p class="mbawoo-run-pairs-empty" hidden style="color:#646970;font-size:13px;margin:0;">' . esc_html__( 'No pairs surfaced this run. You likely need more multi-item order volume, or you can lower the thresholds in Settings and run again.', 'marketbasketanalysis' ) . '</p>';
		echo '</div>';

		// No-JS / out-of-band fallback: the Jobs page runs the same job.
		printf(
			'<p style="margin:0.75em 0 0;color:#646970;font-size:13px;">%s <a href="%s">%s</a></p>',
			esc_html__( 'Prefer the full Jobs page?', 'marketbasketanalysis' ),
			esc_url( $jobs_url ),
			esc_html__( 'Run and watch progress there', 'marketbasketanalysis' )
		);

		echo '</div>';
	}

	/**
	 * The live mining status block for the metrics cell's right column: a status
	 * heading (green "Analysis complete" once settled, else the live phase), a
	 * subtext line, an orders-processed readout, and the progress bar. Returns
	 * markup so the caller can place it beside the run button. Driven live by the
	 * poller; a run_complete render is the static green finished state.
	 */
	private function mining_status_markup( bool $visible, bool $complete ): string {
		$head_color = $complete ? '#0a6c2c' : '#0a4b78';
		$phase_text = $complete
			? esc_html__( 'Analysis complete', 'marketbasketanalysis' )
			: esc_html__( 'Starting your analysis', 'marketbasketanalysis' );
		$sub_text   = $complete
			? esc_html__( 'Your analysis is done. Your results are ready in the next step.', 'marketbasketanalysis' )
			: esc_html__( 'This updates on its own while the job runs. You can leave it open.', 'marketbasketanalysis' );
		$bar_width  = $complete ? '100%' : '0';
		$bar_color  = $complete ? '#0a6c2c' : '#2271b1';
		$spinner    = $complete ? '' : '<span class="spinner is-active" style="float:none;margin:0 0 0 6px;"></span>';

		$out  = sprintf(
			'<div class="mbawoo-run-status" role="status" aria-live="polite"%s>',
			$visible ? '' : ' hidden'
		);
		$out .= sprintf(
			'<div class="mbawoo-run-status-head" style="font-size:1.35em;font-weight:700;line-height:1.2;color:%s;"><span class="mbawoo-run-phase">%s</span>%s</div>',
			esc_attr( $head_color ),
			$phase_text,
			$spinner
		);
		$out .= sprintf(
			'<p class="mbawoo-run-status-sub" style="font-size:0.9em;color:#646970;margin:0.35em 0 0.6em;">%s</p>',
			$sub_text
		);
		$out .= '<div class="mbawoo-run-readout" style="font-size:0.9em;color:#3c434a;margin-bottom:0.4em;"></div>';
		$out .= '<div style="height:12px;border-radius:999px;background:#dbe4ff;overflow:hidden;">';
		$out .= sprintf(
			'<div class="mbawoo-run-bar" style="height:100%%;width:%s;background:%s;border-radius:999px;transition:width 0.4s ease;"></div>',
			esc_attr( $bar_width ),
			esc_attr( $bar_color )
		);
		$out .= '</div>';
		$out .= '</div>';
		return $out;
	}

	/**
	 * Render the metrics-first opener's two-column cell: the store-metric tiles +
	 * verdict + AI features on the LEFT, and the supplied right-column markup (the
	 * run button + live status) on the RIGHT. Shared by the run affordance and the
	 * standalone metrics block (low-order fork), so the "we see your data" cell
	 * reads identically in both.
	 */
	private function render_metrics_section( StoreMetrics $metrics, string $right_html ): void {
		echo '<section style="display:flex;flex-wrap:wrap;gap:1.5em;align-items:flex-start;border:1px solid #dcdcde;border-radius:8px;background:#f6f7f7;padding:1.1em 1.25em;">';
		echo '<div style="flex:1 1 300px;min-width:0;">';
		$this->store_metrics_left( $metrics );
		echo '</div>';
		if ( $right_html !== '' ) {
			echo '<div style="flex:1.25 1 340px;min-width:0;">';
			echo wp_kses( $right_html, Kses::allowed() );
			echo '</div>';
		}
		echo '</section>';
	}

	/**
	 * The metrics-first "we see your data" cell on its own (no run controls), for
	 * callers that render their own next action below it (the low-order fork).
	 */
	public function store_metrics_block( StoreMetrics $metrics ): void {
		$this->render_metrics_section( $metrics, '' );
	}

	/**
	 * The metrics-first opener's LEFT column: the store-metric tiles (completed
	 * orders, order-history span, customers), a verdict shown ONLY when there are
	 * not enough orders (or the count is unreadable), and the AI-features list
	 * where each feature links to its own help doc. Port of the BigCommerce
	 * StoreMetricsBlock left column.
	 */
	private function store_metrics_left( StoreMetrics $m ): void {
		$tiles = array();
		if ( $m->total_orders !== null ) {
			$tiles[] = array(
				'label' => __( 'Completed orders', 'marketbasketanalysis' ),
				'value' => number_format_i18n( $m->total_orders ),
			);
		}
		$span = StoreMetrics::history_span( $m->oldest_order_date );
		if ( $span !== null && $span !== '' ) {
			$tiles[] = array(
				'label' => __( 'Order history', 'marketbasketanalysis' ),
				'value' => $span,
			);
		}
		if ( $m->customer_count !== null ) {
			$tiles[] = array(
				'label' => __( 'Customers', 'marketbasketanalysis' ),
				'value' => number_format_i18n( $m->customer_count ),
			);
		}

		if ( $tiles !== array() ) {
			echo '<div style="display:flex;flex-wrap:wrap;gap:1.75em;margin-bottom:0.85em;">';
			foreach ( $tiles as $tile ) {
				echo '<div style="min-width:110px;">';
				printf(
					'<div style="font-size:1.7em;font-weight:700;color:#1d2327;line-height:1.1;">%s</div>',
					esc_html( (string) $tile['value'] )
				);
				printf(
					'<div style="font-size:0.82em;color:#646970;margin-top:0.15em;">%s</div>',
					esc_html( (string) $tile['label'] )
				);
				echo '</div>';
			}
			echo '</div>';
		} else {
			echo '<p style="margin:0 0 0.85em;color:#646970;">' . esc_html__( 'Reading your store data.', 'marketbasketanalysis' ) . '</p>';
		}

		// A verdict ONLY when there are NOT enough orders to mine (the "enough"
		// case shows nothing, so the cell stays uncluttered). When the count is
		// unreadable, stay NEUTRAL rather than labeling an established store new.
		if ( ! $m->has_enough_for_data ) {
			if ( ! $m->orders_known ) {
				echo '<p style="font-size:1.02em;font-weight:600;color:#3c434a;margin:0 0 0.5em;">'
					. esc_html__( 'We are reading your order history. Your analysis runs on whatever orders we can read.', 'marketbasketanalysis' )
					. '</p>';
			} else {
				echo '<p style="font-size:1.05em;font-weight:600;color:#2271b1;margin:0 0 0.5em;">'
					. '<span aria-hidden="true">&#9889;</span> '
					. esc_html__( 'You do not have many orders yet, so we pair your products with built-in AI, giving you recommendations without waiting for sales data.', 'marketbasketanalysis' )
					. '</p>';
			}
		}

		// The AI-features list, each linked to its own help doc (WooCommerce
		// analog of the BigCommerce AI_FEATURES list).
		$features = array(
			array( __( 'AI-written bundle names and descriptions', 'marketbasketanalysis' ), Help::CAMPAIGN_AI_MODEL ),
			array( __( 'Cold-start pairings from your catalog', 'marketbasketanalysis' ), Help::CAMPAIGN_MINING_ENGINE ),
			array( __( 'A weekly action plan', 'marketbasketanalysis' ), Help::CAMPAIGN_WEEKLY_PLAN ),
			array( __( 'An AI assistant you can ask about your store', 'marketbasketanalysis' ), Help::CAMPAIGN_AI_MODEL ),
		);

		echo '<p style="margin:0.75em 0 0.35em;font-size:0.9em;font-weight:600;color:#1d2327;">' . esc_html__( 'We also use AI to enrich your results:', 'marketbasketanalysis' ) . '</p>';
		echo '<ul style="margin:0;padding-left:1.15em;font-size:0.9em;color:#3c434a;line-height:1.7;">';
		foreach ( $features as $feature ) {
			printf(
				'<li><a href="%s" target="_blank" rel="noopener noreferrer" style="color:#2271b1;font-weight:600;text-decoration:none;">%s</a></li>',
				esc_url( Help::url( (string) $feature[1] ) ),
				esc_html( (string) $feature[0] )
			);
		}
		echo '</ul>';
	}

	/**
	 * The LIVE ACTIVITY card: a fixed-height scrolling stream of the running
	 * job's diagnostic events (newest first), filled in place by the poller from
	 * the status action's `activity` payload. A uniform white card matching the
	 * WHILE YOU WAIT carousel. Renders empty until the first event lands.
	 */
	private function live_activity_card(): void {
		echo '<div style="background:#fff;border:1px solid #c5d9ed;border-radius:8px;padding:0.9em 1em;box-sizing:border-box;">';
		echo '<div style="font-size:0.72em;font-weight:700;color:#0a4b78;text-transform:uppercase;letter-spacing:0.03em;margin-bottom:0.4em;">' . esc_html__( 'Live activity', 'marketbasketanalysis' ) . '</div>';
		echo '<ol class="mbawoo-run-activity-list" style="list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:0.3em;max-height:260px;overflow-y:auto;">';
		echo '<li class="mbawoo-run-activity-empty" style="color:#646970;font-size:13px;">' . esc_html__( 'Waiting for the first activity from your run.', 'marketbasketanalysis' ) . '</li>';
		echo '</ol>';
		echo '</div>';
	}

	/**
	 * The WHILE YOU WAIT carousel: a uniform white card rotating through a few
	 * shipped-feature highlights so the merchant has something useful to read
	 * while a run finishes. Every slide is server-rendered (text only, no remote
	 * assets, WP.org compliant); the run JS rotates visibility and pauses on
	 * hover. Port of the BigCommerce FeatureCarousel (text portion).
	 */
	private function while_you_wait_carousel(): void {
		$slides = $this->feature_highlights();

		echo '<div class="mbawoo-run-wait" style="background:#fff;border:1px solid #c5d9ed;border-radius:8px;padding:0.9em 1em;height:100%;box-sizing:border-box;">';
		echo '<div style="font-size:0.72em;font-weight:700;color:#0a4b78;text-transform:uppercase;letter-spacing:0.03em;margin-bottom:0.5em;">' . esc_html__( 'While you wait', 'marketbasketanalysis' ) . '</div>';
		echo '<ul class="mbawoo-run-wait-list" aria-live="polite" style="list-style:none;margin:0;padding:0;">';
		$first = true;
		foreach ( $slides as $slide ) {
			printf(
				'<li class="mbawoo-run-wait-slide"%s>',
				esc_attr( $first ? '' : ' hidden' )
			);
			printf(
				'<span style="display:inline-block;background:#eaf0ff;color:#2271b1;border-radius:4px;padding:0.1em 0.45em;font-size:0.66em;font-weight:700;text-transform:uppercase;letter-spacing:0.03em;">%s</span>',
				esc_html( (string) $slide['feature'] )
			);
			printf(
				'<div style="font-size:1.02em;font-weight:600;color:#1d2327;line-height:1.3;margin:0.4em 0 0.25em;">%s</div>',
				esc_html( (string) $slide['headline'] )
			);
			printf(
				'<p style="margin:0;font-size:0.86em;color:#3c434a;line-height:1.45;">%s</p>',
				esc_html( (string) $slide['lift'] )
			);
			echo '</li>';
			$first = false;
		}
		echo '</ul>';
		echo '</div>';
	}

	/**
	 * The WHILE YOU WAIT rotation set: shipped features only, present tense, no
	 * invented statistics (mirrors the honesty rules on the BigCommerce
	 * featureHighlights). Each is an eyebrow feature name, a benefit headline, and
	 * one line on how it lifts sales.
	 *
	 * @return array<int, array{feature:string, headline:string, lift:string}>
	 */
	private function feature_highlights(): array {
		return array(
			array(
				'feature'  => __( 'Profit-ranked bundles', 'marketbasketanalysis' ),
				'headline' => __( 'Publish your strongest pairs as real cart discounts', 'marketbasketanalysis' ),
				'lift'     => __( 'Bundling products people already buy together lifts average order value.', 'marketbasketanalysis' ),
			),
			array(
				'feature'  => __( 'Storefront widgets', 'marketbasketanalysis' ),
				'headline' => __( 'Recommend from your own sales data, not a generic catalog', 'marketbasketanalysis' ),
				'lift'     => __( 'A Frequently Bought Together block adds more items per order.', 'marketbasketanalysis' ),
			),
			array(
				'feature'  => __( 'Smart substitutes', 'marketbasketanalysis' ),
				'headline' => __( 'Show shoppers an alternative when a product is out of stock', 'marketbasketanalysis' ),
				'lift'     => __( 'Offering a close match recovers sales you would otherwise lose.', 'marketbasketanalysis' ),
			),
			array(
				'feature'  => __( 'Weekly action plan', 'marketbasketanalysis' ),
				'headline' => __( 'See the few highest-impact moves, explained in plain language', 'marketbasketanalysis' ),
				'lift'     => __( 'Knowing what to do next lets you act faster on what the data finds.', 'marketbasketanalysis' ),
			),
			array(
				'feature'  => __( 'AI catalog pairing', 'marketbasketanalysis' ),
				'headline' => __( 'Pair cold-start and brand-new products with your own AI key', 'marketbasketanalysis' ),
				'lift'     => __( 'Suggested pairings give new products coverage from day one.', 'marketbasketanalysis' ),
			),
			array(
				'feature'  => __( 'Catalog enrichment', 'marketbasketanalysis' ),
				'headline' => __( 'Fill in thin listings with AI-written descriptions', 'marketbasketanalysis' ),
				'lift'     => __( 'Richer product copy improves how shoppers find your catalog.', 'marketbasketanalysis' ),
			),
			array(
				'feature'  => __( 'Post-purchase recommendations', 'marketbasketanalysis' ),
				'headline' => __( 'Recommend a follow-up the moment an order is placed', 'marketbasketanalysis' ),
				'lift'     => __( 'A relevant add-on on the thank-you page brings shoppers back.', 'marketbasketanalysis' ),
			),
		);
	}

	/**
	 * The review step's results-metrics block: the WooCommerce analog of the
	 * BigCommerce ResultsMetricsBlock. A row of high-level output metrics
	 * (product pairings found, bundle opportunities, and the TOTAL estimated
	 * monthly lift across ALL active opportunities) plus a brief value statement.
	 * Renders nothing until the analysis produced content, so the numbers are
	 * always real.
	 */
	public function results_metrics_block( ResultsMetrics $r ): void {
		if ( ! $r->has_content() ) {
			return;
		}

		$tiles = array();
		if ( $r->pairings_found > 0 ) {
			$tiles[] = array(
				'label' => __( 'Product pairings found', 'marketbasketanalysis' ),
				'value' => number_format_i18n( $r->pairings_found ),
			);
		}
		$tiles[] = array(
			'label' => __( 'Bundle opportunities', 'marketbasketanalysis' ),
			'value' => number_format_i18n( $r->bundle_opportunities ),
		);
		if ( $r->total_monthly_lift > 0.0 ) {
			$tiles[] = array(
				'label' => __( 'Estimated monthly lift', 'marketbasketanalysis' ),
				'value' => $this->format_money( $r->total_monthly_lift, $this->store_currency() ),
			);
		}

		echo '<section style="border:1px solid #dcdcde;border-radius:8px;background:#f6f7f7;padding:1.1em 1.25em;margin:0 0 1.25em;">';
		echo '<div style="display:flex;flex-wrap:wrap;gap:1.75em;margin-bottom:0.7em;">';
		foreach ( $tiles as $tile ) {
			echo '<div style="min-width:110px;">';
			printf(
				'<div style="font-size:1.7em;font-weight:700;color:#1d2327;line-height:1.1;">%s</div>',
				esc_html( (string) $tile['value'] )
			);
			printf(
				'<div style="font-size:0.82em;color:#646970;margin-top:0.15em;">%s</div>',
				esc_html( (string) $tile['label'] )
			);
			echo '</div>';
		}
		echo '</div>';
		printf(
			'<p style="margin:0;font-size:0.95em;color:#3c434a;line-height:1.5;"><strong>%s</strong> %s</p>',
			esc_html__( 'We turned your orders into ranked bundle opportunities.', 'marketbasketanalysis' ),
			esc_html__( 'Approve the strongest picks below to earn more per order.', 'marketbasketanalysis' )
		);
		echo '</section>';
	}

	/**
	 * AHA #4: the first attributed order proof banner. Shown only once a live
	 * bundle / recommendation has earned its first credited order.
	 *
	 * @param array{revenue:float, currency:string}|null $first
	 */
	public function first_attributed( ?array $first ): void {
		if ( $first === null ) {
			return;
		}
		printf(
			'<p style="background:#e3f0e6;border:1px solid #b8d8c1;color:#0a6c2c;border-radius:4px;padding:0.6em 0.9em;font-size:0.92em;margin:0 0 1em;">&#127881; %s <strong>%s</strong>.</p>',
			esc_html__( 'MarketBasketAnalysis influenced its first order:', 'marketbasketanalysis' ),
			esc_html( $this->format_money( (float) $first['revenue'], (string) $first['currency'] ) )
		);
	}

	/**
	 * Render the top-opportunities list for the review step: each pick shows
	 * its products, its projected monthly value (aha #2) LABELLED as profit or
	 * revenue (B8), the confidence / lift signals, and the plain-English "why
	 * this rec" gloss (aha #3). Each ALREADY-bundled pick links to ITS OWN
	 * bundle on the storefront (B5).
	 *
	 * @param array<int, array<string, mixed>> $opps
	 */
	public function top_opportunities( array $opps ): void {
		echo '<div style="border:1px solid #e3e6f0;border-radius:4px;overflow:hidden;">';
		foreach ( $opps as $opp ) {
			echo '<div style="padding:0.7em 0.9em;border-top:1px solid #f0f0f1;">';

			// The bundle header: each product name shown with a small thumbnail
			// beside it (matching the BigCommerce / Shopify ReviewStep), the
			// antecedent product(s) then a muted "and" then the consequent. When
			// the per-product item shape is present (the current payload) the
			// header renders from it; it falls back to the plain joined
			// antecedent / consequent strings so an older payload still renders.
			$this->opportunity_header( $opp );

			// AHA #2 / B8: projected $/mo when known, LABELLED profit vs revenue
			// so a revenue figure is never shown styled as profit.
			if ( $opp['est_monthly_lift'] !== null ) {
				$kind_label = ( $opp['est_monthly_lift_kind'] ?? 'revenue' ) === 'profit'
					? __( 'est. profit lift', 'marketbasketanalysis' )
					: __( 'est. revenue lift', 'marketbasketanalysis' );
				printf(
					'<div style="color:#0a6c2c;font-weight:700;font-size:0.95em;margin-top:0.15em;">~%s %s <span style="color:#646970;font-weight:500;font-size:0.85em;">%s</span></div>',
					esc_html( $this->format_money( (float) $opp['est_monthly_lift'], $this->store_currency() ) ),
					esc_html__( '/ month', 'marketbasketanalysis' ),
					esc_html( $kind_label )
				);
			}

			$meta = array();
			if ( $opp['confidence'] !== null ) {
				$meta[] = sprintf(
					/* translators: %d: confidence percentage (0-100) */
					esc_html__( '%d%% confidence', 'marketbasketanalysis' ),
					(int) round( max( 0.0, min( 1.0, (float) $opp['confidence'] ) ) * 100 )
				);
			}
			if ( $opp['lift'] !== null ) {
				$meta[] = sprintf(
					/* translators: %s: lift multiplier, e.g. 2.4 */
					esc_html__( '%sx lift', 'marketbasketanalysis' ),
					number_format( (float) $opp['lift'], 1 )
				);
			}
			if ( $meta !== array() ) {
				printf(
					'<div style="color:#646970;font-size:13px;margin-top:0.15em;">%s</div>',
					esc_html( implode( ' · ', $meta ) )
				);
			}

			// AHA #3: plain-English "why this rec" gloss.
			if ( (string) $opp['why_gloss'] !== '' ) {
				printf(
					'<div style="color:#646970;font-size:13px;margin-top:0.15em;font-style:italic;">%s</div>',
					esc_html( (string) $opp['why_gloss'] )
				);
			}

			// B5: a per-row storefront deep-link to THIS pick's own live bundle,
			// resolved off its own anchor product. Only present once this pick is
			// bundled and its product page resolves.
			$row_url = isset( $opp['storefront_url'] ) ? (string) $opp['storefront_url'] : '';
			if ( $row_url !== '' ) {
				printf(
					'<div style="margin-top:0.3em;"><a href="%s" target="_blank" rel="noopener">%s</a></div>',
					esc_url( $row_url ),
					esc_html__( 'View this bundle on your storefront', 'marketbasketanalysis' )
				);
			}

			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * The bundle header line for one review row: the antecedent product(s), a
	 * muted "and", then the consequent, each name preceded by a small product
	 * thumbnail. Renders from the structured per-product `antecedent_items` /
	 * `consequent_item` shape when present; falls back to the plain joined
	 * `antecedent` / `consequent` label strings otherwise, so the header always
	 * renders even for an older payload without images.
	 *
	 * @param array<string, mixed> $opp One top-opportunity row.
	 */
	private function opportunity_header( array $opp ): void {
		$antecedent_items = isset( $opp['antecedent_items'] ) && is_array( $opp['antecedent_items'] )
			? $opp['antecedent_items']
			: array();
		$consequent_item  = isset( $opp['consequent_item'] ) && is_array( $opp['consequent_item'] )
			? $opp['consequent_item']
			: array();

		if ( $antecedent_items === array() && $consequent_item === array() ) {
			printf(
				'<div style="font-weight:600;color:#1d2327;">%s <span style="color:#646970;font-weight:400;">%s</span> %s</div>',
				esc_html( (string) $opp['antecedent'] ),
				esc_html__( 'and', 'marketbasketanalysis' ),
				esc_html( (string) $opp['consequent'] )
			);
			return;
		}

		echo '<div style="display:flex;align-items:center;flex-wrap:wrap;gap:0.4em 0.5em;font-weight:600;color:#1d2327;">';
		$first = true;
		foreach ( $antecedent_items as $item ) {
			if ( ! $first ) {
				echo '<span style="color:#646970;font-weight:400;">+</span>';
			}
			$this->product_chip( is_array( $item ) ? $item : array() );
			$first = false;
		}
		printf(
			'<span style="color:#646970;font-weight:400;">%s</span>',
			esc_html__( 'and', 'marketbasketanalysis' )
		);
		$this->product_chip( $consequent_item );
		echo '</div>';
	}

	/**
	 * One product "chip" in the bundle header: a small thumbnail followed by the
	 * product name, kept together on one line.
	 *
	 * @param array<string, mixed> $item A product item ({name, image}).
	 */
	private function product_chip( array $item ): void {
		$name  = isset( $item['name'] ) ? (string) $item['name'] : '';
		$image = isset( $item['image'] ) ? (string) $item['image'] : '';
		echo '<span style="display:inline-flex;align-items:center;gap:0.4em;">';
		$this->product_thumb( $image );
		echo '<span>' . esc_html( $name ) . '</span>';
		echo '</span>';
	}

	/**
	 * A small square product thumbnail for the review header. Renders the
	 * resolved image when a URL is present; otherwise a neutral gray placeholder
	 * box (never a broken image). The image is decorative next to the product
	 * name, so it carries an empty alt and is hidden from assistive tech.
	 */
	private function product_thumb( string $url ): void {
		$box = 'width:40px;height:40px;flex:0 0 40px;border-radius:4px;border:1px solid #e3e6f0;background:#f0f0f1;object-fit:cover;display:inline-block;vertical-align:middle;';
		if ( $url !== '' ) {
			printf(
				'<img src="%s" alt="" aria-hidden="true" loading="lazy" style="%s" />',
				esc_url( $url ),
				esc_attr( $box )
			);
			return;
		}
		printf( '<span aria-hidden="true" style="%s"></span>', esc_attr( $box ) );
	}


	/**
	 * AHA #6, catalog-enrichment teaser: a link-only nudge to fill thin product
	 * descriptions with AI. Shows the cached suggestion count when known, a
	 * generic line otherwise.
	 */
	public function catalog_enrichment_teaser( int $count ): void {
		$line = $count > 0
			? sprintf(
				/* translators: %s: number of thin product descriptions AI can fill */
				esc_html( _n( 'AI can fill %s thin product description.', 'AI can fill %s thin product descriptions.', $count, 'marketbasketanalysis' ) ),
				esc_html( number_format_i18n( $count ) )
			)
			: esc_html__( 'AI can fill in your thin product descriptions.', 'marketbasketanalysis' );

		echo '<div style="background:#fff;border:1px solid #e3e6f0;border-radius:4px;padding:0.65em 0.9em;font-size:0.9em;color:#3c434a;margin-top:0.5em;">';
		echo '<span aria-hidden="true">&#10024;</span> ' . wp_kses( $line, Kses::allowed() ) . ' ';
		printf(
			'<a href="%s" style="color:#2271b1;font-weight:600;text-decoration:none;">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . CatalogEnrichmentPage::SLUG ) ),
			esc_html__( 'Open catalog enrichment', 'marketbasketanalysis' )
		);
		echo '</div>';
	}

	/**
	 * The value loop's "see your bundle live" deep-link (used by the review
	 * step for the store-wide anchor link, alongside the per-row B5 links). Null
	 * / empty renders nothing.
	 */
	public function bundle_live_link( ?string $url ): void {
		if ( $url === null || $url === '' ) {
			return;
		}
		printf(
			'<p style="margin:0.6em 0 0;"><a href="%s" target="_blank" rel="noopener">%s</a></p>',
			esc_url( $url ),
			esc_html__( 'View your live bundle on your storefront', 'marketbasketanalysis' )
		);
	}

	/**
	 * The optional "Explore more features" discovery list shown at the end of
	 * the wizard (inside the "done" step). Each item is a value line + a deep
	 * link to the feature; none gate completion.
	 */
	public function explore_more_features(): void {
		$settings_url = admin_url( 'admin.php?page=' . SettingsPage::SLUG );

		$features = array(
			array(
				'title' => __( 'Email recommendations', 'marketbasketanalysis' ),
				'value' => __( 'Add a recommended-products block to your weekly digest email, drawn from the same mining results that power your widgets.', 'marketbasketanalysis' ),
				'url'   => $settings_url . '&tab=notifications#weekly-plan-email',
				'cta'   => __( 'Set up email recommendations', 'marketbasketanalysis' ),
			),
			array(
				'title' => __( 'Storefront widget', 'marketbasketanalysis' ),
				'value' => __( 'Add the Frequently Bought Together block to your product pages so shoppers see recommendations drawn from your own data.', 'marketbasketanalysis' ),
				'url'   => 'https://www.marketbasketanalysis.com/docs/woocommerce#frequently-bought-together-block',
				'cta'   => __( 'Open the widget setup guide', 'marketbasketanalysis' ),
			),
			array(
				'title' => __( 'Weekly action plan', 'marketbasketanalysis' ),
				'value' => __( 'Get a ranked to-do list each week of the moves most likely to lift revenue.', 'marketbasketanalysis' ),
				'url'   => admin_url( 'admin.php?page=' . WeeklyPlanPage::SLUG ),
				'cta'   => __( 'See your weekly plan', 'marketbasketanalysis' ),
			),
			array(
				'title' => __( 'Recommendations API for AI agents', 'marketbasketanalysis' ),
				'value' => __( 'Let AI agents and your own integrations query your product associations over a public endpoint.', 'marketbasketanalysis' ),
				'url'   => admin_url( 'admin.php?page=' . ApiKeyAdminPage::SLUG ),
				'cta'   => __( 'Create an API key', 'marketbasketanalysis' ),
			),
			array(
				'title' => __( 'A/B experiments', 'marketbasketanalysis' ),
				'value' => __( 'Test a storefront surface on versus off and let the data decide what stays live.', 'marketbasketanalysis' ),
				'url'   => admin_url( 'admin.php?page=' . ExperimentsPage::SLUG ),
				'cta'   => __( 'Start an experiment', 'marketbasketanalysis' ),
			),
		);

		echo '<div style="background:#f5f7ff;border:1px solid #d8e0ff;border-radius:4px;padding:1em 1.1em;margin:1.25em 0;">';
		echo '<h3 style="margin:0 0 0.35em;font-size:15px;font-weight:600;color:#1d2327;">' . esc_html__( 'Explore more features', 'marketbasketanalysis' ) . '</h3>';
		echo '<p style="margin:0 0 0.85em;color:#646970;font-size:13px;">' . esc_html__( 'Optional. These are ready whenever you want them. You can finish setup and come back to any of these later.', 'marketbasketanalysis' ) . '</p>';
		echo '<ul style="list-style:none;margin:0;padding:0;">';
		foreach ( $features as $feature ) {
			echo '<li style="padding:0.7em 0;border-top:1px solid #d8e0ff;line-height:1.55;">';
			printf( '<div style="font-weight:600;color:#1d2327;">%s</div>', esc_html( $feature['title'] ) );
			printf( '<p style="margin:0.2em 0 0.4em;color:#3c434a;">%s</p>', esc_html( $feature['value'] ) );

			$is_external = strpos( $feature['url'], 'http' ) === 0;
			if ( $is_external ) {
				printf(
					'<a href="%s" target="_blank" rel="noopener" style="color:#2271b1;font-weight:600;text-decoration:none;">%s</a>',
					esc_url( $feature['url'] ),
					esc_html( $feature['cta'] )
				);
			} else {
				printf(
					'<a href="%s" style="color:#2271b1;font-weight:600;text-decoration:none;">%s</a>',
					esc_url( $feature['url'] ),
					esc_html( $feature['cta'] )
				);
			}
			echo '</li>';
		}
		echo '</ul>';
		echo '</div>';
	}

	/** The store currency code, for the projected-lift figures. Defaults USD. */
	public function store_currency(): string {
		if ( function_exists( 'get_woocommerce_currency' ) ) {
			$code = trim( (string) get_woocommerce_currency() );
			if ( $code !== '' ) {
				return $code;
			}
		}
		return 'USD';
	}

	/**
	 * Format a money amount in the given currency. Prefers wc_price() (store
	 * formatting) when the currency matches the store, falling back to a plain
	 * "CODE amount" so an attributed order in a foreign currency still reads.
	 */
	public function format_money( float $amount, string $currency ): string {
		$currency = strtoupper( substr( trim( $currency ), 0, 3 ) );
		if ( $currency === '' ) {
			$currency = 'USD';
		}
		if ( function_exists( 'wc_price' ) ) {
			$args = $currency === $this->store_currency() ? array() : array( 'currency' => $currency );
			return wp_strip_all_tags( wc_price( $amount, $args ) );
		}
		return $currency . ' ' . number_format( $amount, 2 );
	}
}
