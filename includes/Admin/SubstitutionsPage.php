<?php
/**
 * Substitutions admin page: the operator-facing view of each source
 * product's top substitute candidates from the latest mining job.
 *
 * Was a read-only grid; it now carries WP bulk actions (Dismiss /
 * Restore / Export CSV the checked rows) plus per-row Dismiss / Restore
 * / View product links, mirroring the Opportunities page selection +
 * bulk pattern so the two screens feel consistent. Selection state lives
 * in the standard WP_List_Table checkbox column; the chosen bulk action
 * is processed here, before the table is rendered, behind the list-table
 * nonce + the manage_woocommerce capability.
 *
 * Dismissing a pairing flips its operator_status to 'dismissed', which
 * suppresses it from the storefront substitute widget + the public
 * /v1/substitutions endpoint (the repository read paths filter on
 * operator_status = 'active'); the response shape is unchanged, only the
 * set of rows narrows. Dismissed pairings stay visible (greyed +
 * filterable) here so they can be restored.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Repository\SubstitutionRepository;

defined( 'ABSPATH' ) || exit;

final class SubstitutionsPage {

	public const SLUG = 'mbawoo-substitutions';

	/** Nonce action for the per-row (GET) Dismiss / Restore links. */
	public const ROW_NONCE_ACTION = 'mbawoo-substitution-row';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 63 );
		// CSV export streams a file and exits, so it must run before any
		// admin chrome is sent. admin_init fires before the page renders.
		add_action( 'admin_init', array( $this, 'maybe_export_csv' ) );
	}

	public function register_menu(): void {
		// Ordering is handled centrally by
		// AdminMenu::relocate_mbawoo_submenu() at priority 9999. Slug sits in
		// the AdminMenu Insights group alongside Opportunities.
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Substitutions', 'marketbasketanalysis' ),
			__( 'MBA: Substitutions', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		global $wpdb;

		$repository = new SubstitutionRepository( $wpdb );
		$job_id     = $repository->latest_done_job_id();
		$status     = $this->current_status_filter();

		$table = new SubstitutionsListTable( $repository, $job_id, $status );

		// Process a submitted bulk action (and any single-row GET action)
		// BEFORE prepare_items() so the freshly-updated rows are the ones
		// rendered below. Canonical WP_List_Table flow: the table declares
		// the actions (get_bulk_actions), the page handles the POST.
		$notice  = $this->process_row_action( $repository );
		$notice .= $this->process_bulk_action( $table, $repository );

		$table->prepare_items();

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MarketBasketAnalysis: Substitutions', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'For each product, the top substitute candidates from your most-recent mining job. These drive the out-of-stock substitute widget and the public substitutions API.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_OPPORTUNITIES, __( 'Reading your substitutions', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';
		echo '<p>' . esc_html__( 'Check the rows you want, then pick Dismiss selected to hide those pairings from the storefront, Restore selected to bring them back, or Export selected to CSV. Dismissed pairings stay listed here so you can restore them.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_BULK_ACTIONS, __( 'About bulk actions', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		// Never-run: no completed mining job exists, so there is no
		// substitution data of any kind yet. Show the run-a-job guidance
		// rather than a bare notice, mirroring the BigCommerce substitutions
		// screen's never-run variant.
		if ( $job_id === 0 ) {
			MiningEmptyState::render(
				__( 'substitutions', 'marketbasketanalysis' ),
				MiningEmptyState::VARIANT_NEVER_RUN
			);
			echo '</div>';
			return;
		}

		// A job has completed. When the unfiltered grid is genuinely empty
		// (the job produced no substitutions at all), show the ran-empty
		// guidance. A grid that is empty only because the Active / Dismissed
		// FILTER is narrowing it is not an empty state, so the table below
		// renders normally with its status sub-nav instead. Mirrors the
		// BigCommerce filtersActive vs ran-empty branch.
		if ( $status === '' && $repository->count_for_admin( $job_id, '' ) === 0 ) {
			MiningEmptyState::render(
				__( 'substitutions', 'marketbasketanalysis' ),
				MiningEmptyState::VARIANT_RAN_EMPTY
			);
			echo '</div>';
			return;
		}

		if ( $notice !== '' ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html( $notice )
			);
		}

		// Status-filter views (All | Active | Dismissed), the standard WP
		// list-table sub-nav above the table.
		echo wp_kses( $this->views_html( $repository, $job_id, $status ), Kses::allowed() );

		// The bulk-action controls (the action dropdown + the per-row and
		// select-all checkboxes) only submit when wrapped in a form that
		// POSTs back to this same page. WP_List_Table renders the dropdown
		// + checkboxes AND emits the "bulk-{plural}" nonce field itself in
		// display_tablenav(); we only own the surrounding <form>. The page
		// + status query vars keep WP on this screen/view after the POST.
		printf(
			'<form method="post" action="%s">',
			esc_url( admin_url( 'admin.php?page=' . self::SLUG ) )
		);
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( self::SLUG ) );
		printf( '<input type="hidden" name="status" value="%s" />', esc_attr( $status ) );
		$table->display();
		echo '</form>';

		echo '</div>';
	}

	/**
	 * Apply the submitted bulk action to the checked substitution ids.
	 * Returns a human-readable success notice (empty string when there was
	 * nothing to do). Verifies the list-table nonce + the admin capability
	 * before touching the database, the same gate WP core's own list tables
	 * use. The CSV export action is handled earlier (maybe_export_csv) so it
	 * can stream a file before any output; here it is a no-op.
	 */
	private function process_bulk_action(
		SubstitutionsListTable $table,
		SubstitutionRepository $repository
	): string {
		$action = $table->current_action();
		if ( $action === false || $action === '' || $action === 'export' ) {
			return '';
		}

		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to update substitutions.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( $table->bulk_nonce_action() );

		$ids = $this->posted_ids();
		if ( $ids === array() ) {
			return '';
		}

		switch ( $action ) {
			case 'dismiss':
				$count = $repository->bulk_set_status( $ids, SubstitutionRepository::STATUS_DISMISSED );
				return sprintf(
					/* translators: %d: number of substitution pairings dismissed */
					_n(
						'%d substitution dismissed.',
						'%d substitutions dismissed.',
						$count,
						'marketbasketanalysis'
					),
					$count
				);
			case 'restore':
				$count = $repository->bulk_set_status( $ids, SubstitutionRepository::STATUS_ACTIVE );
				return sprintf(
					/* translators: %d: number of substitution pairings restored */
					_n(
						'%d substitution restored.',
						'%d substitutions restored.',
						$count,
						'marketbasketanalysis'
					),
					$count
				);
			default:
				return '';
		}
	}

	/**
	 * Apply a single-row Dismiss / Restore link (a nonce-protected GET from
	 * SubstitutionsListTable::row_status_actions). Returns a success notice
	 * or '' when there is no row action to process. Verifies the row nonce
	 * + the admin capability before touching the database.
	 */
	private function process_row_action( SubstitutionRepository $repository ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified below before any state change.
		$action = isset( $_GET['mbawoo_row_action'] ) ? sanitize_key( (string) wp_unslash( $_GET['mbawoo_row_action'] ) ) : '';
		if ( $action !== 'dismiss' && $action !== 'restore' ) {
			return '';
		}

		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to update substitutions.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::ROW_NONCE_ACTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified immediately above.
		$id = isset( $_GET['substitution'] ) ? (int) $_GET['substitution'] : 0;
		if ( $id <= 0 ) {
			return '';
		}

		$status  = $action === 'dismiss'
			? SubstitutionRepository::STATUS_DISMISSED
			: SubstitutionRepository::STATUS_ACTIVE;
		$changed = $repository->set_status( $id, $status );
		if ( ! $changed ) {
			return '';
		}
		return $action === 'dismiss'
			? __( '1 substitution dismissed.', 'marketbasketanalysis' )
			: __( '1 substitution restored.', 'marketbasketanalysis' );
	}

	/**
	 * Stream a CSV of the selected pairings when the "Export selected to
	 * CSV" bulk action is submitted. Hooked on admin_init so it can send
	 * the file before any admin HTML. Verifies the same list-table nonce +
	 * capability the in-page bulk handler uses, then exits. A no-op on any
	 * other request.
	 */
	public function maybe_export_csv(): void {
		// Only on this page's bulk-action POST.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified below before any output.
		$page = isset( $_REQUEST['page'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['page'] ) ) : '';
		if ( $page !== self::SLUG ) {
			return;
		}
		if ( $this->requested_bulk_action() !== 'export' ) {
			return;
		}

		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to export substitutions.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( 'bulk-' . SubstitutionsListTable::PLURAL );

		$ids = $this->posted_ids();
		if ( $ids === array() ) {
			// Nothing selected: fall through to the normal page render with
			// no notice rather than streaming an empty file.
			return;
		}

		global $wpdb;
		$repository = new SubstitutionRepository( $wpdb );
		$rows       = $repository->export_rows( $ids );

		$this->stream_csv( $rows );
	}

	/**
	 * Send the export rows as a CSV download and exit. Columns: sku,
	 * substitute sku, score, reason, status. Product ids are resolved to
	 * SKUs (falling back to the numeric id when a product has no SKU or has
	 * been deleted). Cells are formula-neutralized + RFC 4180 quoted,
	 * matching the feed-builder CSV convention.
	 *
	 * @param array<int, array{substitution_id:int, product_id:int, substitute_product_id:int, score:float, reason:string, operator_status:string}> $rows
	 */
	private function stream_csv( array $rows ): void {
		$filename = 'mbawoo-substitutions-' . gmdate( 'Ymd-His' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		// fputcsv() writes quoted, formula-neutralized rows straight into
		// the response stream, so no variable is ever echoed.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://output response stream for fputcsv; no file is written.
		$out = fopen( 'php://output', 'w' );
		if ( $out === false ) {
			exit;
		}

		self::put_csv_row( $out, array( 'sku', 'substitute_sku', 'score', 'reason', 'status' ) );
		foreach ( $rows as $row ) {
			self::put_csv_row(
				$out,
				array(
					$this->sku_for( (int) $row['product_id'] ),
					$this->sku_for( (int) $row['substitute_product_id'] ),
					number_format( (float) $row['score'], 4, '.', '' ),
					(string) $row['reason'],
					(string) $row['operator_status'],
				)
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the php://output stream opened above.
		fclose( $out );
		exit;
	}

	/**
	 * Resolve a product id to its SKU for the CSV, falling back to the
	 * numeric id when the product has no SKU or no longer exists so a row
	 * is never blank.
	 */
	private function sku_for( int $id ): string {
		if ( $id <= 0 ) {
			return '';
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		if ( $product instanceof \WC_Product ) {
			$sku = trim( (string) $product->get_sku() );
			if ( $sku !== '' ) {
				return $sku;
			}
		}
		return (string) $id;
	}

	/**
	 * The active status-filter view ('' = all, or active / dismissed).
	 * Sanitized off the request; anything else collapses to ''.
	 */
	private function current_status_filter(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selector; no state change.
		$raw = isset( $_REQUEST['status'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['status'] ) ) : '';
		if ( $raw === SubstitutionRepository::STATUS_ACTIVE || $raw === SubstitutionRepository::STATUS_DISMISSED ) {
			return $raw;
		}
		return '';
	}

	/**
	 * The bulk action requested via either WP_List_Table dropdown (top or
	 * bottom), read directly so the admin_init export hook can act before
	 * the list table is constructed.
	 */
	private function requested_bulk_action(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- nonce verified by the caller (maybe_export_csv) before any output.
		$top = isset( $_REQUEST['action'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( $top !== '' && $top !== '-1' ) {
			return $top;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- nonce verified by the caller (maybe_export_csv) before any output.
		$bottom = isset( $_REQUEST['action2'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['action2'] ) ) : '';
		return ( $bottom !== '' && $bottom !== '-1' ) ? $bottom : '';
	}

	/**
	 * The checked substitution ids off the bulk-action POST, scrubbed to a
	 * list of positive ints. WP_List_Table posts them under the field name
	 * SubstitutionsListTable::column_cb() sets ('substitution[]').
	 *
	 * @return int[]
	 */
	private function posted_ids(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the bulk/export nonce is verified by every caller before this runs.
		$raw = isset( $_POST['substitution'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['substitution'] ) ) : array();
		$ids = array();
		foreach ( $raw as $value ) {
			$id = (int) $value;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * The All | Active | Dismissed view links above the table, each
	 * carrying its filtered count, matching the standard WP list-table
	 * status sub-nav. The current view is bold (aria-current).
	 */
	private function views_html( SubstitutionRepository $repository, int $job_id, string $current ): string {
		$all      = $repository->count_for_admin( $job_id, '' );
		$active   = $repository->count_for_admin( $job_id, SubstitutionRepository::STATUS_ACTIVE );
		$dismiss  = $repository->count_for_admin( $job_id, SubstitutionRepository::STATUS_DISMISSED );
		$base_url = admin_url( 'admin.php?page=' . self::SLUG );

		$views = array(
			''                                       => array( __( 'All', 'marketbasketanalysis' ), $all ),
			SubstitutionRepository::STATUS_ACTIVE    => array( __( 'Active', 'marketbasketanalysis' ), $active ),
			SubstitutionRepository::STATUS_DISMISSED => array( __( 'Dismissed', 'marketbasketanalysis' ), $dismiss ),
		);

		$items = array();
		foreach ( $views as $key => $view ) {
			list( $label, $count ) = $view;
			$url                   = $key === '' ? $base_url : add_query_arg( 'status', $key, $base_url );
			$is_active             = $key === $current;
			$items[]               = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( $url ),
				$is_active ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				(int) $count
			);
		}

		return '<ul class="subsubsub"><li>' . implode( ' | </li><li>', $items ) . '</li></ul>';
	}

	/**
	 * Formula-neutralize a CSV cell (OWASP CSV-injection mitigation),
	 * mirroring the feed-builder convention. fputcsv() does the RFC 4180
	 * quoting when the row is written.
	 */
	private static function csv_neutralize( string $v ): string {
		if ( $v === '' ) {
			return '';
		}
		$first = $v[0];
		if ( $first === '=' || $first === '+' || $first === '-' || $first === '@'
			|| $first === "\t" || $first === "\r" ) {
			$v = "'" . $v;
		}
		return $v;
	}

	/**
	 * Write one formula-neutralized CSV row. An empty escape character keeps
	 * the output strictly RFC 4180 (only the enclosure is doubled) and avoids
	 * the PHP 8.4 deprecation of the implicit backslash escape.
	 *
	 * @param resource           $stream Writable stream.
	 * @param array<int, string> $cells  Raw cell values.
	 */
	private static function put_csv_row( $stream, array $cells ): void {
		fputcsv( $stream, array_map( array( self::class, 'csv_neutralize' ), $cells ), ',', '"', '', "\r\n" );
	}
}
