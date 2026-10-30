<?php
/**
 * One declarative onboarding step descriptor.
 *
 * The registry (OnboardingStepModel::registry) is an ordered list of these;
 * the hub derives the step keys, statuses, titles, and done-notes from it.
 * This is the WooCommerce analog of the BigCommerce StepDescriptor interface
 * (packages/bigcommerce/app/services/onboarding/stepModel.ts), expressed as a
 * small value object carrying closures (PHP's nearest idiom to the TS arrow
 * predicates):
 *
 *   - key       stable identity, persisted as the resume cursor + status-map key
 *   - title     the row label (the former step_title switch arm)
 *   - include   whether this step is present for the given store. The
 *               onboarding-v2 sequence is uniform (run -> review -> widget),
 *               so every descriptor's include is always-true today; kept so a
 *               future per-store variation reads from one place.
 *   - is_done   the real-signal "done" predicate (the former is_step_done arm),
 *               short-circuited by an explicit "done" mark in the caller
 *   - done_note the active-step confirmation shown once is_done holds (the
 *               former active_step_done_note arm); null when none
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding;

defined( 'ABSPATH' ) || exit;

final class StepDescriptor {

	/**
	 * @param string                                       $key
	 * @param string                                       $title
	 * @param \Closure(bool, bool): bool                   $include_fn fn(has_enough_orders, llm_key_configured): bool
	 * @param \Closure(OnboardingSignals): bool            $is_done    fn(signals): bool
	 * @param \Closure(OnboardingSignals): (string|null)   $done_note  fn(signals): ?string
	 */
	public function __construct(
		public readonly string $key,
		public readonly string $title,
		public readonly \Closure $include_fn,
		public readonly \Closure $is_done,
		public readonly \Closure $done_note
	) {}
}
