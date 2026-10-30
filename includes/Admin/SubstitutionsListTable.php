<?php
/**
 * WP_List_Table for wp_mbawoo_substitutions, the operator-facing view of
 * each source product's top substitute candidates (one row per
 * source -> substitute pairing, with reason code + score).
 *
 * Was a read-only grid; it now carries WP bulk actions (Dismiss /
 * Restore / Export CSV the checked rows) plus per-row Dismiss / Restore
 * / View product links, mirroring the OpportunitiesListTable selection +
 * bulk pattern. Selection state lives in the standard WP_List_Table
 * checkbox column; the chosen bulk action is processed by
 * SubstitutionsPage before the table is rendered.
 *
 * The selectable unit is the individual (source -> substitute) pairing,
 * because that is the unit the storefront substitute widget + the public
 * /v1/substitutions endpoint surface and suppress. Dismissed pairings
 * stay visible (greyed) so an operator can restore them.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Repository\SubstitutionRepository;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

final class SubstitutionsListTable extends \WP_List_Table {

	/**
	 * The list-table "plural" handle. WP_List_Table derives the
	 * bulk-action nonce action from it ("bulk-{plural}"), so the page that
	 * owns the surrounding <form> references this constant to emit + verify
	 * the matching nonce without reaching into the protected $_args
	 * property. Mirrors OpportunitiesListTable::PLURAL.
	 */
	public const PLURAL = 'mbawoo_substitutions';

	public function __construct(
		private readonly SubstitutionRepository $substitutions,
		private readonly int $job_id,
		private readonly string $status_filter = ''
	) {
		parent::__construct(
			array(
				'singular' => 'mbawoo_substitution',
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
	 * Empty-grid message. The page intercepts the two true empty states
	 * (no job has run, or a job ran but produced nothing) before the table
	 * renders, so by the time this fires the grid is empty only because the
	 * Active / Dismissed status FILTER is narrowing it. The hint nudges the
	 * operator to widen the filter or run a fresh job, matching the
	 * BigCommerce filtersActive copy. Falls back to the same wording for the
	 * unfiltered case so the table is never a bare "No items found." line.
	 */
	public function no_items(): void {
		esc_html_e(
			'No substitutions match the current filters. Adjust the filters or run a fresh mining job.',
			'marketbasketanalysis'
		);
	}

	public function get_columns(): array {
		return array(
			// The leading checkbox column WP_List_Table renders via
			// column_cb(); its presence is what enables the bulk-action UI
			// (select-all box + bulk dropdown).
			'cb'         => '<input type="checkbox" />',
			'product'    => __( 'If out of stock', 'marketbasketanalysis' ),
			'substitute' => __( 'Substitute with', 'marketbasketanalysis' ),
			'reason'     => __( 'Reason', 'marketbasketanalysis' ),
			'score'      => __( 'Score', 'marketbasketanalysis' ),
			'status'     => __( 'Status', 'marketbasketanalysis' ),
		);
	}

	/**
	 * Bulk actions offered above + below the table. Mirrors the
	 * Opportunities bulk bar: Dismiss the selected pairings (suppress them
	 * from the storefront substitute widget + the public substitutions
	 * API), Restore previously-dismissed pairings, or Export the selected
	 * pairings to CSV. The selected action + the checked substitution_ids
	 * are processed by SubstitutionsPage before the table is prepared.
	 *
	 * @return array<string, string>
	 */
	public function get_bulk_actions(): array {
		return array(
			'dismiss' => __( 'Dismiss selected', 'marketbasketanalysis' ),
			'restore' => __( 'Restore selected', 'marketbasketanalysis' ),
			'export'  => __( 'Export selected to CSV', 'marketbasketanalysis' ),
		);
	}

	/**
	 * The per-row checkbox. WP_List_Table looks for column_cb() to fill the
	 * leading 'cb' column. The value is the substitution_id; the page reads
	 * the checked ids out of $_POST['substitution'] when processing the
	 * bulk action (after verifying the list-table nonce).
	 */
	public function column_cb( $item ): string {
		$id = (int) ( $item['substitution_id'] ?? 0 );
		return sprintf(
			'<input type="checkbox" name="substitution[]" value="%d" aria-label="%s" />',
			$id,
			esc_attr(
				sprintf(
					/* translators: %d: substitution pairing id */
					__( 'Select substitution %d', 'marketbasketanalysis' ),
					$id
				)
			)
		);
	}

	public function prepare_items(): void {
		$per_page     = 25;
		$current_page = $this->get_pagenum();
		$offset       = ( $current_page - 1 ) * $per_page;

		$rows  = $this->substitutions->list_for_admin( $this->job_id, $per_page, $offset, $this->status_filter );
		$total = $this->substitutions->count_for_admin( $this->job_id, $this->status_filter );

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
	 * The source product, with the per-row action links underneath
	 * (View product, Dismiss / Restore). WP_List_Table renders the
	 * row-actions markup returned by $this->row_actions() inline beneath
	 * the primary column, the same affordance core list tables use.
	 */
	public function column_product( array $item ): string {
		$id   = (int) ( $item['product_id'] ?? 0 );
		$chip = $this->render_product_chip( $id );

		$actions   = array();
		$view_link = $this->view_product_link( $id );
		if ( $view_link !== '' ) {
			$actions['view'] = $view_link;
		}
		$actions = array_merge( $actions, $this->row_status_actions( $item ) );

		return $chip . $this->row_actions( $actions );
	}

	public function column_substitute( array $item ): string {
		return $this->render_product_chip( (int) ( $item['substitute_product_id'] ?? 0 ) );
	}

	public function column_reason( array $item ): string {
		return esc_html( $this->reason_label( (string) ( $item['reason'] ?? '' ) ) );
	}

	public function column_score( array $item ): string {
		return esc_html( number_format( (float) ( $item['score'] ?? 0 ), 2 ) );
	}

	/**
	 * The active / dismissed visual state. An active pairing shows a quiet
	 * green pill; a dismissed pairing shows a muted "Dismissed" pill so the
	 * greyed row reads at a glance.
	 */
	public function column_status( array $item ): string {
		$dismissed = (string) ( $item['operator_status'] ?? SubstitutionRepository::STATUS_ACTIVE ) === SubstitutionRepository::STATUS_DISMISSED;
		$label     = $dismissed
			? __( 'Dismissed', 'marketbasketanalysis' )
			: __( 'Active', 'marketbasketanalysis' );
		$bg        = $dismissed ? '#646970' : '#2271b1';
		return sprintf(
			'<span style="display:inline-block;padding:2px 8px;border-radius:3px;background:%s;color:#fff;font-size:11px;">%s</span>',
			esc_attr( $bg ),
			esc_html( $label )
		);
	}

	public function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	/**
	 * Grey out dismissed pairings so the suppressed rows are visually
	 * distinct from the live ones while staying readable + restorable.
	 * WP_List_Table appends the returned class to the row's <tr>.
	 *
	 * @param array<string, mixed> $item
	 */
	public function single_row( $item ): void {
		$dismissed = (string) ( $item['operator_status'] ?? SubstitutionRepository::STATUS_ACTIVE ) === SubstitutionRepository::STATUS_DISMISSED;
		if ( $dismissed ) {
			echo '<tr class="mbawoo-substitution-dismissed" style="opacity:0.55;">';
		} else {
			echo '<tr>';
		}
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * Per-row Dismiss / Restore links. A dismissed pairing offers Restore;
	 * an active one offers Dismiss. Each is a nonce-protected GET back to
	 * the page (the single-row equivalent of the bulk action), processed by
	 * SubstitutionsPage. Returns the row_actions() fragment.
	 *
	 * @param array<string, mixed> $item
	 * @return array<string, string>
	 */
	private function row_status_actions( array $item ): array {
		$id        = (int) ( $item['substitution_id'] ?? 0 );
		$dismissed = (string) ( $item['operator_status'] ?? SubstitutionRepository::STATUS_ACTIVE ) === SubstitutionRepository::STATUS_DISMISSED;
		$action    = $dismissed ? 'restore' : 'dismiss';
		$label     = $dismissed
			? __( 'Restore', 'marketbasketanalysis' )
			: __( 'Dismiss', 'marketbasketanalysis' );

		$url = wp_nonce_url(
			add_query_arg(
				array(
					'page'              => SubstitutionsPage::SLUG,
					'mbawoo_row_action' => $action,
					'substitution'      => $id,
				),
				admin_url( 'admin.php' )
			),
			SubstitutionsPage::ROW_NONCE_ACTION
		);

		return array(
			$action => sprintf(
				'<a href="%s">%s</a>',
				esc_url( $url ),
				esc_html( $label )
			),
		);
	}

	/**
	 * The "View product" row link for a source product, when it still
	 * resolves to an editable WooCommerce product. Returns '' for a
	 * deleted / missing product so we never render a dead link.
	 */
	private function view_product_link( int $id ): string {
		if ( $id <= 0 ) {
			return '';
		}
		$edit = get_edit_post_link( $id );
		if ( ! is_string( $edit ) || $edit === '' ) {
			return '';
		}
		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( $edit ),
			esc_html__( 'View product', 'marketbasketanalysis' )
		);
	}

	/**
	 * Map a stored reason code to a short human label. Falls back to the
	 * raw code so an unrecognized reason still renders something.
	 */
	private function reason_label( string $reason ): string {
		switch ( $reason ) {
			case 'context_overlap':
				return __( 'Bought in similar baskets', 'marketbasketanalysis' );
			case 'co_occurrence':
				return __( 'Frequently co-purchased', 'marketbasketanalysis' );
			case 'same_category':
				return __( 'Same category', 'marketbasketanalysis' );
			default:
				return $reason === '' ? '—' : $reason;
		}
	}

	/**
	 * Render a single "Title (SKU)" product chip, matching the
	 * OpportunitiesListTable chip styling. A deleted / hidden product still
	 * surfaces its id so operators can investigate.
	 */
	private function render_product_chip( int $id ): string {
		if ( $id <= 0 ) {
			return '—';
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		if ( $product instanceof \WC_Product ) {
			return sprintf(
				'<a href="%s" style="display:inline-block;padding:2px 6px;border:1px solid #c3c4c7;border-radius:3px;text-decoration:none;font-size:12px;">%s</a>',
				esc_url( (string) get_edit_post_link( $id ) ),
				esc_html( $this->product_label( $product, $id ) )
			);
		}
		return sprintf(
			'<span style="padding:2px 6px;border:1px solid #c3c4c7;border-radius:3px;font-size:12px;color:#646970;">#%d</span>',
			$id
		);
	}

	/**
	 * Build the "Title (SKU)" label for a product chip, matching the
	 * OpportunitiesListTable convention so the two grids read the same.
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
