<?php
/**
 * The Plus plan steps: prices, order allowances, managed AI budgets.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Pro;

defined( 'ABSPATH' ) || exit;

/**
 * Plus is sold in three steps (decided 2026-11-12), identical on every
 * platform:
 *
 *   Plus 500        plus_500        $29 / month   $278 / year   up to 500 orders a month     $1 AI budget
 *   Plus 2,000      plus_2000       $59 / month   $566 / year   up to 2,000 orders a month   $2 AI budget
 *   Plus Unlimited  plus_unlimited  $99 / month   $948 / year   unlimited orders             $3 AI budget
 *
 * Every step has the same features. The step sets two numbers only: the
 * order allowance and the managed AI budget. The AI budget is recorded
 * here as a constant per step; nothing in the plugin consumes it yet.
 *
 * "Orders per month" is the store's average monthly order count over the
 * latest mined window (orders analyzed divided by the window length in
 * months), recorded at each analysis run by {@see record_usage()}.
 *
 * A store above its allowance loses nothing: no feature is switched off
 * and the storefront is never affected. The admin shows a plain note with
 * a link to move up a step, and that is all.
 *
 * The internal tier values (free / pro / enterprise, see {@see TierGate})
 * are unchanged. A step only exists on a paid tier; a paid site with no
 * recorded step is treated as Plus Unlimited, because backends older than
 * the steps do not send one.
 *
 * Full build only: tools/build-zip.sh prunes this file from the
 * WordPress.org build, which has no plans and no allowances.
 */
final class PlanSteps {

	public const PLUS_500       = 'plus_500';
	public const PLUS_2000      = 'plus_2000';
	public const PLUS_UNLIMITED = 'plus_unlimited';

	/** The step a paid site is on when the backend names none. */
	public const DEFAULT_PAID_STEP = self::PLUS_UNLIMITED;

	/** Free trial length, in days, on every Plus step. */
	public const TRIAL_DAYS = 30;

	/** Month length used to turn a mined window into months. */
	public const DAYS_PER_MONTH = 30;

	/**
	 * Where a store asks for Plus. There is no self-serve checkout on
	 * WooCommerce yet, so every upgrade link lands here and Plus is
	 * arranged with our team.
	 */
	public const REQUEST_URL = 'https://www.marketbasketanalysis.com/install?platform=woocommerce&plan=plus';

	/** Option: the step, allowance and AI budget from the last licence validation. */
	public const OPTION_ENTITLEMENT = 'mbawoo_plan_entitlement';

	/** Option: orders per month from the latest analysis run. */
	public const OPTION_USAGE = 'mbawoo_plan_usage';

	/**
	 * Field names in the licence validation response
	 * (POST /api/v1/license/validate). All three are additions: a backend
	 * that predates the steps sends none of them. order_allowance is an
	 * integer, or null for unlimited.
	 */
	public const FIELD_STEP            = 'plan_step';
	public const FIELD_ORDER_ALLOWANCE = 'order_allowance';
	public const FIELD_AI_BUDGET       = 'ai_monthly_budget_usd';

	/**
	 * camelCase spellings of the same fields, accepted as a fallback when
	 * the snake_case name is absent.
	 *
	 * @var array<string, string>
	 */
	private const FIELD_ALIASES = array(
		self::FIELD_STEP            => 'planStep',
		self::FIELD_ORDER_ALLOWANCE => 'orderAllowance',
		self::FIELD_AI_BUDGET       => 'aiMonthlyBudgetUsd',
	);

	/**
	 * The steps, smallest first. order_allowance null means unlimited.
	 *
	 * @var array<string, array{monthly_usd: int, annual_usd: int, order_allowance: int|null, ai_budget_usd: float}>
	 */
	private const STEPS = array(
		self::PLUS_500       => array(
			'monthly_usd'     => 29,
			'annual_usd'      => 278,
			'order_allowance' => 500,
			'ai_budget_usd'   => 1.0,
		),
		self::PLUS_2000      => array(
			'monthly_usd'     => 59,
			'annual_usd'      => 566,
			'order_allowance' => 2000,
			'ai_budget_usd'   => 2.0,
		),
		self::PLUS_UNLIMITED => array(
			'monthly_usd'     => 99,
			'annual_usd'      => 948,
			'order_allowance' => null,
			'ai_budget_usd'   => 3.0,
		),
	);

	/**
	 * Step ids, smallest first.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array_keys( self::STEPS );
	}

	public static function is_step( string $step ): bool {
		return isset( self::STEPS[ $step ] );
	}

	/**
	 * Coerce any value into a step id. Empty, missing or unknown values
	 * become the default paid step (Plus Unlimited), so a paid licence
	 * from an older backend never reads as limited.
	 *
	 * @param mixed $raw Value from the wire or the option store.
	 */
	public static function normalise( $raw ): string {
		$step = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';
		return self::is_step( $step ) ? $step : self::DEFAULT_PAID_STEP;
	}

	public static function monthly_price_usd( string $step ): int {
		return self::STEPS[ self::normalise( $step ) ]['monthly_usd'];
	}

	public static function annual_price_usd( string $step ): int {
		return self::STEPS[ self::normalise( $step ) ]['annual_usd'];
	}

	/** Orders per month the step covers; null means unlimited. */
	public static function order_allowance( string $step ): ?int {
		return self::STEPS[ self::normalise( $step ) ]['order_allowance'];
	}

	/** Managed AI budget per month, in US dollars. Recorded, not consumed. */
	public static function ai_monthly_budget_usd( string $step ): float {
		return self::STEPS[ self::normalise( $step ) ]['ai_budget_usd'];
	}

	/** The plan name a merchant sees for a step. */
	public static function label( string $step ): string {
		switch ( self::normalise( $step ) ) {
			case self::PLUS_500:
				return __( 'Plus 500', 'marketbasketanalysis' );
			case self::PLUS_2000:
				return __( 'Plus 2,000', 'marketbasketanalysis' );
			default:
				return __( 'Plus Unlimited', 'marketbasketanalysis' );
		}
	}

	/**
	 * The next step up, or null when the step is already the largest.
	 */
	public static function next_step( string $step ): ?string {
		$ids   = self::all();
		$index = array_search( self::normalise( $step ), $ids, true );
		if ( $index === false || ! isset( $ids[ $index + 1 ] ) ) {
			return null;
		}
		return $ids[ $index + 1 ];
	}

	/**
	 * The smallest step whose allowance covers a monthly order count.
	 */
	public static function step_for_orders( float $orders_per_month ): string {
		foreach ( self::STEPS as $id => $step ) {
			if ( $step['order_allowance'] === null || $orders_per_month <= $step['order_allowance'] ) {
				return $id;
			}
		}
		return self::PLUS_UNLIMITED;
	}

	/**
	 * Average monthly orders over a mined window: orders analyzed divided
	 * by the window length in months. A window shorter than a day counts
	 * as one day so the figure is always defined.
	 */
	public static function average_monthly_orders( int $orders_analyzed, int $window_days ): float {
		$orders = max( 0, $orders_analyzed );
		$months = max( 1, $window_days ) / self::DAYS_PER_MONTH;
		return $orders / $months;
	}

	/**
	 * True when a monthly order count is above an allowance. An unlimited
	 * allowance (null) is never exceeded, and a store exactly at its
	 * allowance is inside it.
	 */
	public static function is_over_allowance( ?int $order_allowance, float $orders_per_month ): bool {
		return $order_allowance !== null && $orders_per_month > $order_allowance;
	}

	/**
	 * Look a licence field up by its snake_case name, then by its
	 * camelCase alias. Presence is reported separately from the value
	 * because a present null carries meaning (order_allowance: null is
	 * unlimited) that an absent field does not.
	 *
	 * @param array<string, mixed> $response Decoded JSON body.
	 * @return array{0: bool, 1: mixed} Whether the field is present, and its value.
	 */
	private static function licence_field( array $response, string $field ): array {
		foreach ( array( $field, self::FIELD_ALIASES[ $field ] ?? $field ) as $name ) {
			if ( array_key_exists( $name, $response ) ) {
				return array( true, $response[ $name ] );
			}
		}
		return array( false, null );
	}

	/**
	 * Read the step, allowance and AI budget out of a decoded licence
	 * validation response. Every field is optional, and each is read by
	 * its snake_case name first (plan_step, order_allowance,
	 * ai_monthly_budget_usd), then by its camelCase alias.
	 *
	 *   - No step means Plus Unlimited.
	 *   - order_allowance present and null means unlimited. Present and a
	 *     positive number is that allowance. Absent, or anything else,
	 *     falls back to the step's own figure.
	 *   - A missing or non-numeric budget falls back to the step's figure.
	 *
	 * @param array<string, mixed> $response Decoded JSON body.
	 * @return array{step: string, order_allowance: int|null, ai_budget_usd: float}
	 */
	public static function entitlement_from_licence( array $response ): array {
		$step = self::normalise( self::licence_field( $response, self::FIELD_STEP )[1] );

		$allowance                           = self::order_allowance( $step );
		list( $has_allowance, $raw_allowance ) = self::licence_field( $response, self::FIELD_ORDER_ALLOWANCE );
		if ( $has_allowance && $raw_allowance === null ) {
			$allowance = null;
		} elseif ( is_numeric( $raw_allowance ) && (int) $raw_allowance > 0 ) {
			$allowance = (int) $raw_allowance;
		}

		$budget     = self::ai_monthly_budget_usd( $step );
		$raw_budget = self::licence_field( $response, self::FIELD_AI_BUDGET )[1];
		if ( is_numeric( $raw_budget ) && (float) $raw_budget >= 0 ) {
			$budget = (float) $raw_budget;
		}

		return array(
			'step'            => $step,
			'order_allowance' => $allowance,
			'ai_budget_usd'   => $budget,
		);
	}

	/**
	 * Persist the entitlement from a successful licence validation.
	 *
	 * @param array{step: string, order_allowance: int|null, ai_budget_usd: float} $entitlement From entitlement_from_licence().
	 */
	public static function store_entitlement( array $entitlement ): void {
		update_option( self::OPTION_ENTITLEMENT, $entitlement, false );
	}

	/** Forget the stored entitlement (the licence was rejected or removed). */
	public static function clear_entitlement(): void {
		delete_option( self::OPTION_ENTITLEMENT );
	}

	/**
	 * The entitlement in force for a paid site. With nothing stored (an
	 * older backend, or a paid tier that did not come from a licence key)
	 * this is Plus Unlimited.
	 *
	 * @return array{step: string, order_allowance: int|null, ai_budget_usd: float}
	 */
	public static function stored_entitlement(): array {
		$stored = get_option( self::OPTION_ENTITLEMENT, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['step'] ) ) {
			return self::entitlement_from_licence( array() );
		}
		// Re-read through the same parser so a hand-edited option cannot
		// yield an unknown step. A stored null allowance is unlimited; a
		// stored entry with no allowance key falls back to the step's.
		$fields = array( self::FIELD_STEP => $stored['step'] );
		if ( array_key_exists( 'order_allowance', $stored ) ) {
			$fields[ self::FIELD_ORDER_ALLOWANCE ] = $stored['order_allowance'];
		}
		if ( array_key_exists( 'ai_budget_usd', $stored ) ) {
			$fields[ self::FIELD_AI_BUDGET ] = $stored['ai_budget_usd'];
		}
		return self::entitlement_from_licence( $fields );
	}

	/**
	 * The step this site is on, or null on the Free plan.
	 */
	public static function current_step(): ?string {
		if ( ! ( new TierGate() )->meets_tier( TierGate::TIER_PRO ) ) {
			return null;
		}
		return self::stored_entitlement()['step'];
	}

	/**
	 * Record the store's orders per month from an analysis run. Called
	 * once per completed run with the orders it analyzed and its window.
	 */
	public static function record_usage( int $orders_analyzed, int $window_days ): void {
		update_option(
			self::OPTION_USAGE,
			array(
				'orders_analyzed'  => max( 0, $orders_analyzed ),
				'window_days'      => max( 1, $window_days ),
				'orders_per_month' => self::average_monthly_orders( $orders_analyzed, $window_days ),
				'recorded_at'      => time(),
			),
			false
		);
	}

	/**
	 * Orders per month from the latest analysis run, or null before the
	 * first run.
	 */
	public static function orders_per_month(): ?float {
		$usage = get_option( self::OPTION_USAGE, array() );
		if ( ! is_array( $usage ) || ! isset( $usage['orders_per_month'] ) || ! is_numeric( $usage['orders_per_month'] ) ) {
			return null;
		}
		return (float) $usage['orders_per_month'];
	}

	/**
	 * The over-allowance state for this site, or null when there is
	 * nothing to say: the site is on Free, no run has been recorded, or
	 * the store is inside its allowance.
	 *
	 * @return array{step: string, order_allowance: int, orders_per_month: float, next_step: string|null}|null
	 */
	public static function over_allowance(): ?array {
		$step = self::current_step();
		if ( $step === null ) {
			return null;
		}
		$orders = self::orders_per_month();
		if ( $orders === null ) {
			return null;
		}
		$allowance = self::stored_entitlement()['order_allowance'];
		if ( $allowance === null || ! self::is_over_allowance( $allowance, $orders ) ) {
			return null;
		}
		return array(
			'step'             => $step,
			'order_allowance'  => $allowance,
			'orders_per_month' => $orders,
			'next_step'        => self::next_step( $step ),
		);
	}
}
