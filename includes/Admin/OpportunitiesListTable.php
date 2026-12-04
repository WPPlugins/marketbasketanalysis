<?php
/**
 * Opportunities list table.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Mining\OpportunityProfit;
use MarketBasketAnalysis\WooCommerce\Mining\OpportunityRank;
use MarketBasketAnalysis\WooCommerce\Mining\PairSource;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * WP_List_Table for wp_mbawoo_opportunities joined with wp_mbawoo_rules:
 * the one ranked list of what customers buy together.
 *
 * ONE ROW PER PAIR. Mining stores a pair once per direction; the list
 * shows it once (Mining\OpportunityRank::dedupe()), says which product to
 * recommend, and mentions the other direction in Details.
 *
 * A row is: the product names, the plain evidence ("Bought together N
 * times") and which product to recommend; one value cell; one status
 * control; and an expandable Details that holds everything else (SKUs,
 * the statistics, the other direction, why there is no figure, the AI
 * sense check).
 *
 * The value column is "Profit per month" while any row of the run has a
 * profit figure, ranked by it (Mining\OpportunityProfit). When no row has
 * one, the column is "Sells together" in plain words ("4 orders, 3.2x more
 * often than chance") and the reason is given once, in the notice above
 * the list (Admin\OpportunityNotice), not on every row.
 *
 * A pair bought together fewer than OpportunityRank::MIN_PAIR_ORDERS_FOR_RANK
 * times ranks last and shows "Low evidence" in place of a figure. On the
 * full build without an active plan, the top OpportunityProfit::FREE_PREVIEW
 * rows by profit show their figure and the rest show a lock.
 *
 * Pairs suggested by AI come last, under their own "Suggested by AI"
 * heading, with the reason sentence, no order count and no profit per
 * month (margin per sale when the cost is known).
 */
final class OpportunitiesListTable extends \WP_List_Table {

	/**
	 * The list-table "plural" handle. WP_List_Table derives the
	 * bulk-action nonce action from it ("bulk-{plural}"), so the page
	 * that owns the surrounding <form> references this constant to emit
	 * + verify the matching nonce without reaching into the protected
	 * $_args property.
	 */
	public const PLURAL = 'mbawoo_opportunities';

	/** Orders the latest mining run analyzed (for "bought together N times"). */
	private int $transactions = 0;

	/**
	 * Opportunity ids whose profit figure is shown when profit is limited to
	 * a preview; null when every row shows its figure.
	 *
	 * @var array<int, true>|null
	 */
	private ?array $preview_ids = null;

	/** Whether any row of the run has a profit figure. */
	private bool $run_has_profit = true;

	/** Whether the "Suggested by AI" heading row is already printed. */
	private bool $ai_heading_printed = false;

	public function __construct(
		private readonly OpportunityRepository $opportunities
	) {
		parent::__construct(
			array(
				'singular' => 'mbawoo_opportunity',
				'plural'   => self::PLURAL,
				'ajax'     => false,
			)
		);
	}

	/** Bulk-action nonce action WP_List_Table expects ("bulk-{plural}"). */
	public function bulk_nonce_action(): string {
		return 'bulk-' . self::PLURAL;
	}

	/**
	 * Whether the profit figure is limited to the top-three preview. Always
	 * false on the WordPress.org build, which ships every figure.
	 */
	public static function profit_is_preview_only(): bool {
		$preview_only = false;
		return $preview_only;
	}

	public function get_columns(): array {
		return array(
			// The leading checkbox column WP_List_Table renders via
			// column_cb(); its presence is what enables the bulk-action
			// UI (select-all box + bulk dropdown).
			'cb'      => '<input type="checkbox" />',
			'pairing' => __( 'Bought together', 'marketbasketanalysis' ),
			'profit'  => $this->run_has_profit
				? __( 'Profit per month', 'marketbasketanalysis' )
				: __( 'Sells together', 'marketbasketanalysis' ),
			'actions' => __( 'Actions', 'marketbasketanalysis' ),
			'details' => __( 'Details', 'marketbasketanalysis' ),
		);
	}

	/**
	 * Bulk actions offered above + below the table. Mirrors the
	 * BigCommerce opportunities bulk bar: Bundle the selected rows (feature
	 * them in the FBT/Bundle widget), Dismiss them (suppress from the
	 * storefront), or Reactivate previously-dismissed rows. The selected
	 * action + the checked opportunity_ids are processed by
	 * OpportunitiesPage before the table is prepared.
	 *
	 * @return array<string, string>
	 */
	public function get_bulk_actions(): array {
		return array(
			'bundle'     => __( 'Bundle selected', 'marketbasketanalysis' ),
			'dismiss'    => __( 'Hide selected', 'marketbasketanalysis' ),
			'reactivate' => __( 'Reactivate selected', 'marketbasketanalysis' ),
		);
	}

	/**
	 * The per-row checkbox. WP_List_Table looks for column_cb() to fill
	 * the leading 'cb' column. The value is the opportunity_id; the page
	 * reads the checked ids out of $_POST['opportunity'] when processing
	 * the bulk action (after verifying the list-table nonce).
	 */
	public function column_cb( $item ): string {
		$id = (int) ( $item['opportunity_id'] ?? 0 );
		return sprintf(
			'<input type="checkbox" name="opportunity[]" value="%d" aria-label="%s" />',
			$id,
			esc_attr(
				sprintf(
					/* translators: %d: opportunity id */
					__( 'Select opportunity %d', 'marketbasketanalysis' ),
					$id
				)
			)
		);
	}

	public function prepare_items(): void {
		$per_page     = 25;
		$current_page = $this->get_pagenum();
		$offset       = ( $current_page - 1 ) * $per_page;

		$this->transactions   = $this->opportunities->latest_job_transactions();
		$this->run_has_profit = OpportunityNotice::run_has_profit( $this->opportunities->summary() );

		if ( self::profit_is_preview_only() ) {
			// Free preview: the top rows by profit lead and show their
			// figure; every other row ranks by lift, the pairs below the
			// evidence floor last, the AI suggestions after those.
			$this->preview_ids = $this->opportunities->free_preview_ids( OpportunityProfit::FREE_PREVIEW );
			$rows              = $this->opportunities->list_free_preview( $per_page, $offset, OpportunityProfit::FREE_PREVIEW );
		} else {
			$rows = $this->opportunities->list_top( $per_page, $offset );
		}
		// Distinct pairs: a pair stored in both directions counts once.
		$total = $this->opportunities->count_active();

		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->items           = $rows;

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/**
	 * Print one row, preceded by the "Suggested by AI" heading before the
	 * first AI suggestion on the page.
	 *
	 * @param array<string, mixed> $item
	 */
	public function single_row( $item ): void {
		if ( ! $this->ai_heading_printed && PairSource::is_ai( (array) $item ) ) {
			$this->ai_heading_printed = true;
			printf(
				'<tr class="mbawoo-group-heading"><th colspan="%d" scope="colgroup" style="background:#f6f7f7;padding:10px;"><strong>%s</strong> <span style="font-weight:400;color:#646970;">%s</span></th></tr>',
				(int) $this->get_column_count(),
				esc_html__( 'Suggested by AI', 'marketbasketanalysis' ),
				esc_html__( 'These products have no order history together yet. AI suggests them from your catalog.', 'marketbasketanalysis' )
			);
		}
		parent::single_row( $item );
	}

	/** The product names, then the plain evidence and which product to recommend. */
	public function column_pairing( array $item ): string {
		$decoded    = json_decode( (string) ( $item['antecedent_json'] ?? '[]' ), true );
		$ids        = is_array( $decoded ) ? array_map( 'intval', $decoded ) : array();
		$consequent = (int) ( $item['consequent_id'] ?? 0 );

		$html  = $this->render_product_chips( $ids );
		$html .= ' <span aria-hidden="true">+</span> ';
		$html .= $this->render_product_chips( array( $consequent ) );
		$html .= '<div style="color:#646970;font-size:12px;margin-top:4px;">';

		if ( PairSource::is_ai( $item ) ) {
			// No order count: no order held this pair. The reason instead.
			$reason = trim( (string) ( $item['ai_reason'] ?? '' ) );
			$html  .= esc_html( $reason !== '' ? $reason : __( 'Suggested from your catalog.', 'marketbasketanalysis' ) );
		} else {
			$times = OpportunityRepository::times_bought_together( $item, $this->transactions );
			$html .= esc_html(
				sprintf(
					/* translators: %s: number of orders that contained these products together */
					_n( 'Bought together %s time.', 'Bought together %s times.', $times, 'marketbasketanalysis' ),
					number_format_i18n( $times )
				)
			);
		}
		$html .= ' ' . esc_html(
			sprintf(
				/* translators: 1: the product to recommend, 2: the product (or products) a shopper is viewing */
				__( 'Recommend %1$s to shoppers viewing %2$s.', 'marketbasketanalysis' ),
				self::product_name( $consequent ),
				implode( ' + ', array_map( array( self::class, 'product_name' ), $ids ) )
			)
		);
		if ( ! PairSource::is_ai( $item ) && PairSource::VERDICT_CHECK === (string) ( $item['ai_verdict'] ?? '' ) ) {
			$html .= '<div style="margin-top:4px;color:#996800;"><strong>' . esc_html__( 'Worth a look', 'marketbasketanalysis' ) . '</strong> '
				. esc_html( (string) ( $item['ai_reason'] ?? '' ) ) . '</div>';
		}
		return $html . '</div>';
	}

	/**
	 * The row's one value cell.
	 *
	 *   - AI suggestion: margin per sale, or "No cost set".
	 *   - No row of the run has a profit figure: how the pair sells
	 *     together, in plain words. The reason there is no profit is given
	 *     once, in the notice above the list.
	 *   - Below the evidence floor: "Low evidence" (on every plan, never a
	 *     figure and never a lock).
	 *   - No figure: a few words saying why; the sentence is in Details.
	 *   - Past the preview rows when profit is preview-only: a lock.
	 *   - Otherwise the profit per month.
	 */
	public function column_profit( array $item ): string {
		$times = OpportunityRepository::times_bought_together( $item, $this->transactions );
		$muted = '<span style="color:#646970;">%s</span>';

		if ( PairSource::is_ai( $item ) || ! $this->run_has_profit || ! OpportunityRank::meets_floor( $times ) ) {
			return sprintf( $muted, esc_html( ProfitFigure::cell_text( $item, $times, $this->run_has_profit ) ) );
		}

		$profit = (float) ( $item['estimated_profit'] ?? 0 );
		if ( $profit <= 0.0 ) {
			return sprintf( $muted, esc_html( ProfitFigure::cell_text( $item, $times, true ) ) );
		}

		if ( $this->preview_ids !== null && ! isset( $this->preview_ids[ (int) ( $item['opportunity_id'] ?? 0 ) ] ) ) {
			return self::locked_cell();
		}

		return '<strong>' . esc_html( ProfitFigure::amount_text( $profit ) ) . '</strong>';
	}

	/**
	 * The cell of a row whose profit figure the Free plan does not show: a
	 * lock and the plan name. The explanation is given once, in the notice
	 * above the list. Empty on the WordPress.org build, which locks nothing.
	 */
	private static function locked_cell(): string {
		$cell = '';
		return $cell;
	}

	/**
	 * The row's one status control and its two actions. The status reads
	 * "Shown first on the product page" with a control to stop, or offers
	 * "Show on product page"; it appears nowhere else on the row.
	 */
	public function column_actions( array $item ): string {
		$id     = (int) ( $item['opportunity_id'] ?? 0 );
		$pinned = ( (int) ( $item['override_pinned'] ?? 0 ) ) === 1;

		$links = array();
		if ( $pinned ) {
			$links[] = sprintf(
				'<span class="dashicons dashicons-sticky" style="color:#dba617;font-size:14px;height:14px;width:14px;vertical-align:text-bottom;" aria-hidden="true"></span> %s <a href="%s">%s</a>',
				esc_html__( 'Shown first on the product page.', 'marketbasketanalysis' ),
				esc_url( OpportunitiesPage::row_action_url( $id, 'unpin' ) ),
				esc_html__( 'Stop', 'marketbasketanalysis' )
			);
		} else {
			$links[] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( OpportunitiesPage::row_action_url( $id, 'pin' ) ),
				esc_html__( 'Show on product page', 'marketbasketanalysis' )
			);
		}
		$links[] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( OpportunitiesPage::create_bundle_url( $id ) ),
			esc_html__( 'Create bundle', 'marketbasketanalysis' )
		);
		$links[] = sprintf(
			'<a href="%s" style="color:#b32d2e;">%s</a>',
			esc_url( OpportunitiesPage::row_action_url( $id, 'hide' ) ),
			esc_html__( 'Hide', 'marketbasketanalysis' )
		);
		return implode( ' | ', $links );
	}

	/**
	 * Everything behind the row, collapsed by default: SKUs, the
	 * statistics, the other direction of the pair, why there is no profit
	 * figure, and the AI sense check.
	 */
	public function column_details( array $item ): string {
		$ids   = OpportunityRepository::product_ids( $item );
		$is_ai = PairSource::is_ai( $item );
		$times = OpportunityRepository::times_bought_together( $item, $this->transactions );

		$rows = array();
		$skus = self::sku_text( $ids );
		if ( $skus !== '' ) {
			$rows[ __( 'SKUs', 'marketbasketanalysis' ) ] = $skus;
		}
		if ( $is_ai ) {
			// No support and no lift: no order held this pair.
			$rows[ __( 'Source', 'marketbasketanalysis' ) ]        = __( 'Suggested by AI from product names, categories and prices. Not based on orders.', 'marketbasketanalysis' );
			$rows[ __( 'AI confidence', 'marketbasketanalysis' ) ] = number_format_i18n( (float) ( $item['confidence'] ?? 0 ) * 100, 0 ) . '%';
		} else {
			$rows[ __( 'Support', 'marketbasketanalysis' ) ]          = number_format_i18n( (float) ( $item['support'] ?? 0 ) * 100, 2 ) . '%';
			$rows[ __( 'Confidence', 'marketbasketanalysis' ) ]       = number_format_i18n( (float) ( $item['confidence'] ?? 0 ) * 100, 1 ) . '%';
			$rows[ __( 'Lift', 'marketbasketanalysis' ) ]             = number_format_i18n( (float) ( $item['lift'] ?? 0 ), 2 );
			$rows[ __( 'Items in the set', 'marketbasketanalysis' ) ] = number_format_i18n( count( $ids ) );
			$rows[ __( 'Score', 'marketbasketanalysis' ) ]            = number_format_i18n( (float) ( $item['score'] ?? 0 ), 1 );
		}

		$notes = array();
		if ( ! $is_ai ) {
			if ( ! OpportunityRank::meets_floor( $times ) ) {
				$notes[] = ProfitFigure::low_evidence_text( $times );
			} elseif ( (float) ( $item['estimated_profit'] ?? 0 ) > 0.0 ) {
				$notes[] = __( 'Profit per month is an estimate: the extra units of the recommended product this pairing sells in a month, times its price less its cost.', 'marketbasketanalysis' );
			} elseif ( $this->run_has_profit ) {
				$notes[] = ProfitFigure::missing_text( ProfitFigure::state( $item ) );
			}
			foreach ( (array) ( $item['alternates'] ?? array() ) as $alternate ) {
				$notes[] = $this->alternate_text( (array) $alternate );
			}
			if ( PairSource::VERDICT_MAKES_SENSE === (string) ( $item['ai_verdict'] ?? '' ) ) {
				$notes[] = __( 'Checked by AI: this pairing makes sense.', 'marketbasketanalysis' );
			}
		}

		$html = '<details><summary>' . esc_html__( 'Details', 'marketbasketanalysis' ) . '</summary><dl style="margin:0.5em 0 0;display:grid;grid-template-columns:auto auto;gap:2px 12px;">';
		foreach ( $rows as $label => $value ) {
			$html .= '<dt style="color:#646970;">' . esc_html( (string) $label ) . '</dt><dd style="margin:0;">' . esc_html( $value ) . '</dd>';
		}
		$html .= '</dl>';
		foreach ( $notes as $note ) {
			$html .= '<p style="margin:0.5em 0 0;color:#646970;font-size:12px;">' . esc_html( $note ) . '</p>';
		}
		return $html . '</details>';
	}

	/**
	 * The sentence that mentions the other direction of a pair: "The
	 * reverse also holds: recommend A to shoppers viewing B", with its
	 * figure when it has one the row may show.
	 *
	 * @param array<string, mixed> $alternate The direction the list does not show.
	 */
	private function alternate_text( array $alternate ): string {
		$decoded = json_decode( (string) ( $alternate['antecedent_json'] ?? '[]' ), true );
		$ids     = is_array( $decoded ) ? array_map( 'intval', $decoded ) : array();
		$text    = sprintf(
			/* translators: 1: the product to recommend, 2: the product (or products) a shopper is viewing */
			__( 'The reverse also holds: recommend %1$s to shoppers viewing %2$s.', 'marketbasketanalysis' ),
			self::product_name( (int) ( $alternate['consequent_id'] ?? 0 ) ),
			implode( ' + ', array_map( array( self::class, 'product_name' ), $ids ) )
		);
		$profit = ProfitFigure::shown_profit( $alternate, (int) ( $alternate['pair_orders'] ?? 0 ) );
		$locked = $this->preview_ids !== null && ! isset( $this->preview_ids[ (int) ( $alternate['opportunity_id'] ?? 0 ) ] );
		if ( $profit > 0.0 && ! $locked ) {
			$text .= ' ' . ProfitFigure::amount_text( $profit ) . '.';
		}
		return $text;
	}

	public function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	/**
	 * The product names as links to their edit screens. Names only: SKUs
	 * are in the row's Details.
	 *
	 * @param int[] $ids
	 */
	private function render_product_chips( array $ids ): string {
		if ( $ids === array() ) {
			return '';
		}
		$chips = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product instanceof \WC_Product ) {
				$chips[] = sprintf(
					'<a href="%s" style="display:inline-block;padding:2px 6px;border:1px solid #c3c4c7;border-radius:3px;text-decoration:none;font-size:12px;">%s</a>',
					esc_url( (string) get_edit_post_link( $id ) ),
					esc_html( self::product_name( $id ) )
				);
			} else {
				// Deleted / hidden product, still surface the id so
				// operators can investigate, but don't pretend we
				// know its name.
				$chips[] = sprintf(
					'<span style="padding:2px 6px;border:1px solid #c3c4c7;border-radius:3px;font-size:12px;color:#646970;">#%d</span>',
					$id
				);
			}
		}
		return implode( ' ', $chips );
	}

	/**
	 * A product's name for a row: the name; the SKU when the name is
	 * empty; the numeric id when the product is gone or has neither.
	 */
	public static function product_name( int $id ): string {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return '#' . $id;
		}
		$title = trim( (string) $product->get_name() );
		if ( $title !== '' ) {
			return $title;
		}
		$sku = trim( (string) $product->get_sku() );
		return $sku !== '' ? $sku : '#' . $id;
	}

	/**
	 * The SKUs of a row's products, for Details: "Tent: MBA-DEMO-TENT,
	 * Stove: MBA-DEMO-STOVE". '' when no product has a SKU.
	 *
	 * @param int[] $ids
	 */
	public static function sku_text( array $ids ): string {
		$parts = array();
		foreach ( $ids as $id ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$sku = trim( (string) $product->get_sku() );
			if ( $sku !== '' ) {
				$parts[] = self::product_name( $id ) . ': ' . $sku;
			}
		}
		return implode( ', ', $parts );
	}
}
