<?php
/**
 * Per-render context handed to each onboarding step body renderer.
 *
 * Bundles the resolved live signals, the (lazily-computed) per-step reads,
 * the common admin URLs, and the shared rendering helpers, so each
 * StepRenderer reads one object instead of a long argument list. The hub
 * builds this once per render and dispatches the active step's body through
 * it.
 *
 * Two lazily-attached groups, each populated only when its step is the
 * active (expanded) one, mirroring the BC loader resolving these off the
 * same signals:
 *
 *   - RUN-only fields (with_run_state): the latest job's id / in-flight
 *     status, whether the zero-decision auto-run started it, and the
 *     analysis-log diagnostic events for the collapsible "View analysis
 *     log" disclosure.
 *   - REVIEW-only value-loop fields (with_value_loop): top opportunities,
 *     first-attributed proof, thin-description count, bundle storefront
 *     deep-link.
 *
 * For every other step they stay at their empty defaults so the other
 * renders pay for no extra queries.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding;

use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\Steps\StepRenderHelpers;

defined( 'ABSPATH' ) || exit;

final class StepRenderContext {

	/**
	 * @param OnboardingSignals               $signals
	 * @param StepRenderHelpers               $helpers
	 * @param string                          $jobs_url
	 * @param string                          $opportunities_url
	 * @param string                          $proposals_url
	 * @param array<int, array<string, mixed>> $top_opportunities      Review only.
	 * @param array{revenue:float, currency:string}|null $first_attributed Review only.
	 * @param int                             $thin_description_count Review only.
	 * @param string|null                     $bundle_storefront_url  Review only.
	 * @param int                             $latest_job_id          Run only: latest mbawoo_jobs row id (0 = none).
	 * @param bool                            $run_in_flight          Run only: the latest job is queued / running.
	 * @param bool                            $auto_started           Run only: the latest job was enqueued by the
	 *                                                                zero-decision auto-run (not a click).
	 * @param array<int, array<string, mixed>> $analysis_log          Run only: diagnostic events for the latest
	 *                                                                job, newest first, for the log disclosure.
	 * @param StoreMetrics|null               $store_metrics          Run only: the metrics-first opener's store metrics
	 *                                                                (completed orders, order-history span, customers).
	 * @param ResultsMetrics|null             $results_metrics        Review only: the results-metrics block's totals
	 *                                                                (pairings found, bundle opportunities, monthly lift).
	 * @param bool                            $no_cost                Run only: the finished run found pairs and no
	 *                                                                product among them has a cost.
	 */
	public function __construct(
		public readonly OnboardingSignals $signals,
		public readonly StepRenderHelpers $helpers,
		public readonly string $jobs_url,
		public readonly string $opportunities_url,
		public readonly string $proposals_url,
		public readonly array $top_opportunities = array(),
		public readonly ?array $first_attributed = null,
		public readonly int $thin_description_count = 0,
		public readonly ?string $bundle_storefront_url = null,
		public readonly int $latest_job_id = 0,
		public readonly bool $run_in_flight = false,
		public readonly bool $auto_started = false,
		public readonly array $analysis_log = array(),
		public readonly ?StoreMetrics $store_metrics = null,
		public readonly ?ResultsMetrics $results_metrics = null,
		public readonly bool $no_cost = false
	) {}

	/**
	 * A copy of this context with the review-only value-loop reads filled in.
	 * Keeps the context immutable: the hub builds the lean context first, then
	 * derives the review-enriched one only when the review step is active.
	 *
	 * @param array<int, array<string, mixed>>            $top_opportunities
	 * @param array{revenue:float, currency:string}|null  $first_attributed
	 * @param string|null                                 $bundle_storefront_url
	 */
	public function with_value_loop(
		array $top_opportunities,
		?array $first_attributed,
		int $thin_description_count,
		?string $bundle_storefront_url,
		?ResultsMetrics $results_metrics = null
	): self {
		return new self(
			$this->signals,
			$this->helpers,
			$this->jobs_url,
			$this->opportunities_url,
			$this->proposals_url,
			$top_opportunities,
			$first_attributed,
			$thin_description_count,
			$bundle_storefront_url,
			$this->latest_job_id,
			$this->run_in_flight,
			$this->auto_started,
			$this->analysis_log,
			$this->store_metrics,
			$results_metrics,
			$this->no_cost
		);
	}

	/**
	 * A copy of this context with the run-only state filled in (latest job,
	 * auto-start attribution, analysis log). Same immutability pattern as
	 * with_value_loop; the hub attaches this only when the run step is the
	 * active one.
	 *
	 * @param array<int, array<string, mixed>> $analysis_log
	 */
	public function with_run_state(
		int $latest_job_id,
		bool $run_in_flight,
		bool $auto_started,
		array $analysis_log,
		?StoreMetrics $store_metrics = null,
		bool $no_cost = false
	): self {
		return new self(
			$this->signals,
			$this->helpers,
			$this->jobs_url,
			$this->opportunities_url,
			$this->proposals_url,
			$this->top_opportunities,
			$this->first_attributed,
			$this->thin_description_count,
			$this->bundle_storefront_url,
			$latest_job_id,
			$run_in_flight,
			$auto_started,
			$analysis_log,
			$store_metrics,
			$this->results_metrics,
			$no_cost
		);
	}
}
