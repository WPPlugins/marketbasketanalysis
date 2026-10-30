<?php
/**
 * The registry-driven step BODY dispatcher. The step model
 * (OnboardingStepModel) owns the ordered keys, statuses, titles, and
 * done-notes; this owns the key -> renderer map. Because a body is HTML (not
 * data), it cannot live in the pure model, so the dispatch lives here, and the
 * hub renders the active step's body through this single entry point rather
 * than a ~400-line inline switch.
 *
 * Adding or reordering a step is now two edits: a descriptor in the registry
 * (model) and a renderer mapped here. The onboarding-v2 sequence is uniform
 * (run -> review -> widget), so the retired welcome / ai-key / ai-bundles /
 * ai-key-2 / done renderers are gone; a legacy cursor pointing at one of
 * those keys resolves in the model (stale-cursor fallback), and an unknown
 * key here renders nothing, matching the BC switch default.
 *
 * WooCommerce analog of packages/bigcommerce/app/components/onboarding/steps/
 * StepBody.tsx.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding\Steps;

use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\StepRenderContext;

defined( 'ABSPATH' ) || exit;

final class StepBodyDispatcher {

	/**
	 * Render the body for one step key into the active-step container. An
	 * unknown key renders nothing, matching the BC switch default.
	 */
	public function render( string $key, StepRenderContext $context ): void {
		$renderer = $this->renderer_for( $key );
		if ( $renderer !== null ) {
			$renderer->render( $context );
		}
	}

	/** Map a step key to its body renderer, or null for an unknown key. */
	private function renderer_for( string $key ): ?StepRenderer {
		switch ( $key ) {
			case 'run':
				return new RunAnalysisStep();
			case 'review':
				return new ReviewStep();
			case 'widget':
				return new WidgetStep();
			default:
				return null;
		}
	}
}
