<?php
/**
 * One onboarding step body renderer.
 *
 * The step model (OnboardingStepModel) owns the ordered keys, statuses, titles,
 * and done-notes; each StepRenderer owns the expanded BODY for one step key.
 * Because a body is HTML (not data), it cannot live in the pure step model, so
 * each is a small focused class echoing its own markup, dispatched by
 * StepBodyDispatcher.
 *
 * This is the WooCommerce analog of the BigCommerce per-step body components
 * (packages/bigcommerce/app/components/onboarding/steps/*). Adding or reordering
 * a step is now two edits: a descriptor in the registry + a renderer mapped in
 * the dispatcher.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding\Steps;

use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\StepRenderContext;

defined( 'ABSPATH' ) || exit;

interface StepRenderer {

	/** Echo the expanded body markup for this step. */
	public function render( StepRenderContext $context ): void;
}
