<?php
/**
 * The one notice above the opportunity list.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Opportunities and Home show at most ONE notice above the list. When more
 * than one thing is true, the most important wins, in this order:
 *
 *   1. LAST_RUN_FAILED   the latest analysis failed (the list shows the run before it)
 *   2. ALL_LOW_EVIDENCE  every pair was bought together too few times to rank
 *   3. NO_COST           no product in the list has a cost, so nothing has a profit figure
 *   4. FREE_PREVIEW      profit shows on the top rows only (full build, no plan)
 *   5. NONE              nothing to say
 *
 * Each explains once what would otherwise be repeated on every row.
 *
 * pick() is pure: no WordPress or WooCommerce calls.
 */
final class OpportunityNotice {

	public const NONE             = '';
	public const LAST_RUN_FAILED  = 'last_run_failed';
	public const ALL_LOW_EVIDENCE = 'all_low_evidence';
	public const NO_COST          = 'no_cost';
	public const FREE_PREVIEW     = 'free_preview';

	/**
	 * Which notice to show.
	 *
	 * @param bool                                                                      $last_run_failed Whether the latest analysis failed.
	 * @param array{pairs:int, ai:int, with_profit:int, cost_known:int, low_evidence:int} $summary         OpportunityRank::summary() of the list.
	 * @param bool                                                                      $preview_only    Whether profit is limited to the top rows.
	 */
	public static function pick( bool $last_run_failed, array $summary, bool $preview_only ): string {
		if ( $last_run_failed ) {
			return self::LAST_RUN_FAILED;
		}
		$pairs = (int) $summary['pairs'];
		if ( $pairs > 0 && (int) $summary['low_evidence'] === $pairs ) {
			return self::ALL_LOW_EVIDENCE;
		}
		if ( $pairs > 0 && (int) $summary['cost_known'] === 0 ) {
			return self::NO_COST;
		}
		if ( $preview_only && (int) $summary['with_profit'] > 0 ) {
			return self::FREE_PREVIEW;
		}
		return self::NONE;
	}

	/**
	 * True when no row of the run has a profit figure, so the list shows
	 * how pairs sell together in place of the profit column.
	 *
	 * @param array{pairs:int, ai:int, with_profit:int, cost_known:int, low_evidence:int} $summary
	 */
	public static function run_has_profit( array $summary ): bool {
		return (int) $summary['with_profit'] > 0;
	}

	/**
	 * Where a merchant enters product costs: WooCommerce's own Cost of
	 * Goods Sold setting. The plugin reads the cost from there; it is
	 * never typed into this plugin.
	 */
	public static function cost_settings_url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=advanced&section=features' );
	}

	/**
	 * Print the notice for a code. Prints nothing for NONE.
	 *
	 * @param string $code     One of the constants above.
	 * @param string $jobs_url Link to the run details, for LAST_RUN_FAILED.
	 */
	public static function render( string $code, string $jobs_url ): void {
		switch ( $code ) {
			case self::LAST_RUN_FAILED:
				self::print_notice(
					'error',
					__( 'The last analysis failed, so this list is from the run before it.', 'marketbasketanalysis' ),
					$jobs_url,
					__( 'See what went wrong', 'marketbasketanalysis' ),
					false
				);
				return;
			case self::ALL_LOW_EVIDENCE:
				self::print_notice(
					'warning',
					sprintf(
						/* translators: %s: number of orders a pair needs before it ranks */
						__( 'Every pair here was bought together fewer than %s times, which is too few to rank or to estimate profit from. The list fills in as more orders arrive.', 'marketbasketanalysis' ),
						number_format_i18n( \MarketBasketAnalysis\WooCommerce\Mining\OpportunityRank::MIN_PAIR_ORDERS_FOR_RANK )
					),
					'',
					'',
					false
				);
				return;
			case self::NO_COST:
				self::print_notice(
					'warning',
					__( 'No product here has a cost, so there is no profit to rank by. The list shows how often each pair sells together instead. Switch on Cost of Goods Sold in WooCommerce, then enter a cost on each product.', 'marketbasketanalysis' ),
					self::cost_settings_url(),
					__( 'Open the Cost of Goods Sold setting', 'marketbasketanalysis' ),
					false
				);
				return;
			default:
				return;
		}
	}

	/** One inline WordPress notice with an optional link. */
	private static function print_notice( string $type, string $text, string $url, string $link_label, bool $new_tab ): void {
		printf( '<div class="notice notice-%s inline" style="margin:1em 0;"><p>%s', esc_attr( $type ), esc_html( $text ) );
		if ( $url !== '' ) {
			if ( $new_tab ) {
				printf( ' <a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( $url ), esc_html( $link_label ) );
			} else {
				printf( ' <a href="%s">%s</a>', esc_url( $url ), esc_html( $link_label ) );
			}
		}
		echo '</p></div>';
	}
}
