<?php
/**
 * The profit figure behind the profit rank.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

/**
 * An opportunity says "customers who buy A also buy B". Its profit figure is
 * the ESTIMATED PROFIT PER MONTH from recommending B next to A. The
 * definition is shared by every platform (Shopify:
 * packages/shopify/app/services/mining/liftEstimate.server.ts):
 *
 *     antecedent orders per month = ( pair orders / confidence ),
 *                                   scaled from the mined window to 30 days
 *     incremental attach          = max( 0, confidence - base rate of B )
 *     incremental units           = antecedent orders per month x incremental attach
 *     profit per month            = incremental units x ( B's price - B's cost )
 *
 * The base rate of B is the share of all orders in the window that contain
 * B. A rule stores confidence and lift, and lift is confidence divided by
 * that base rate, so the base rate is confidence / lift.
 *
 * Only the attach rate ABOVE the base rate counts: orders that buy B anyway
 * are not credited to the recommendation.
 *
 * A row has no figure when the recommended product has no cost (see
 * Cost\CostResolver), no price, no margin at its price, or no attach rate
 * above the base rate. state() tells those apart so each says what it is; a
 * row without a figure ranks by lift and is never shown a made-up margin.
 *
 * Pure: no WordPress or WooCommerce calls.
 */
final class OpportunityProfit {

	/**
	 * Profit shown without a paid plan: the top this-many opportunities carry
	 * their profit figure, the rest rank by lift with the figure locked.
	 */
	public const FREE_PREVIEW = 3;

	/** Days in the month the figure is stated for. */
	public const DAYS_PER_MONTH = 30;

	/** The row has a profit figure. */
	public const STATE_PROFIT = 'profit';

	/** The recommended product has no cost on file. */
	public const STATE_NO_COST = 'no_cost';

	/** The recommended product has a cost, and it is not below its price. */
	public const STATE_NO_MARGIN = 'no_margin';

	/** Cost and margin exist, but nothing is estimated above the base rate. */
	public const STATE_NO_LIFT = 'no_lift';

	/**
	 * How many analyzed orders contained the whole pairing: the rule's
	 * support (a fraction of the analyzed orders) times the orders analyzed.
	 */
	public static function times_bought_together( float $support, int $transactions ): int {
		if ( $support <= 0.0 || $transactions <= 0 ) {
			return 0;
		}
		return (int) round( $support * $transactions );
	}

	/**
	 * Share of all analyzed orders that contain the recommended product,
	 * recovered from the rule: lift = confidence / base rate. With no usable
	 * lift the base rate is unknown, so it is taken as the confidence itself
	 * and the rule claims nothing above it.
	 */
	public static function base_rate( float $confidence, float $lift ): float {
		if ( $confidence <= 0.0 ) {
			return 0.0;
		}
		if ( $lift <= 0.0 ) {
			return $confidence;
		}
		return min( 1.0, $confidence / $lift );
	}

	/**
	 * Extra units of the recommended product per month: the orders per month
	 * that contain the antecedent, times the attach rate above the base rate.
	 *
	 * @param float $support      Rule support, a fraction of analyzed orders.
	 * @param int   $transactions Orders analyzed by the mining run.
	 * @param float $confidence   Rule confidence.
	 * @param float $lift         Rule lift.
	 * @param int   $window_days  Days of orders the mining run covered.
	 */
	public static function incremental_units_per_month( float $support, int $transactions, float $confidence, float $lift, int $window_days ): float {
		$pair_orders = self::times_bought_together( $support, $transactions );
		if ( $pair_orders <= 0 || $confidence <= 0.0 ) {
			return 0.0;
		}
		$antecedent_orders  = $pair_orders / $confidence;
		$antecedent_monthly = $antecedent_orders * ( self::DAYS_PER_MONTH / max( 1, $window_days ) );
		$incremental_attach = max( 0.0, $confidence - self::base_rate( $confidence, $lift ) );
		return $antecedent_monthly * $incremental_attach;
	}

	/**
	 * Estimated profit per month, or 0.0 when there is no figure to state
	 * (cost unknown, no price, no margin, or nothing above the base rate).
	 *
	 * @param float      $support      Rule support, a fraction of analyzed orders.
	 * @param int        $transactions Orders analyzed by the mining run.
	 * @param float      $confidence   Rule confidence.
	 * @param float      $lift         Rule lift.
	 * @param int        $window_days  Days of orders the mining run covered.
	 * @param float      $price        Recommended product's current price.
	 * @param float|null $cost         Recommended product's unit cost; null when unknown.
	 */
	public static function estimate( float $support, int $transactions, float $confidence, float $lift, int $window_days, float $price, ?float $cost ): float {
		if ( $cost === null || $cost <= 0.0 || $price <= $cost ) {
			return 0.0;
		}
		$units = self::incremental_units_per_month( $support, $transactions, $confidence, $lift, $window_days );
		return round( $units * ( $price - $cost ), 2 );
	}

	/**
	 * Why a row does or does not carry a figure. "No cost set" is only for a
	 * product with no cost on file; a product whose cost is not below its
	 * price is a different state, and so is a pairing with nothing above the
	 * base rate.
	 *
	 * @param float      $profit The stored profit per month.
	 * @param float|null $price  Recommended product's current price; null when unknown.
	 * @param float|null $cost   Recommended product's unit cost; null when unknown.
	 */
	public static function state( float $profit, ?float $price, ?float $cost ): string {
		if ( $profit > 0.0 ) {
			return self::STATE_PROFIT;
		}
		if ( $cost === null || $cost <= 0.0 ) {
			return self::STATE_NO_COST;
		}
		if ( $price === null || $price <= $cost ) {
			return self::STATE_NO_MARGIN;
		}
		return self::STATE_NO_LIFT;
	}
}
