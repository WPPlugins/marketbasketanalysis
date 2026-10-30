<?php
/**
 * Onboarding STEP MODEL: the single declarative source of truth for the
 * MarketBasketAnalysis WooCommerce onboarding hub's steps.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding;

defined( 'ABSPATH' ) || exit;

/**
 * Before this class, FIVE parallel sites in OnboardingHub had to stay in
 * lock-step whenever a step was added or reordered: build_step_keys (the order
 * + branching), resolve_statuses (the done-status resolver), is_step_done (the
 * per-step signal), step_title (the row label), and active_step_done_note (the
 * active-step confirmation). This class collapses all five onto ONE ordered
 * registry of step descriptors; the hub derives every one of them from here,
 * and a separate body dispatcher maps each key to its renderer (the only piece
 * that still lives next to the markup, since a body is HTML, not data).
 *
 * WooCommerce port of the onboarding-v2 BigCommerce stepModel
 * (packages/bigcommerce/app/services/onboarding/stepModel.ts):
 *
 *   - THE STEP SEQUENCE IS UNIFORM for every store: run -> review -> widget.
 *     There is no order-volume fork, and the old standalone "welcome" step is
 *     MERGED into the run step (the zero-decision install starts the first
 *     analysis at activation, so a fresh store's opener shows the pitch, the
 *     auto-run explanation, optional AI pairing, and live progress on ONE
 *     screen). Every step is always present (include: always true).
 *   - There is no terminal "done" summary step: the LAST step (widget)
 *     finishes onboarding (BC #79), so the hub's Finish control lives on it.
 *   - SKIP IS RETIRED. A step resolves to done / active / todo only; the
 *     persisted status map keeps only explicit "done" marks. A legacy
 *     "skipped" entry (from the pre-refactor placeholder) is ignored on read.
 *   - LEGACY CURSORS RESOLVE HARMLESSLY. A persisted cursor from the retired
 *     sequence ("welcome", "run-analysis", "ai-key", "ai-bundles",
 *     "ai-key-2", "done") no longer maps to a real key, so active_key falls
 *     back to the first not-done step; legacy status-map entries for those
 *     keys are simply never consulted.
 *
 * PURE: this class carries no wpdb handle and runs no query; it reads off an
 * OnboardingSignals value object the hub resolves once per render. That keeps
 * the model unit-testable without WordPress.
 */
final class OnboardingStepModel {

	/**
	 * Minimum completed orders (trailing 90d) for the data-driven aha path.
	 * Matches the BigCommerce MIN_ORDERS_FOR_ANALYSIS (30). This is the
	 * single client-safe DEFAULT; the hub resolves the effective value via
	 * OnboardingThreshold::resolve_min_orders(), which honors the
	 * MBAWOO_MIN_ORDERS_FOR_ANALYSIS constant and the
	 * `mbawoo_min_orders_for_analysis` filter (the WP analog of the BC
	 * MBAWOO_MIN_ORDERS_FOR_ANALYSIS env override in threshold.server.ts).
	 */
	public const MIN_ORDERS_FOR_ANALYSIS = 30;

	/**
	 * THE REGISTRY. One ordered array of StepDescriptor; every former lock-step
	 * site reads from it. Order here IS the wizard order: run -> review ->
	 * widget. Every step is always present (no order-volume fork). The opening
	 * "run" step is the merged welcome + first-analysis screen (pitch, auto-run
	 * explanation, optional AI pairing, inline progress, low-order fork).
	 *
	 * Built lazily (titles call __() at call time, so the text domain is loaded)
	 * and memoised, so repeated reads in one request share one registry.
	 *
	 * @var array<int, StepDescriptor>|null
	 */
	private static ?array $registry = null;

	/**
	 * Build (once) + return the ordered registry.
	 *
	 * @return array<int, StepDescriptor>
	 */
	public static function registry(): array {
		if ( self::$registry !== null ) {
			return self::$registry;
		}

		self::$registry = array(
			new StepDescriptor(
				// THE OPENING STEP (welcome + run, MERGED): the zero-decision
				// activation means a fresh store arrives with its first analysis
				// already in flight, so the old welcome overview and the run step
				// were one screen in practice. This step now carries the product
				// pitch, the order-count acknowledgement, the auto-run
				// explanation, the OPTIONAL AI pairing card, and the
				// first-analysis run action + inline progress.
				'run',
				__( 'Welcome: your first analysis', 'marketbasketanalysis' ),
				static fn ( bool $has_enough_orders, bool $llm_key_configured ): bool => true,
				// Done once a completed mining job exists (so Review has data), or
				// once opportunities / a bundle exist (a partial run or a jump back
				// never un-checks it). Mirrors the BC run descriptor.
				static fn ( OnboardingSignals $s ): bool =>
					$s->has_completed_job
					|| $s->active_opps > 0
					|| $s->bundle_count > 0,
				static fn ( OnboardingSignals $s ): ?string => $s->has_completed_job
					? __( 'Your analysis is done. Your results are in the next step.', 'marketbasketanalysis' )
					: null
			),
			new StepDescriptor(
				'review',
				__( 'See your results and approve a bundle', 'marketbasketanalysis' ),
				static fn ( bool $has_enough_orders, bool $llm_key_configured ): bool => true,
				static fn ( OnboardingSignals $s ): bool => $s->bundle_count > 0,
				static fn ( OnboardingSignals $s ): ?string => $s->bundle_count > 0
					? __( 'Bundle approved and live.', 'marketbasketanalysis' )
					: null
			),
			new StepDescriptor(
				'widget',
				__( 'Add the Frequently Bought Together block', 'marketbasketanalysis' ),
				static fn ( bool $has_enough_orders, bool $llm_key_configured ): bool => true,
				// DIVERGENCE from BC (stated): BigCommerce injects the widget via
				// the Scripts API and owns the fbtWidgetEnabled flag, so its
				// widget step graduates on that real signal. WooCommerce wires
				// the block / shortcode into the theme out of band, so there is
				// NO reliable storefront-embed signal here; the step graduates
				// only on an explicit "done" mark, which the caller
				// short-circuits before this predicate runs.
				static fn ( OnboardingSignals $s ): bool => $s->fbt_widget_enabled,
				static fn ( OnboardingSignals $s ): ?string => $s->fbt_widget_enabled
					? __( 'Your storefront widget is live.', 'marketbasketanalysis' )
					: null
			),
		);

		return self::$registry;
	}

	/** Reset the memoised registry. Test-only seam; never called in production. */
	public static function reset_registry(): void {
		self::$registry = null;
	}

	/** Registry descriptor for a key, or null when unknown. */
	public static function descriptor( string $key ): ?StepDescriptor {
		foreach ( self::registry() as $descriptor ) {
			if ( $descriptor->key === $key ) {
				return $descriptor;
			}
		}
		return null;
	}

	/**
	 * The ordered list of step keys for this store. The sequence is uniform (no
	 * order-volume fork), so this is just the registry's keys in order, but it
	 * stays a function (and keeps its context arguments) so callers, and a
	 * future per-store variation, read from one place. Mirrors buildStepKeys.
	 *
	 * @return list<string>
	 */
	public static function build_step_keys( bool $has_enough_orders, bool $llm_key_configured ): array {
		$keys = array();
		foreach ( self::registry() as $descriptor ) {
			if ( ( $descriptor->include_fn )( $has_enough_orders, $llm_key_configured ) ) {
				$keys[] = $descriptor->key;
			}
		}
		return $keys;
	}

	/**
	 * True when a real signal (or an explicit "done" mark) satisfies a step. An
	 * unknown key resolves to the explicit-mark check only, matching the former
	 * switch's default.
	 */
	public static function is_step_done( string $key, OnboardingSignals $signals ): bool {
		if ( $signals->is_marked_done( $key ) ) {
			return true;
		}
		$descriptor = self::descriptor( $key );
		return $descriptor !== null ? ( $descriptor->is_done )( $signals ) : false;
	}

	/**
	 * Resolve each step's "done"/"todo" base status from real signals + the
	 * merchant's explicit done marks. The single active step is layered on top
	 * by the caller. (There is no "skipped" status now: skip is retired.)
	 *
	 * @param list<string> $keys
	 * @return array<string, string> stepKey => "done"|"todo"
	 */
	public static function resolve_statuses( array $keys, OnboardingSignals $signals ): array {
		$out = array();
		foreach ( $keys as $key ) {
			$out[ $key ] = self::is_step_done( $key, $signals ) ? 'done' : 'todo';
		}
		return $out;
	}

	/** The row label for a step key (the former step_title). */
	public static function step_title( string $key ): string {
		$descriptor = self::descriptor( $key );
		return $descriptor !== null ? $descriptor->title : $key;
	}

	/**
	 * A short confirmation for the active step once its real signal is
	 * satisfied, shown left of the primary button (the former
	 * active_step_done_note). An explicit "done" mark does NOT itself produce a
	 * note, matching the former switch which keyed only off the real signals.
	 */
	public static function active_step_done_note( string $key, OnboardingSignals $signals ): ?string {
		$descriptor = self::descriptor( $key );
		return $descriptor !== null ? ( $descriptor->done_note )( $signals ) : null;
	}

	/**
	 * Whether the opening step blocks forward progress. The merged opener is
	 * NEVER blocking (AI pairing is optional; the low-order fork offers "wait
	 * and re-run later"), so this ALWAYS returns false. The method + signature
	 * are kept so callers compile unchanged, mirroring the BC isWelcomeBlocked
	 * stub.
	 */
	public static function is_welcome_blocked( ?int $order_count, bool $has_enough_orders, bool $llm_key_configured ): bool {
		return false;
	}

	/**
	 * Resolve the active step. Honor the persisted cursor whenever it points at
	 * a real step in the list, even when that step reads "done" from live
	 * signals, so "Re-run setup" (which parks the cursor on "run") visibly
	 * reopens the wizard at the top rather than auto-advancing. When there is
	 * no cursor (first visit) OR the cursor is STALE (a retired key such as
	 * "welcome", "run-analysis", "ai-key", "ai-bundles", "ai-key-2", or
	 * "done" persisted before the sequence became uniform), fall back to the
	 * first not-done step, and finally to the LAST step, so a stale cursor
	 * always resolves gracefully. Mirrors the BC activeKey fallback.
	 *
	 * @param list<string>          $keys
	 * @param array<string, string> $base_statuses
	 */
	public static function active_key( array $keys, array $base_statuses, string $persisted ): string {
		if ( $persisted !== '' && in_array( $persisted, $keys, true ) ) {
			return $persisted;
		}
		foreach ( $keys as $key ) {
			if ( ( $base_statuses[ $key ] ?? 'todo' ) !== 'done' ) {
				return $key;
			}
		}
		return $keys !== array() ? $keys[ count( $keys ) - 1 ] : '';
	}

	/**
	 * Parse the persisted onboarding step-status JSON map; default to an empty
	 * map on any problem. SKIP IS RETIRED: only an explicit "done" mark is kept,
	 * so a legacy "skipped" entry from the pre-refactor placeholder is ignored
	 * (the step falls back to its real-signal status). A legacy "welcome" (or
	 * other retired-key) "done" entry is kept but harmless: no live step key
	 * ever consults it. Mirrors the BC parseStepStatus.
	 *
	 * @return array<string, string> stepKey => "done"
	 */
	public static function parse_step_status( string $raw ): array {
		if ( $raw === '' ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$out = array();
		foreach ( $decoded as $key => $value ) {
			if ( $value === 'done' ) {
				$out[ (string) $key ] = 'done';
			}
		}
		return $out;
	}
}
