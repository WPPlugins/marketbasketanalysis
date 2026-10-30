<?php
/**
 * Onboarding signals value object.
 *
 * The real signals (plus the merchant's explicit "done" marks) that derive
 * each onboarding step's "done" state, in ONE typed shape. The hub resolves
 * these once per render / per recompute from live data, and the step model's
 * is_done predicates read straight off this object so there is one input shape
 * app-wide.
 *
 * WooCommerce analog of the BigCommerce stepModel's OnboardingSignals /
 * StepKeyContext interfaces (packages/bigcommerce/app/services/onboarding/
 * stepModel.ts). PURE: this carries no DB handle and runs no query; the hub
 * does the reads and hands the resolved values in. That keeps the step model
 * unit-testable without WordPress / wpdb.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding;

defined( 'ABSPATH' ) || exit;

final class OnboardingSignals {

	/**
	 * @param array<string, string> $status_map         stepKey => "done" (only
	 *                                                   explicit "done" marks; skip
	 *                                                   is retired, so a legacy
	 *                                                   "skipped" value is ignored).
	 * @param bool                  $llm_key_configured  The store has a usable BYO
	 *                                                   AI key.
	 * @param bool                  $has_any_mining_job  ANY mining job row exists,
	 *                                                   whatever its status.
	 *                                                   Informational since the
	 *                                                   welcome step merged into run
	 *                                                   (nothing in the registry
	 *                                                   keys on it today); kept in
	 *                                                   the signal shape to mirror
	 *                                                   the BC OnboardingSignals.
	 * @param bool                  $has_completed_job   At least one mining job is
	 *                                                   done.
	 * @param bool                  $has_ai_catalog_job  I8/B4: at least one ai_catalog
	 *                                                   run completed. A key plus
	 *                                                   order-mined opportunities is
	 *                                                   NOT this.
	 * @param int                   $active_opps         Active (non-dismissed)
	 *                                                   opportunity count.
	 * @param int                   $bundle_count        Count of live (enabled /
	 *                                                   draft) bundles.
	 * @param bool                  $fbt_widget_enabled  The storefront FBT widget is
	 *                                                   on.
	 * @param int|null              $order_count         Completed-order count, or
	 *                                                   null when unreadable.
	 * @param bool                  $has_enough_orders   $order_count meets the
	 *                                                   data-driven threshold.
	 */
	public function __construct(
		public readonly array $status_map,
		public readonly bool $llm_key_configured,
		public readonly bool $has_any_mining_job,
		public readonly bool $has_completed_job,
		public readonly bool $has_ai_catalog_job,
		public readonly int $active_opps,
		public readonly int $bundle_count,
		public readonly bool $fbt_widget_enabled,
		public readonly ?int $order_count,
		public readonly bool $has_enough_orders
	) {}

	/** True when the merchant has explicitly marked $key "done". */
	public function is_marked_done( string $key ): bool {
		return ( $this->status_map[ $key ] ?? '' ) === 'done';
	}

	/**
	 * True when any step OTHER than $except carries an explicit "done" mark.
	 * Backed the retired welcome step's "has the merchant progressed past it"
	 * predicate; kept because it is a generic status-map read a future
	 * descriptor may want.
	 */
	public function any_other_step_marked_done( string $except ): bool {
		foreach ( $this->status_map as $key => $value ) {
			if ( $key !== $except && $value === 'done' ) {
				return true;
			}
		}
		return false;
	}
}
