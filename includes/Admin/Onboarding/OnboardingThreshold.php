<?php
/**
 * Resolver for the data-analysis order threshold.
 *
 * WooCommerce port of packages/bigcommerce/app/services/onboarding/
 * threshold.server.ts. OnboardingStepModel keeps the client-safe DEFAULT
 * (MIN_ORDERS_FOR_ANALYSIS = 30, the evidence-based floor for stable pairs);
 * this resolver lets an operator tune it per site without a code change:
 *
 *   - the MBAWOO_MIN_ORDERS_FOR_ANALYSIS constant (wp-config.php), the WP analog
 *     of the BC env override, and
 *   - the `mbawoo_min_orders_for_analysis` filter, which runs LAST so site code
 *     gets the final say (standard WP filter precedence).
 *
 * Only the onboarding hub consumes it, exactly where it computes the
 * has-enough-orders signal; the resolved boolean flows to every step renderer
 * through OnboardingSignals, so nothing else re-reads the override. An
 * invalid override (non-numeric, zero, or negative) falls back to the default
 * rather than blocking the wizard, mirroring the BC resolver's parse guard.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding;

defined( 'ABSPATH' ) || exit;

final class OnboardingThreshold {

	/** Name of the tuning constant (defined in wp-config.php when used). */
	public const CONSTANT_NAME = 'MBAWOO_MIN_ORDERS_FOR_ANALYSIS';

	/** Name of the tuning filter. */
	public const FILTER_NAME = 'mbawoo_min_orders_for_analysis';

	/**
	 * The effective minimum completed-order count for the data-driven path.
	 * Default -> constant override -> filter, each validated to a positive
	 * int (anything else falls back to the previous value in the chain).
	 */
	public static function resolve_min_orders(): int {
		$min = OnboardingStepModel::MIN_ORDERS_FOR_ANALYSIS;

		if ( defined( self::CONSTANT_NAME ) ) {
			$min = self::sanitize( constant( self::CONSTANT_NAME ), $min );
		}

		if ( function_exists( 'apply_filters' ) ) {
			$min = self::sanitize( apply_filters( 'mbawoo_min_orders_for_analysis', $min ), $min );
		}

		return $min;
	}

	/**
	 * Coerce an override to a positive int; anything unusable yields
	 * $fallback so a bad override can never block the wizard.
	 *
	 * @param mixed $value Raw override (constant or filter return).
	 */
	private static function sanitize( $value, int $fallback ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}
		$int = (int) $value;
		return $int >= 1 ? $int : $fallback;
	}
}
