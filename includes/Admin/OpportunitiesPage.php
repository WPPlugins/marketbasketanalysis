<?php
/**
 * Opportunities admin page: the operator-facing view of the
 * scored, ranked mining output.
 *
 * The table now carries WP bulk actions (Bundle / Dismiss / Reactivate
 * the checked rows), mirroring the BigCommerce opportunities bulk bar.
 * Selection state lives in the standard WP_List_Table checkbox column;
 * the chosen bulk action is processed here, before the table is
 * rendered, behind the list-table nonce + the manage_woocommerce
 * capability. Single-row actions land in a follow-up.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Repository\JobRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;

defined( 'ABSPATH' ) || exit;

final class OpportunitiesPage {

	public const SLUG = 'mbawoo-opportunities';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 63 );
	}

	public function register_menu(): void {
		// Ordering is handled centrally by
		// AdminMenu::relocate_mbawoo_submenu() at priority 9999.
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Opportunities', 'marketbasketanalysis' ),
			__( 'MBA: Opportunities', 'marketbasketanalysis' ),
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

		$repository = new OpportunityRepository( $wpdb );
		$table      = new OpportunitiesListTable( $repository );

		// Process a submitted bulk action BEFORE prepare_items() so the
		// freshly-updated rows are the ones rendered below. This is the
		// canonical WP_List_Table flow: the table declares the actions
		// (get_bulk_actions), the page handles the POST.
		$notice = $this->process_bulk_action( $table, $repository );

		$table->prepare_items();

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MarketBasketAnalysis: Opportunities', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'Ranked bundle and cross-sell opportunities from your most-recent mining job.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_OPPORTUNITIES, __( 'Reading your opportunities', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';
		echo '<p>' . esc_html__( 'Check the rows you want, then pick Bundle selected to feature those pairs in your FBT and Bundle widgets, or Dismiss selected to suppress them from the storefront.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_BULK_ACTIONS, __( 'About bulk actions', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		if ( $notice !== '' ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html( $notice )
			);
		}

		// Empty-state guidance. An empty grid here means either no mining
		// job has run yet (never-run: point the merchant at the Jobs page or
		// the AI catalog path) or a job ran but surfaced no opportunities
		// (ran-empty: lower thresholds, add volume, or try the AI path). The
		// Opportunities grid has no status filter, so there is no
		// "filtered-empty" case to distinguish, every empty grid is one of
		// these two. Mirrors the BigCommerce opportunities screen gate.
		if ( $repository->count_active() === 0 ) {
			$variant = ( new JobRepository( $wpdb ) )->has_completed_job()
				? MiningEmptyState::VARIANT_RAN_EMPTY
				: MiningEmptyState::VARIANT_NEVER_RUN;
			MiningEmptyState::render( __( 'opportunities', 'marketbasketanalysis' ), $variant );
			echo '</div>';
			return;
		}

		// The bulk-action controls (the action dropdown + the per-row and
		// select-all checkboxes) only submit when wrapped in a form that
		// POSTs back to this same page. WP_List_Table renders the dropdown
		// + checkboxes AND emits the "bulk-{plural}" nonce field itself in
		// display_tablenav(); we only own the surrounding <form>. The page
		// query var keeps WP on this admin screen after the POST.
		printf(
			'<form method="post" action="%s">',
			esc_url( admin_url( 'admin.php?page=' . self::SLUG ) )
		);
		// Preserve the current page slug across the bulk-action POST.
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( self::SLUG ) );
		$table->display();
		echo '</form>';

		echo '</div>';
	}

	/**
	 * Apply the submitted bulk action to the checked opportunity ids.
	 * Returns a human-readable success notice (empty string when there
	 * was nothing to do). Verifies the list-table nonce + the admin
	 * capability before touching the database, the same gate WP core's
	 * own list tables use.
	 */
	private function process_bulk_action(
		OpportunitiesListTable $table,
		OpportunityRepository $repository
	): string {
		$action = $table->current_action();
		if ( $action === false || $action === '' ) {
			return '';
		}

		// Capability + nonce. We emit the matching "bulk-{plural}" nonce
		// field around the table in render(); verify it here before
		// touching the database.
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to update opportunities.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( $table->bulk_nonce_action() );

		// Sanitize the checked ids. WP_List_Table posts the checkbox
		// values under the field name we set in column_cb().
		$raw = isset( $_POST['opportunity'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['opportunity'] ) ) : array();
		$ids = array();
		foreach ( $raw as $value ) {
			$id = (int) $value;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		if ( $ids === array() ) {
			return '';
		}

		switch ( $action ) {
			case 'bundle':
				$count = $repository->bulk_bundle( $ids );
				return sprintf(
					/* translators: %d: number of opportunities updated */
					_n(
						'%d opportunity featured as a bundle.',
						'%d opportunities featured as bundles.',
						$count,
						'marketbasketanalysis'
					),
					$count
				);
			case 'dismiss':
				$count = $repository->bulk_set_dismissed( $ids, true );
				return sprintf(
					/* translators: %d: number of opportunities dismissed */
					_n(
						'%d opportunity dismissed.',
						'%d opportunities dismissed.',
						$count,
						'marketbasketanalysis'
					),
					$count
				);
			case 'reactivate':
				$count = $repository->bulk_set_dismissed( $ids, false );
				return sprintf(
					/* translators: %d: number of opportunities reactivated */
					_n(
						'%d opportunity reactivated.',
						'%d opportunities reactivated.',
						$count,
						'marketbasketanalysis'
					),
					$count
				);
			default:
				return '';
		}
	}
}
