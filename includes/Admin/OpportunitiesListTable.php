<?php
/**
 * WP_List_Table for wp_mbawoo_opportunities joined with wp_mbawoo_rules.
 * Shows the scored, ranked output of mining runs, the table
 * operators actually use.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

final class OpportunitiesListTable extends \WP_List_Table {

	/**
	 * The list-table "plural" handle. WP_List_Table derives the
	 * bulk-action nonce action from it ("bulk-{plural}"), so the page
	 * that owns the surrounding <form> references this constant to emit
	 * + verify the matching nonce without reaching into the protected
	 * $_args property.
	 */
	public const PLURAL = 'mbawoo_opportunities';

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

	public function get_columns(): array {
		return array(
			// The leading checkbox column WP_List_Table renders via
			// column_cb(); its presence is what enables the bulk-action
			// UI (select-all box + bulk dropdown).
			'cb'         => '<input type="checkbox" />',
			'antecedent' => __( 'If customer has', 'marketbasketanalysis' ),
			'consequent' => __( 'Recommend', 'marketbasketanalysis' ),
			'action'     => __( 'Action', 'marketbasketanalysis' ),
			'score'      => __( 'Score', 'marketbasketanalysis' ),
			'confidence' => __( 'Confidence', 'marketbasketanalysis' ),
			'lift'       => __( 'Lift', 'marketbasketanalysis' ),
			'pinned'     => __( 'Pinned', 'marketbasketanalysis' ),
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
			'dismiss'    => __( 'Dismiss selected', 'marketbasketanalysis' ),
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

		$rows  = $this->opportunities->list_top( $per_page, $offset );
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

	public function column_antecedent( array $item ): string {
		$decoded = json_decode( (string) ( $item['antecedent_json'] ?? '[]' ), true );
		$ids     = is_array( $decoded ) ? array_map( 'intval', $decoded ) : array();
		return $this->render_product_chips( $ids );
	}

	public function column_consequent( array $item ): string {
		return $this->render_product_chips( array( (int) ( $item['consequent_id'] ?? 0 ) ) );
	}

	public function column_action( array $item ): string {
		$action = (string) ( $item['action'] ?? '' );
		$label  = $action === 'bundle'
			? __( 'Bundle', 'marketbasketanalysis' )
			: __( 'Cross-sell', 'marketbasketanalysis' );
		$color  = $action === 'bundle' ? '#2271b1' : '#646970';
		return sprintf(
			'<span style="display:inline-block;padding:2px 8px;border-radius:3px;background:%s;color:#fff;font-size:11px;">%s</span>',
			esc_attr( $color ),
			esc_html( $label )
		);
	}

	public function column_score( array $item ): string {
		return esc_html( number_format( (float) ( $item['score'] ?? 0 ), 1 ) );
	}

	public function column_confidence( array $item ): string {
		$conf = (float) ( $item['confidence'] ?? 0 );
		return esc_html( number_format( $conf * 100, 1 ) . '%' );
	}

	public function column_lift( array $item ): string {
		return esc_html( number_format( (float) ( $item['lift'] ?? 0 ), 2 ) );
	}

	public function column_pinned( array $item ): string {
		return ( (int) ( $item['override_pinned'] ?? 0 ) ) === 1
			? '<span class="dashicons dashicons-sticky" style="color:#dba617;"></span>'
			: '—';
	}

	public function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	private function render_product_chips( array $ids ): string {
		if ( $ids === array() ) {
			return '—';
		}
		$chips = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product instanceof \WC_Product ) {
				$chips[] = sprintf(
					'<a href="%s" style="display:inline-block;padding:2px 6px;border:1px solid #c3c4c7;border-radius:3px;text-decoration:none;font-size:12px;">%s</a>',
					esc_url( (string) get_edit_post_link( $id ) ),
					esc_html( $this->product_label( $product, $id ) )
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
	 * Build the "Title (SKU)" label for a product chip, matching the
	 * BigCommerce admin grids. When the product carries a SKU we append
	 * it in parentheses so operators can cross-reference the row against
	 * their catalog; when the SKU is blank we fall back to the bare
	 * title, and when the title is somehow empty we fall back to the SKU
	 * (then the numeric id) so a chip is never rendered empty.
	 */
	private function product_label( \WC_Product $product, int $id ): string {
		$title = trim( (string) $product->get_name() );
		$sku   = trim( (string) $product->get_sku() );

		if ( $title !== '' && $sku !== '' ) {
			/* translators: 1: product title, 2: product SKU */
			return sprintf( __( '%1$s (%2$s)', 'marketbasketanalysis' ), $title, $sku );
		}
		if ( $title !== '' ) {
			return $title;
		}
		if ( $sku !== '' ) {
			return $sku;
		}
		return '#' . $id;
	}
}
