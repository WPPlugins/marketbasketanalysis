<?php
/**
 * Surface catalog for the merchant-facing A/B testing ("Experiments")
 * product, WC port.
 *
 * Pure data + pure helpers (no $wpdb, no WP hooks) so the admin page,
 * the storefront beacon, the conversion join, and the test suite can
 * all read the surface vocabulary without dragging the DB layer in.
 *
 * Mirrors packages/shopify/app/services/experiments/types.ts. Surfaces
 * are either "wired" (the Experiments page DRIVES the control/treatment
 * split at render time AND reads the live numbers) or "measurement"
 * (the surface has its own engine that owns the split, so the dashboard
 * only reads its numbers and the merchant configures the split on that
 * surface's own admin page).
 *
 * Only fbt_recs is wired on WooCommerce; checkout_bundle + rationale are
 * measurement-only and link out to their existing admin pages.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Experiment;

defined( 'ABSPATH' ) || exit;

final class Catalog {

	public const SURFACE_FBT_RECS        = 'fbt_recs';
	public const SURFACE_CHECKOUT_BUNDLE = 'checkout_bundle';
	public const SURFACE_RATIONALE       = 'rationale';

	public const WIRING_WIRED       = 'wired';
	public const WIRING_MEASUREMENT = 'measurement';

	public const GOAL_CONVERSION_RATE = 'conversion_rate';
	public const GOAL_AOV             = 'aov';
	public const GOAL_REVENUE         = 'revenue';

	/**
	 * Ordered surface slugs. fbt_recs first since it is the only wired
	 * surface a merchant can run end to end from this page.
	 *
	 * @return array<int, string>
	 */
	public static function surfaces(): array {
		return array(
			self::SURFACE_FBT_RECS,
			self::SURFACE_CHECKOUT_BUNDLE,
			self::SURFACE_RATIONALE,
		);
	}

	/**
	 * @return array<int, string>
	 */
	public static function goal_metrics(): array {
		return array(
			self::GOAL_CONVERSION_RATE,
			self::GOAL_AOV,
			self::GOAL_REVENUE,
		);
	}

	public static function is_surface( string $value ): bool {
		return in_array( $value, self::surfaces(), true );
	}

	public static function is_goal_metric( string $value ): bool {
		return in_array( $value, self::goal_metrics(), true );
	}

	/**
	 * Per-surface metadata. Strings are returned raw (NOT translated)
	 * because this is a pure data class; the admin page wraps the chosen
	 * fields in __() at render time so the text domain stays at the
	 * presentation layer. Mirrors SURFACE_META in the Shopify types.ts.
	 *
	 * @return array{
	 *   surface: string,
	 *   wiring: string,
	 *   config_page: string,
	 *   control_meaning: string,
	 *   treatment_meaning: string
	 * }
	 */
	public static function meta( string $surface ): array {
		switch ( $surface ) {
			case self::SURFACE_CHECKOUT_BUNDLE:
				return array(
					'surface'           => self::SURFACE_CHECKOUT_BUNDLE,
					'wiring'            => self::WIRING_MEASUREMENT,
					'config_page'       => 'mbawoo-checkout-experiments',
					'control_meaning'   => 'No checkout bundle pitched',
					'treatment_meaning' => 'AI checkout bundle pitched',
				);
			case self::SURFACE_RATIONALE:
				return array(
					'surface'           => self::SURFACE_RATIONALE,
					'wiring'            => self::WIRING_MEASUREMENT,
					'config_page'       => 'mbawoo-rationale-analytics',
					'control_meaning'   => 'Recommendation card with no rationale sentence',
					'treatment_meaning' => 'Recommendation card with AI rationale sentence',
				);
			case self::SURFACE_FBT_RECS:
			default:
				return array(
					'surface'           => self::SURFACE_FBT_RECS,
					'wiring'            => self::WIRING_WIRED,
					'config_page'       => '',
					'control_meaning'   => 'Widget hidden (no recommendations shown)',
					'treatment_meaning' => 'Widget shown with recommendations',
				);
		}
	}

	public static function is_wired( string $surface ): bool {
		return self::WIRING_WIRED === self::meta( $surface )['wiring'];
	}

	/**
	 * Human label for a surface. Wrapped in __() by the caller; returns
	 * the English source string here.
	 */
	public static function surface_label( string $surface ): string {
		switch ( $surface ) {
			case self::SURFACE_CHECKOUT_BUNDLE:
				return 'Checkout bundle';
			case self::SURFACE_RATIONALE:
				return 'AI rationale copy';
			case self::SURFACE_FBT_RECS:
			default:
				return 'FBT recommendations widget';
		}
	}

	/**
	 * Human label for a goal metric. Wrapped in __() by the caller.
	 */
	public static function goal_label( string $goal ): string {
		switch ( $goal ) {
			case self::GOAL_AOV:
				return 'Average order value';
			case self::GOAL_REVENUE:
				return 'Attributed revenue';
			case self::GOAL_CONVERSION_RATE:
			default:
				return 'Conversion rate';
		}
	}
}
