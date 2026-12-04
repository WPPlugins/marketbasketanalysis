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

use MarketBasketAnalysis\WooCommerce\Mining\OpportunityPromoter;
use MarketBasketAnalysis\WooCommerce\Repository\BundleProposalRepository;
use MarketBasketAnalysis\WooCommerce\Repository\JobRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;
use MarketBasketAnalysis\WooCommerce\Service\Mining\BundleProposalService;

defined( 'ABSPATH' ) || exit;

final class OpportunitiesPage {

	public const SLUG = 'mbawoo-opportunities';

	/** admin-post action + nonce for the one-click Create bundle link. */
	public const ACTION_CREATE_BUNDLE = 'mbawoo_opportunity_create_bundle';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 63 );
		add_action( 'admin_post_' . self::ACTION_CREATE_BUNDLE, array( $this, 'handle_create_bundle' ) );
		add_action( 'admin_post_' . self::ACTION_ROW, array( $this, 'handle_row_action' ) );
	}

	/** admin-post action + nonce for the per-row Show on product page / Hide links. */
	public const ACTION_ROW = 'mbawoo_opportunity_row';

	/** The per-row operations handle_row_action() accepts. */
	private const ROW_OPERATIONS = array( 'pin', 'unpin', 'hide' );

	/**
	 * Nonce-protected link for one per-row operation: `pin` (show first on
	 * the product page), `unpin`, or `hide`.
	 */
	public static function row_action_url( int $opportunity_id, string $operation ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'         => self::ACTION_ROW,
					'opportunity_id' => $opportunity_id,
					'operation'      => $operation,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION_ROW
		);
	}

	/**
	 * Per-row action. Show on product page pins the pairing so the
	 * Frequently bought together widget lists it first; Hide removes it
	 * from the list and from the storefront (Reactivate brings it back).
	 */
	public function handle_row_action(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to update opportunities.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::ACTION_ROW );

		global $wpdb;
		$opportunity_id = isset( $_GET['opportunity_id'] ) ? absint( wp_unslash( $_GET['opportunity_id'] ) ) : 0;
		$operation      = isset( $_GET['operation'] ) ? sanitize_key( (string) wp_unslash( $_GET['operation'] ) ) : '';
		$done           = '';
		if ( $opportunity_id > 0 && in_array( $operation, self::ROW_OPERATIONS, true ) ) {
			$repository = new OpportunityRepository( $wpdb );
			if ( 'hide' === $operation ) {
				// The list shows a pair once, so Hide hides every stored
				// direction of it; otherwise the other direction would take
				// its place.
				$repository->bulk_set_dismissed( $repository->with_other_directions( array( $opportunity_id ) ), true );
			} else {
				$repository->set_pinned( $opportunity_id, 'pin' === $operation );
			}
			$done = $operation;
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => self::SLUG,
					'done' => $done,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/** The notice for a finished per-row action, or '' when there is none. */
	private function row_action_notice(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice display; no state change.
		$done = isset( $_GET['done'] ) ? sanitize_key( (string) wp_unslash( $_GET['done'] ) ) : '';
		switch ( $done ) {
			case 'pin':
				return __( 'Done. The Frequently bought together widget lists this pairing first on the product page.', 'marketbasketanalysis' );
			case 'unpin':
				return __( 'Done. This pairing is back in its ranked position.', 'marketbasketanalysis' );
			case 'hide':
				return __( 'Hidden. It no longer shows here or on your storefront.', 'marketbasketanalysis' );
			default:
				return '';
		}
	}

	/**
	 * Nonce-protected link that turns one opportunity into a bundle awaiting
	 * approval on the Bundles screen. Used by the Opportunities rows and the
	 * Home screen.
	 */
	public static function create_bundle_url( int $opportunity_id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'         => self::ACTION_CREATE_BUNDLE,
					'opportunity_id' => $opportunity_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION_CREATE_BUNDLE
		);
	}

	/**
	 * Create bundle: add the opportunity's products to the Bundles screen as
	 * a bundle awaiting approval (nothing goes live and no discount exists
	 * until the merchant approves it there), then open that screen.
	 * Idempotent per opportunity.
	 */
	public function handle_create_bundle(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to update opportunities.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::ACTION_CREATE_BUNDLE );

		global $wpdb;
		$opportunity_id = isset( $_GET['opportunity_id'] ) ? absint( wp_unslash( $_GET['opportunity_id'] ) ) : 0;
		$repository     = new OpportunityRepository( $wpdb );
		$row            = $opportunity_id > 0 ? $repository->find_with_rule( $opportunity_id ) : null;
		$product_ids    = $row !== null ? OpportunityRepository::product_ids( $row ) : array();

		$flash = 'create_failed';
		if ( count( $product_ids ) >= 2 ) {
			// A pair below the evidence floor carries no profit figure onto
			// its bundle. The count comes from the row's own job.
			$profit  = ProfitFigure::shown_profit(
				$row,
				OpportunityRepository::times_bought_together( $row, $repository->job_transactions( (int) ( $row['job_id'] ?? 0 ) ) )
			);
			$created = ( new BundleProposalService( new BundleProposalRepository( $wpdb ), $repository ) )->create_pending_proposal(
				$opportunity_id,
				$product_ids,
				OpportunityPromoter::proposed_name( $product_ids ),
				OpportunityPromoter::resolve_discount_type(),
				OpportunityPromoter::default_discount_value(),
				$profit > 0.0 ? $profit : null,
				null
			);
			if ( $created !== null ) {
				$flash = 'created';
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => BundleProposalsPage::SLUG,
					'flash' => $flash,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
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
		if ( $notice === '' ) {
			$notice = $this->row_action_notice();
		}

		$table->prepare_items();

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MBA: Opportunities', 'marketbasketanalysis' ) . '</h1>';
		// One short line. What a figure means, and why a row has none, is
		// said once: in the notice below, or in the row's Details.
		echo '<p>' . esc_html__( 'What your customers buy together, ranked by estimated profit per month.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_OPPORTUNITIES, __( 'Reading your opportunities', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		// At most ONE notice above the list. The result of an action the
		// merchant just took comes first; otherwise the one thing about
		// the list that most needs saying (Admin\OpportunityNotice).
		if ( $notice !== '' ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html( $notice )
			);
		} else {
			OpportunityNotice::render(
				OpportunityNotice::pick(
					( new JobRepository( $wpdb ) )->latest_run_failed(),
					$repository->summary(),
					OpportunitiesListTable::profit_is_preview_only()
				),
				admin_url( 'admin.php?page=' . JobsPage::SLUG )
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
				$count = count( $ids );
				$repository->bulk_set_dismissed( $repository->with_other_directions( $ids ), true );
				return sprintf(
					/* translators: %d: number of opportunities dismissed */
					_n(
						'%d opportunity hidden.',
						'%d opportunities hidden.',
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
