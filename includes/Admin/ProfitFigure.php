<?php
/**
 * How an opportunity's profit figure reads on the admin screens.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Cost\CostResolver;
use MarketBasketAnalysis\WooCommerce\Mining\OpportunityProfit;
use MarketBasketAnalysis\WooCommerce\Mining\OpportunityRank;

defined( 'ABSPATH' ) || exit;

/**
 * One wording for the profit figure on Opportunities, Home and the setup
 * hub. The figure is always stated per month (Mining\OpportunityProfit), and
 * a row without one says which of three things is true: the recommended
 * product has no cost, it has no margin at its price, or nothing is
 * estimated above what it sells anyway. A pair below the evidence floor
 * (Mining\OpportunityRank) shows no figure on any plan, only a short note
 * with its order count.
 */
final class ProfitFigure {

	/** @var array<int, array{price:?float, cost:?float}> Per-request lookups by product id. */
	private static array $pricing = array();

	/**
	 * The state of an opportunity row (OpportunityProfit::STATE_*). A row
	 * with a figure needs no lookup; one without reads the recommended
	 * product's price and cost to say why.
	 *
	 * @param array<string, mixed> $row An opportunity row joined to its rule.
	 */
	public static function state( array $row ): string {
		$profit = (float) ( $row['estimated_profit'] ?? 0 );
		if ( $profit > 0.0 ) {
			return OpportunityProfit::STATE_PROFIT;
		}
		$pricing = self::pricing( (int) ( $row['consequent_id'] ?? 0 ) );
		return OpportunityProfit::state( $profit, $pricing['price'], $pricing['cost'] );
	}

	/** "$X profit per month". */
	public static function amount_text( float $profit ): string {
		return sprintf(
			/* translators: %s: formatted profit amount */
			__( '%s profit per month', 'marketbasketanalysis' ),
			function_exists( 'wc_price' ) ? trim( wp_strip_all_tags( wc_price( $profit ) ) ) : number_format_i18n( $profit, 2 )
		);
	}

	/** The sentence shown in place of a figure, for a state without one. */
	public static function missing_text( string $state ): string {
		switch ( $state ) {
			case OpportunityProfit::STATE_NO_MARGIN:
				return __( 'No margin: the recommended product costs as much as its price. Ranked by lift.', 'marketbasketanalysis' );
			case OpportunityProfit::STATE_NO_LIFT:
				return __( 'No added profit estimated: shoppers buy the recommended product about as often without this pairing. Ranked by lift.', 'marketbasketanalysis' );
			default:
				return __( 'No cost set for the recommended product. Ranked by lift.', 'marketbasketanalysis' );
		}
	}

	/**
	 * The few words a row shows in place of a figure. The full sentence
	 * (missing_text()) sits in the row's Details, so the list does not
	 * repeat a sentence on row after row.
	 */
	public static function missing_label( string $state ): string {
		switch ( $state ) {
			case OpportunityProfit::STATE_NO_MARGIN:
				return __( 'No margin', 'marketbasketanalysis' );
			case OpportunityProfit::STATE_NO_LIFT:
				return __( 'No added profit', 'marketbasketanalysis' );
			default:
				return __( 'No cost set', 'marketbasketanalysis' );
		}
	}

	/** The short note a pair below the evidence floor shows in a row. */
	public static function low_evidence_label(): string {
		return __( 'Low evidence', 'marketbasketanalysis' );
	}

	/**
	 * How a pair sells together, in plain words: "4 orders, 3.2x more often
	 * than chance". Shown in place of the profit column when no row of the
	 * run has a profit figure.
	 *
	 * @param int   $pair_orders Orders that contained the whole pairing.
	 * @param float $lift        How much more often than chance the pair sells together.
	 */
	public static function sells_together_text( int $pair_orders, float $lift ): string {
		if ( $lift <= 0.0 ) {
			return sprintf(
				/* translators: %s: number of orders that contained these products together */
				_n( '%s order', '%s orders', $pair_orders, 'marketbasketanalysis' ),
				number_format_i18n( $pair_orders )
			);
		}
		return sprintf(
			/* translators: 1: number of orders that contained these products together, 2: how many times more often than chance, e.g. 3.2 */
			_n(
				'%1$s order, %2$sx more often than chance',
				'%1$s orders, %2$sx more often than chance',
				$pair_orders,
				'marketbasketanalysis'
			),
			number_format_i18n( $pair_orders ),
			number_format_i18n( $lift, 1 )
		);
	}

	/**
	 * What the recommended product earns each time it sells: its price less
	 * its cost. Null when either is unknown. An AI suggestion shows this
	 * instead of a profit per month, which needs order evidence it lacks.
	 */
	public static function margin_per_sale( int $product_id ): ?float {
		$pricing = self::pricing( $product_id );
		if ( $pricing['price'] === null || $pricing['cost'] === null ) {
			return null;
		}
		return max( 0.0, $pricing['price'] - $pricing['cost'] );
	}

	/** "$X margin per sale", or "No cost set" when the cost is unknown. */
	public static function margin_text( int $product_id ): string {
		$margin = self::margin_per_sale( $product_id );
		if ( $margin === null ) {
			return __( 'No cost set', 'marketbasketanalysis' );
		}
		return sprintf(
			/* translators: %s: formatted amount */
			__( '%s margin per sale', 'marketbasketanalysis' ),
			function_exists( 'wc_price' ) ? trim( wp_strip_all_tags( wc_price( $margin ) ) ) : number_format_i18n( $margin, 2 )
		);
	}

	/**
	 * The profit figure a row shows: its stored figure, or 0.0 when the pair
	 * is below the evidence floor or has none.
	 *
	 * @param array<string, mixed> $row         An opportunity row joined to its rule.
	 * @param int                  $pair_orders Orders that contained the whole pairing.
	 */
	public static function shown_profit( array $row, int $pair_orders ): float {
		return OpportunityRank::shown_profit( (float) ( $row['estimated_profit'] ?? 0 ), $pair_orders );
	}

	/**
	 * The note a pair below the evidence floor shows in place of a figure:
	 * "Low evidence. Bought together 1 time. Needs 3 to rank."
	 */
	public static function low_evidence_text( int $pair_orders ): string {
		return sprintf(
			/* translators: 1: number of orders that contained these products together, 2: number of orders a pair needs to rank */
			_n(
				'Low evidence. Bought together %1$s time. Needs %2$s to rank.',
				'Low evidence. Bought together %1$s times. Needs %2$s to rank.',
				$pair_orders,
				'marketbasketanalysis'
			),
			number_format_i18n( $pair_orders ),
			number_format_i18n( OpportunityRank::MIN_PAIR_ORDERS_FOR_RANK )
		);
	}

	/**
	 * The short text of a row's value cell when nothing is locked.
	 *
	 *   - An AI suggestion: margin per sale, or "No cost set". Never an
	 *     order count and never a profit per month.
	 *   - No row of the run has a profit figure ($run_has_profit false):
	 *     how the pair sells together, in plain words.
	 *   - Otherwise: the low evidence label below the floor, else the
	 *     figure, else the few words that say why there is none.
	 *
	 * @param array<string, mixed> $row            An opportunity row joined to its rule.
	 * @param int                  $pair_orders    Orders that contained the whole pairing.
	 * @param bool                 $run_has_profit Whether any row of the run has a profit figure.
	 */
	public static function cell_text( array $row, int $pair_orders, bool $run_has_profit = true ): string {
		if ( \MarketBasketAnalysis\WooCommerce\Mining\PairSource::is_ai( $row ) ) {
			return self::margin_text( (int) ( $row['consequent_id'] ?? 0 ) );
		}
		if ( ! $run_has_profit ) {
			return self::sells_together_text( $pair_orders, (float) ( $row['lift'] ?? 0 ) );
		}
		if ( ! OpportunityRank::meets_floor( $pair_orders ) ) {
			return self::low_evidence_label();
		}
		$profit = (float) ( $row['estimated_profit'] ?? 0 );
		return $profit > 0.0 ? self::amount_text( $profit ) : self::missing_label( self::state( $row ) );
	}

	/**
	 * Price and cost of one product; null for whichever is unknown.
	 *
	 * @return array{price:?float, cost:?float}
	 */
	private static function pricing( int $product_id ): array {
		if ( isset( self::$pricing[ $product_id ] ) ) {
			return self::$pricing[ $product_id ];
		}
		$price = null;
		$cost  = null;
		if ( $product_id > 0 ) {
			try {
				global $wpdb;
				$costs   = ( new CostResolver( $wpdb ) )->get_costs( array( $product_id ) );
				$cost    = isset( $costs[ $product_id ] ) ? (float) $costs[ $product_id ] : null;
				$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
				if ( $product instanceof \WC_Product && (float) $product->get_price() > 0.0 ) {
					$price = (float) $product->get_price();
				}
			} catch ( \Throwable $e ) {
				$price = null;
				$cost  = null;
			}
		}
		self::$pricing[ $product_id ] = array(
			'price' => $price,
			'cost'  => $cost,
		);
		return self::$pricing[ $product_id ];
	}
}
