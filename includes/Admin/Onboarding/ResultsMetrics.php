<?php
/**
 * Results-metrics value object for the review step's "what your analysis
 * generated" block.
 *
 * The WooCommerce port of the BigCommerce ResultsMetricsBlock inputs
 * (packages/bigcommerce/app/components/onboarding/ResultsMetricsBlock.tsx):
 * the product pairings found, the count of bundle opportunities, and the total
 * estimated monthly lift across ALL active opportunities (not just the top
 * picks shown below). The hub resolves these once and hands the typed shape in.
 *
 * PURE: this carries no wpdb handle and runs no query; the hub does the reads.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding;

defined( 'ABSPATH' ) || exit;

final class ResultsMetrics {

	/**
	 * @param int   $pairings_found       Product pairings the analysis surfaced
	 *                                     (mined rules).
	 * @param int   $bundle_opportunities Active (non-dismissed) opportunity count.
	 * @param float $total_monthly_lift   Total estimated monthly profit lift across
	 *                                     ALL active opportunities.
	 */
	public function __construct(
		public readonly int $pairings_found,
		public readonly int $bundle_opportunities,
		public readonly float $total_monthly_lift
	) {}

	/**
	 * True once the analysis produced something worth summarizing, so the caller
	 * only renders the block when the numbers are real.
	 */
	public function has_content(): bool {
		return $this->pairings_found > 0 || $this->bundle_opportunities > 0;
	}
}
