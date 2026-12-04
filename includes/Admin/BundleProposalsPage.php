<?php
/**
 * Admin page: Bundle Proposals review surface.
 *
 * A mining run seeds a pending bundle proposal for every promoted bundle
 * opportunity; this page lets the merchant approve (promote the source
 * opportunity to a bundle and enable it), reject, or enable a drafted
 * proposal. Proposals are grouped by pipeline status (pending, approved,
 * draft, enabled, rejected) and every proposal carries an inline audit
 * trail (who, when, from -> to, note) so the state machine is fully
 * transparent.
 *
 * The state machine + the same-operation audit logging live in
 * Service\Mining\BundleProposalService; this page is the thin
 * menu / action / render layer over it. Every action is behind the
 * manage_woocommerce capability + a nonce, matching the rest of the MBA
 * admin (see AgentApprovalQueuePage).
 *
 * WooCommerce port of
 * packages/bigcommerce/app/routes/app.bundle-proposals.tsx.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Repository\BundleProposalRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;
use MarketBasketAnalysis\WooCommerce\Service\Mining\BundleCopyGenerator;
use MarketBasketAnalysis\WooCommerce\Service\Mining\BundleCouponManager;
use MarketBasketAnalysis\WooCommerce\Service\Mining\BundleProposalService;

defined( 'ABSPATH' ) || exit;

final class BundleProposalsPage {

	public const SLUG         = 'mbawoo-bundle-proposals';
	public const NONCE_ACTION = 'mbawoo_bundle_proposal_action';

	/** admin-post action that persists the merchant's EDITED bundle name. */
	public const ACTION_RENAME = 'mbawoo_bundle_proposal_rename';

	/** Nonce action for the rename form; kept distinct from the decision nonce. */
	private const NONCE_RENAME = 'mbawoo_bundle_proposal_rename_nonce';

	/**
	 * admin-ajax action backing the in-page "Draft AI copy" button: it
	 * returns default-filled, EDITABLE {name, description} for a proposal's
	 * products (AI via the merchant's BYO key, templated fallback) WITHOUT
	 * mutating the proposal, so the card drops the copy into the editable
	 * form before the merchant saves the name. Mirrors the BC route's
	 * propose-copy intent (read-only copy generation, split from the rename).
	 */
	public const AJAX_PROPOSE_COPY = 'mbawoo_bundle_proposal_propose_copy';

	/** Nonce action for the read-only propose-copy AJAX surface. */
	private const NONCE_PROPOSE_COPY = 'mbawoo_bundle_proposal_propose_copy_nonce';

	/** Script handle for the in-page draft-copy helper, enqueued on this page only. */
	private const SCRIPT_HANDLE = 'mbawoo-bundle-proposals-copy';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 64 );
		add_action( 'admin_post_mbawoo_bundle_proposal_decision', array( $this, 'handle_decision' ) );
		add_action( 'admin_post_' . self::ACTION_RENAME, array( $this, 'handle_rename' ) );

		// In-page copy drafting: a logged-in admin generates editable copy
		// for a proposal over admin-ajax. No nopriv handler (admins only); the
		// handler re-checks capability + its own nonce inside.
		add_action( 'wp_ajax_' . self::AJAX_PROPOSE_COPY, array( $this, 'ajax_propose_copy' ) );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function register_menu(): void {
		// The Bundles row of the five-entry menu; ordering is handled
		// centrally by AdminMenu::relocate_mbawoo_submenu() at priority 9999.
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Bundles', 'marketbasketanalysis' ),
			__( 'MBA: Bundles', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/** Construct the service against the live wpdb + repositories. */
	private function service(): BundleProposalService {
		global $wpdb;
		return new BundleProposalService(
			new BundleProposalRepository( $wpdb ),
			new OpportunityRepository( $wpdb )
		);
	}

	/** The bundle discount coupon manager, bound to the live wpdb. */
	private function coupons(): BundleCouponManager {
		global $wpdb;
		return new BundleCouponManager( $wpdb );
	}

	/**
	 * Create / update the auto-applied bundle discount coupon for a proposal
	 * that just reached the enabled state. Best-effort: a coupon-write problem
	 * never changes the merchant's enable flash (the proposal is still enabled).
	 */
	private function sync_coupon( int $proposal_id ): void {
		global $wpdb;
		$proposal = ( new BundleProposalRepository( $wpdb ) )->find( $proposal_id );
		if ( $proposal !== null ) {
			$this->coupons()->sync_enabled( $proposal );
		}
	}

	/**
	 * Delete a proposal's bundle discount coupon and stop it auto-applying.
	 * Used when a proposal is disabled or rejected. Best-effort.
	 */
	private function teardown_coupon( int $proposal_id ): void {
		global $wpdb;
		$proposal = ( new BundleProposalRepository( $wpdb ) )->find( $proposal_id );
		if ( $proposal !== null ) {
			$this->coupons()->disable( $proposal );
		}
	}

	/**
	 * Handle an approve / reject / enable decision. Nonce + capability gated;
	 * redirects back to the page with a flash query arg the render reads.
	 */
	public function handle_decision(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage bundle proposals.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE_ACTION );

		$proposal_id = isset( $_POST['proposal_id'] ) ? (int) $_POST['proposal_id'] : 0;
		$intent      = isset( $_POST['intent'] ) ? sanitize_key( (string) wp_unslash( $_POST['intent'] ) ) : '';
		$actor       = (string) get_current_user_id();

		$flash = 'unknown';
		if ( $proposal_id > 0 ) {
			$service = $this->service();
			if ( $intent === 'approve' ) {
				$result = $service->approve( $proposal_id, $actor );
				$flash  = $this->approve_flash( $result );
				// Reaching enabled wires the real discount: an auto-applied,
				// component-restricted coupon behind the FBT widget.
				if ( ( $result['status'] ?? '' ) === BundleProposalService::STATUS_ENABLED ) {
					$this->sync_coupon( $proposal_id );
				}
			} elseif ( $intent === 'enable' ) {
				$result = $service->enable( $proposal_id, $actor );
				$flash  = $result['ok'] ? 'enabled' : 'enable_failed';
				if ( $result['ok'] ) {
					$this->sync_coupon( $proposal_id );
				}
			} elseif ( $intent === 'disable' ) {
				$result = $service->disable( $proposal_id, $actor );
				// Tear the coupon down whether or not the status move landed, so
				// a re-clicked disable still clears a lingering coupon.
				$this->teardown_coupon( $proposal_id );
				$flash = $result['ok'] ? 'disabled' : 'disable_failed';
			} elseif ( $intent === 'reject' ) {
				$result = $service->reject( $proposal_id, $actor );
				$this->teardown_coupon( $proposal_id );
				$flash = $result['ok'] ? 'rejected' : 'reject_failed';
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => self::SLUG,
					'flash' => $flash,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Persist the merchant's EDITED bundle name AND description onto a
	 * still-open proposal (B7). Nonce + capability gated; redirects back to the
	 * page with a flash arg. Only a non-terminal (not enabled / not rejected)
	 * proposal can be edited, so a forged request against a finalized proposal
	 * is a no-op flash, not a silent edit. The saved description is the copy
	 * that goes live with the bundle, not a throwaway preview. Mirrors the BC
	 * bundle-proposals "rename" / onboarding "save-bundle-copy" persistence
	 * (proposedName + proposedDescription).
	 */
	public function handle_rename(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage bundle proposals.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE_RENAME );

		$proposal_id = isset( $_POST['proposal_id'] ) ? (int) $_POST['proposal_id'] : 0;
		$name        = isset( $_POST['proposed_name'] )
			? sanitize_text_field( (string) wp_unslash( $_POST['proposed_name'] ) )
			: '';
		// The description is multi-line free text; keep newlines (textarea) but
		// strip tags / slashes. A blank description clears the column (B7).
		$description = isset( $_POST['proposed_description'] )
			? sanitize_textarea_field( (string) wp_unslash( $_POST['proposed_description'] ) )
			: '';

		$flash = 'rename_failed';
		if ( $proposal_id > 0 && $name !== '' ) {
			global $wpdb;
			$repo  = new BundleProposalRepository( $wpdb );
			$saved = $repo->update_copy(
				$proposal_id,
				$name,
				$description === '' ? null : $description,
				array( BundleProposalService::STATUS_ENABLED, BundleProposalService::STATUS_REJECTED )
			);
			$flash = $saved ? 'renamed' : 'rename_blocked';
		} elseif ( $name === '' ) {
			$flash = 'rename_empty';
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => self::SLUG,
					'flash' => $flash,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Read-only AJAX: generate default-filled, EDITABLE copy for a proposal
	 * from its products and return it as JSON, WITHOUT mutating the proposal.
	 * The page JS drops {name, description} into the editable form; saving the
	 * chosen name happens via the separate rename admin-post. AI via the
	 * merchant's BYO key, templated fallback otherwise, so the form is never
	 * empty. Mirrors the BC propose-copy intent.
	 */
	public function ajax_propose_copy(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		check_ajax_referer( self::NONCE_PROPOSE_COPY, 'nonce' );

		$proposal_id = isset( $_POST['proposal_id'] ) ? (int) $_POST['proposal_id'] : 0;
		if ( $proposal_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Missing proposal id.', 'marketbasketanalysis' ) ), 400 );
		}

		global $wpdb;
		$repo     = new BundleProposalRepository( $wpdb );
		$proposal = $repo->find( $proposal_id );
		if ( $proposal === null ) {
			wp_send_json_error( array( 'message' => __( 'This proposal no longer exists.', 'marketbasketanalysis' ) ), 404 );
		}

		$product_ids = $this->parse_product_ids( (string) $proposal['product_ids'] );
		$titles      = BundleCopyGenerator::resolve_titles( $product_ids );
		if ( $titles === array() ) {
			wp_send_json_error( array( 'message' => __( 'Could not resolve this bundle\'s products.', 'marketbasketanalysis' ) ), 200 );
		}

		$generator = new BundleCopyGenerator();
		$source    = 'ai';
		$copy      = $generator->generate( $titles );
		if ( $copy === null ) {
			$copy   = $generator->templated( $titles );
			$source = 'template';
		}
		if ( $copy === null ) {
			wp_send_json_error( array( 'message' => __( 'Could not generate copy for this bundle.', 'marketbasketanalysis' ) ), 200 );
		}

		wp_send_json_success(
			array(
				'name'        => $copy['name'],
				'description' => $copy['description'],
				'source'      => $source,
			)
		);
	}

	/**
	 * Enqueue the in-page draft-copy helper, on this page only. It is a tiny
	 * dependency-free script (no jQuery) shipped as committed source under
	 * assets/ (no build step, no CDN, WP.org compliant). It POSTs the
	 * propose-copy AJAX action and fills the matching card's name +
	 * description inputs from the JSON response.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id   = $screen !== null ? (string) $screen->id : '';
		$on_our_page = strpos( $hook_suffix, self::SLUG ) !== false
			|| strpos( $screen_id, self::SLUG ) !== false;
		if ( ! $on_our_page ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'assets/js/bundle-proposal-copy.js', MBAWOO_PLUGIN_FILE ),
			array(),
			MBAWOO_VERSION,
			true
		);
		wp_localize_script(
			self::SCRIPT_HANDLE,
			'mbawooBundleProposalCopy',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::AJAX_PROPOSE_COPY,
				'nonce'   => wp_create_nonce( self::NONCE_PROPOSE_COPY ),
				'i18n'    => array(
					'drafting'   => __( 'Drafting...', 'marketbasketanalysis' ),
					'draft'      => __( 'Draft AI copy', 'marketbasketanalysis' ),
					'regenerate' => __( 'Regenerate copy', 'marketbasketanalysis' ),
					'failed'     => __( 'Could not draft copy. Try again.', 'marketbasketanalysis' ),
					'templated'  => __( 'Templated copy. Add your AI key in Settings for tailored copy.', 'marketbasketanalysis' ),
				),
			)
		);
	}

	/**
	 * Decode the stored JSON int[] of product ids into a clean positive-int
	 * list. Shared by the copy generator + the chip renderer so both see the
	 * same products.
	 *
	 * @return int[]
	 */
	private function parse_product_ids( string $json ): array {
		$decoded = json_decode( $json, true );
		$ids     = is_array( $decoded ) ? $decoded : array();
		$clean   = array();
		foreach ( $ids as $id ) {
			$int = (int) $id;
			if ( $int > 0 ) {
				$clean[ $int ] = $int;
			}
		}
		return array_values( $clean );
	}

	/**
	 * Map an approve result to a flash key.
	 *
	 * @param array{ok:bool, status?:string, error?:string} $result
	 */
	private function approve_flash( array $result ): string {
		if ( $result['ok'] ) {
			return ( $result['status'] ?? '' ) === BundleProposalService::STATUS_ENABLED ? 'enabled' : 'drafted';
		}
		if ( ( $result['error'] ?? '' ) === 'already_rejected' ) {
			return 'already_rejected';
		}
		if ( ( $result['error'] ?? '' ) === 'not_found' ) {
			return 'not_found';
		}
		return 'approve_failed';
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'marketbasketanalysis' ) );
		}

		global $wpdb;
		$repo      = new BundleProposalRepository( $wpdb );
		$proposals = $repo->list_recent( 200 );

		$proposal_ids = array();
		foreach ( $proposals as $proposal ) {
			$proposal_ids[] = (int) $proposal['id'];
		}
		$audits = $repo->audits_for( $proposal_ids );

		// Group by status in pipeline order.
		$grouped = array();
		foreach ( BundleProposalService::STATUS_ORDER as $status ) {
			$grouped[ $status ] = array();
		}
		foreach ( $proposals as $proposal ) {
			$status               = BundleProposalService::resolve_status( (string) $proposal['status'] );
			$grouped[ $status ][] = $proposal;
		}

		$action_url = admin_url( 'admin-post.php' );

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MBA: Bundles', 'marketbasketanalysis' ) . '</h1>';

		echo '<p>' . esc_html__( 'Bundles come from your opportunities: each mining run proposes some, and Create bundle on the Opportunities screen adds more. Approve one to make it a live bundle on your storefront with its discount, or reject it. An enabled bundle discounts the cart automatically once a shopper adds every bundle item, with no coupon code to enter. The discount shows as its own line in the cart and combines with a coupon the shopper enters, except a coupon you marked Individual use only: that coupon applies alone. Disable a bundle to remove its discount. Every change is recorded in the audit trail on each card.', 'marketbasketanalysis' ) . '</p>';

		$this->render_flash();

		if ( $proposals === array() ) {
			echo '<div class="notice notice-info inline" style="margin:1em 0;padding:1em;"><p>';
			echo esc_html__( 'No bundles yet. Open Opportunities and choose Create bundle on a row; it shows up here for review.', 'marketbasketanalysis' );
			printf(
				' <a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . OpportunitiesPage::SLUG ) ),
				esc_html__( 'Go to Opportunities', 'marketbasketanalysis' )
			);
			echo '</p></div>';
			echo '</div>';
			return;
		}

		foreach ( BundleProposalService::STATUS_ORDER as $status ) {
			$list = $grouped[ $status ] ?? array();
			if ( count( $list ) === 0 ) {
				continue;
			}
			echo '<section style="margin:1.5em 0;">';
			echo '<h2 style="display:flex;align-items:center;gap:0.5em;font-size:1.1em;">';
			echo wp_kses( $this->status_badge( $status ), Kses::allowed() );
			echo '<span style="color:#646970;font-weight:500;">(' . esc_html( (string) count( $list ) ) . ')</span>';
			echo '</h2>';
			foreach ( $list as $proposal ) {
				$proposal_audits = $audits[ (int) $proposal['id'] ] ?? array();
				$this->render_card( $proposal, $proposal_audits, $action_url );
			}
			echo '</section>';
		}

		echo '</div>';
	}

	/** Render the post-action flash notice if a flash query arg is present. */
	private function render_flash(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flash display; no state change.
		$flash = isset( $_GET['flash'] ) ? sanitize_key( (string) wp_unslash( $_GET['flash'] ) ) : '';
		if ( $flash === '' ) {
			return;
		}
		$messages = array(
			'created'          => array( 'success', __( 'Bundle created. Approve it below to put it live with its discount.', 'marketbasketanalysis' ) ),
			'create_failed'    => array( 'warning', __( 'Could not create a bundle from that opportunity. Try again from the Opportunities screen.', 'marketbasketanalysis' ) ),
			'enabled'          => array( 'success', __( 'Bundle enabled. It is live on your storefront recommendation surfaces, and its discount auto-applies at the cart once every bundle item is added, so shoppers see the price drop without a code.', 'marketbasketanalysis' ) ),
			'drafted'          => array( 'success', __( 'Bundle approved and saved as a draft.', 'marketbasketanalysis' ) ),
			'disabled'         => array( 'info', __( 'Bundle disabled. Its discount coupon is removed and no longer auto-applies. Re-enable it any time.', 'marketbasketanalysis' ) ),
			'disable_failed'   => array( 'warning', __( 'Could not disable this bundle.', 'marketbasketanalysis' ) ),
			'rejected'         => array( 'info', __( 'Proposal rejected.', 'marketbasketanalysis' ) ),
			'renamed'          => array( 'success', __( 'Bundle copy saved. The approve path uses your edited name and description.', 'marketbasketanalysis' ) ),
			'rename_blocked'   => array( 'warning', __( 'This proposal can no longer be edited.', 'marketbasketanalysis' ) ),
			'rename_empty'     => array( 'warning', __( 'Enter a bundle name.', 'marketbasketanalysis' ) ),
			'rename_failed'    => array( 'warning', __( 'Could not save the bundle copy. Try again.', 'marketbasketanalysis' ) ),
			'already_rejected' => array( 'warning', __( 'This proposal was already rejected and cannot be approved.', 'marketbasketanalysis' ) ),
			'not_found'        => array( 'warning', __( 'This proposal no longer exists.', 'marketbasketanalysis' ) ),
			'approve_failed'   => array( 'warning', __( 'Could not approve this proposal. Try again.', 'marketbasketanalysis' ) ),
			'enable_failed'    => array( 'warning', __( 'Could not enable this proposal.', 'marketbasketanalysis' ) ),
			'reject_failed'    => array( 'warning', __( 'Could not reject this proposal.', 'marketbasketanalysis' ) ),
		);
		if ( ! isset( $messages[ $flash ] ) ) {
			return;
		}
		list( $kind, $message ) = $messages[ $flash ];
		printf(
			'<div class="notice notice-%s inline" style="margin:1em 0;"><p>%s</p></div>',
			esc_attr( $kind ),
			esc_html( $message )
		);
	}

	/**
	 * Render one proposal card: name, SKU, product chips, discount, estimated
	 * lifts, the available state-machine actions, and the inline audit trail.
	 *
	 * @param array<string, mixed>                                                                                       $proposal
	 * @param array<int, array{id:int, from_status:string, to_status:string, actor:string, note:string, at:string}>      $audits
	 */
	private function render_card( array $proposal, array $audits, string $action_url ): void {
		$status        = BundleProposalService::resolve_status( (string) $proposal['status'] );
		$proposal_id   = (int) $proposal['id'];
		$discount_type = (string) $proposal['discount_type'];
		$discount_val  = (float) $proposal['discount_value'];

		echo '<div class="card" style="max-width:none;margin:0 0 0.75em;padding:1em 1.25em;">';

		echo '<div style="display:flex;justify-content:space-between;gap:1em;flex-wrap:wrap;align-items:flex-start;">';

		// Left: name (editable while open), SKU, products, discount.
		echo '<div style="min-width:0;">';

		// A non-terminal proposal can have its copy edited; an enabled /
		// rejected one is read-only. The editable form lets the merchant draft
		// AI copy (which default-fills the name + a description preview), edit,
		// regenerate, and save the name onto the proposal, so the approve path
		// uses the merchant's chosen name. Mirrors the BC EditableBundleCopy.
		$editable = $status !== BundleProposalService::STATUS_ENABLED
			&& $status !== BundleProposalService::STATUS_REJECTED;
		if ( $editable ) {
			$this->render_editable_copy(
				$proposal_id,
				(string) $proposal['proposed_name'],
				$proposal['proposed_description'] === null ? '' : (string) $proposal['proposed_description'],
				$action_url
			);
		} else {
			echo '<div style="font-weight:600;font-size:1.05em;margin-bottom:4px;">' . esc_html( (string) $proposal['proposed_name'] ) . '</div>';
			if ( $proposal['proposed_description'] !== null && (string) $proposal['proposed_description'] !== '' ) {
				echo '<div style="font-size:0.9em;color:#3c434a;margin-bottom:6px;max-width:480px;line-height:1.5;">' . esc_html( (string) $proposal['proposed_description'] ) . '</div>';
			}
		}
		if ( $proposal['proposed_sku'] !== null && (string) $proposal['proposed_sku'] !== '' ) {
			echo '<div style="font-size:0.85em;color:#646970;margin-bottom:4px;">'
				. esc_html( sprintf( /* translators: %s: bundle SKU */ __( 'SKU %s', 'marketbasketanalysis' ), (string) $proposal['proposed_sku'] ) )
				. '</div>';
		}
		echo '<div style=\"margin-bottom:6px;\">' . wp_kses( $this->render_product_chips( (string) $proposal['product_ids'] ), Kses::allowed() ) . '</div>';
		echo '<div style="font-size:0.85em;color:#3c434a;">' . esc_html__( 'Discount:', 'marketbasketanalysis' ) . ' <strong>' . esc_html( $this->discount_label( $discount_type, $discount_val ) ) . '</strong></div>';
		echo '</div>';

		// Right: estimated lifts.
		echo '<div style="text-align:right;white-space:nowrap;">';
		echo '<div style="font-size:0.8em;color:#646970;font-weight:500;">' . esc_html__( 'Est. profit per month', 'marketbasketanalysis' ) . '</div>';
		$profit = $proposal['est_profit_lift'];
		if ( $profit === null ) {
			echo '<div style="font-size:1.25em;font-weight:700;color:#8a8f94;">' . esc_html__( 'no price data', 'marketbasketanalysis' ) . '</div>';
		} else {
			echo '<div style="font-size:1.25em;font-weight:700;color:#0a6c2c;">' . esc_html( $this->money( (float) $profit ) ) . '</div>';
		}
		$revenue = $proposal['est_revenue_lift'];
		if ( $revenue !== null ) {
			echo '<div style="font-size:0.8em;color:#646970;">'
				. esc_html( sprintf( /* translators: %s: estimated revenue lift */ __( '%s revenue', 'marketbasketanalysis' ), $this->money( (float) $revenue ) ) )
				. '</div>';
		}
		echo '</div>';

		echo '</div>'; // header row

		// Actions.
		echo '<div style="display:flex;gap:0.5em;flex-wrap:wrap;margin-top:0.85em;align-items:center;">';
		if ( $status === BundleProposalService::STATUS_PENDING || $status === BundleProposalService::STATUS_APPROVED ) {
			$this->render_decision_form( $proposal_id, 'approve', $action_url, __( 'Approve and enable', 'marketbasketanalysis' ), 'button button-primary' );
		}
		if ( $status === BundleProposalService::STATUS_DRAFT ) {
			$this->render_decision_form( $proposal_id, 'enable', $action_url, __( 'Enable bundle', 'marketbasketanalysis' ), 'button button-primary' );
		}
		if ( $status === BundleProposalService::STATUS_ENABLED ) {
			// Un-enable a live bundle: drops it back to draft and tears down its
			// auto-applied discount coupon.
			$this->render_decision_form( $proposal_id, 'disable', $action_url, __( 'Disable bundle', 'marketbasketanalysis' ), 'button' );
		}
		if ( $status !== BundleProposalService::STATUS_ENABLED && $status !== BundleProposalService::STATUS_REJECTED ) {
			$this->render_decision_form( $proposal_id, 'reject', $action_url, __( 'Reject', 'marketbasketanalysis' ), 'button' );
		}
		echo '</div>';

		// Inline audit trail.
		$this->render_audit( $audits );

		echo '</div>'; // card
	}

	/**
	 * Render the editable bundle-copy form for a still-open proposal: an
	 * editable name input bound to proposed_name, an editable description bound
	 * to proposed_description, a "Draft AI copy" button (filled in place by
	 * assets/js/bundle-proposal-copy.js without leaving the page), and a "Save
	 * copy" submit that persists the chosen name AND description via the rename
	 * admin-post (B7), so the copy that goes live with the bundle is the one
	 * the merchant chose.
	 *
	 * The data-* hooks (the wrapper's proposal id, the name input, the
	 * description box, the draft button, the source note) are the contract the
	 * script reads + writes against. Server-rendered with the name +
	 * description already filled, so a no-JS browser can still type copy and
	 * Save it; the AI draft is the JS-enhanced layer on top. Mirrors the BC
	 * EditableBundleCopy component (draft / regenerate / edit / save), expressed
	 * in WP-admin idioms (an admin-post form + an AJAX helper).
	 */
	private function render_editable_copy( int $proposal_id, string $proposed_name, string $proposed_description, string $action_url ): void {
		echo '<div class="mbawoo-bundle-copy" data-proposal-id="' . esc_attr( (string) $proposal_id ) . '" style="display:flex;flex-direction:column;gap:0.4em;margin-bottom:6px;">';

		// Name + description both persist via a real admin-post form (works
		// without JS); the AI draft button fills them in place.
		echo '<form method="post" action="' . esc_url( $action_url ) . '" style="display:flex;flex-direction:column;gap:0.4em;margin:0;">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_RENAME ) . '">';
		echo '<input type="hidden" name="proposal_id" value="' . esc_attr( (string) $proposal_id ) . '">';
		wp_nonce_field( self::NONCE_RENAME );

		echo '<label style="display:flex;flex-direction:column;gap:0.25em;">';
		echo '<span style="font-size:0.72em;font-weight:700;color:#646970;text-transform:uppercase;letter-spacing:0.03em;">' . esc_html__( 'Bundle name', 'marketbasketanalysis' ) . '</span>';
		printf(
			'<input type="text" class="mbawoo-bundle-copy-name" name="proposed_name" value="%s" maxlength="120" style="width:100%%;max-width:420px;padding:0.4em 0.55em;" />',
			esc_attr( $proposed_name )
		);
		echo '</label>';

		// Description: a real, persisted field (B7). Shown when there is saved
		// copy; otherwise it stays hidden until a draft (or the merchant)
		// fills it, the script reveals it. The saved value goes live with the
		// bundle, so this is the copy a shopper sees, not a throwaway preview.
		$desc_hidden = $proposed_description === '' ? ' hidden' : '';
		echo '<label class="mbawoo-bundle-copy-desc-wrap"' . esc_attr( $desc_hidden ) . ' style="display:flex;flex-direction:column;gap:0.25em;">';
		echo '<span style="font-size:0.72em;font-weight:700;color:#646970;text-transform:uppercase;letter-spacing:0.03em;">' . esc_html__( 'Bundle description', 'marketbasketanalysis' ) . '</span>';
		printf(
			'<textarea class="mbawoo-bundle-copy-desc" name="proposed_description" rows="3" maxlength="2000" style="width:100%%;max-width:420px;resize:vertical;">%s</textarea>',
			esc_textarea( $proposed_description )
		);
		echo '</label>';

		echo '<div style="display:flex;gap:0.5em;align-items:center;flex-wrap:wrap;">';
		printf(
			'<button type="button" class="button mbawoo-bundle-copy-draft" data-draft-label="%1$s" data-regenerate-label="%2$s">%1$s</button>',
			esc_attr__( 'Draft AI copy', 'marketbasketanalysis' ),
			esc_attr__( 'Regenerate copy', 'marketbasketanalysis' )
		);
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Save copy', 'marketbasketanalysis' ) . '</button>';
		echo '<span class="mbawoo-bundle-copy-note" style="font-size:0.78em;color:#646970;"></span>';
		echo '</div>';

		echo '</form>';
		echo '</div>';
	}

	/**
	 * @param array<int, array{id:int, from_status:string, to_status:string, actor:string, note:string, at:string}> $audits
	 */
	private function render_audit( array $audits ): void {
		echo '<details style="margin-top:0.75em;">';
		echo '<summary style="cursor:pointer;color:#2271b1;font-weight:600;font-size:0.85em;">'
			. esc_html(
				sprintf(
					/* translators: %d: number of audit entries */
					_n( 'History (%d entry)', 'History (%d entries)', count( $audits ), 'marketbasketanalysis' ),
					count( $audits )
				)
			)
			. '</summary>';
		if ( $audits === array() ) {
			echo '<p style="color:#8a8f94;font-size:0.85em;margin:0.5em 0 0;">' . esc_html__( 'No history recorded yet.', 'marketbasketanalysis' ) . '</p>';
		} else {
			echo '<ol style="list-style:none;margin:0.5em 0 0;padding:0.5em 0.75em;background:#f6f7f7;border:1px solid #e2e4e7;border-radius:4px;font-size:0.85em;">';
			foreach ( $audits as $entry ) {
				echo '<li style="display:flex;justify-content:space-between;gap:0.75em;padding:0.3em 0;border-bottom:1px solid #ececf2;">';
				echo '<span style="color:#3c434a;"><strong>' . esc_html( $this->transition_label( (string) $entry['from_status'], (string) $entry['to_status'] ) ) . '</strong>';
				if ( (string) $entry['note'] !== '' ) {
					echo ' <span style="color:#646970;">' . esc_html( (string) $entry['note'] ) . '</span>';
				}
				echo '</span>';
				echo '<span style="color:#8a8f94;white-space:nowrap;">' . esc_html( $this->actor_label( (string) $entry['actor'] ) . ' ' . (string) $entry['at'] ) . '</span>';
				echo '</li>';
			}
			echo '</ol>';
		}
		echo '</details>';
	}

	private function render_decision_form( int $proposal_id, string $intent, string $action_url, string $label, string $css_class ): void {
		echo '<form method="post" action="' . esc_url( $action_url ) . '" style="display:inline;margin:0;">';
		echo '<input type="hidden" name="action" value="mbawoo_bundle_proposal_decision">';
		echo '<input type="hidden" name="proposal_id" value="' . esc_attr( (string) $proposal_id ) . '">';
		echo '<input type="hidden" name="intent" value="' . esc_attr( $intent ) . '">';
		wp_nonce_field( self::NONCE_ACTION );
		echo '<button type="submit" class="' . esc_attr( $css_class ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Render the bundle product chips from the stored JSON int[]. Resolves
	 * each id to its WC product title (with SKU) when the product still
	 * exists, falling back to a bare "#<id>" chip otherwise.
	 */
	private function render_product_chips( string $product_ids_json ): string {
		$decoded = json_decode( $product_ids_json, true );
		$ids     = is_array( $decoded ) ? $decoded : array();
		$clean   = array();
		foreach ( $ids as $id ) {
			$int = (int) $id;
			if ( $int > 0 ) {
				$clean[ $int ] = $int;
			}
		}
		if ( $clean === array() ) {
			return '<span style="color:#8a8f94;font-size:0.85em;">' . esc_html__( 'no products resolved', 'marketbasketanalysis' ) . '</span>';
		}
		$chips = array();
		foreach ( $clean as $id ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
			if ( $product instanceof \WC_Product ) {
				$title = trim( (string) $product->get_name() );
				$sku   = trim( (string) $product->get_sku() );
				if ( $title === '' ) {
					$title = $sku !== '' ? $sku : '#' . $id;
				} elseif ( $sku !== '' ) {
					$title .= ' (' . $sku . ')';
				}
				$chips[] = '<span style="display:inline-block;padding:2px 6px;margin:0 4px 4px 0;background:#e0eaff;color:#2c3e9e;border-radius:3px;font-size:0.78em;font-weight:500;">' . esc_html( $title ) . '</span>';
			} else {
				$chips[] = '<span style="display:inline-block;padding:2px 6px;margin:0 4px 4px 0;border:1px solid #c3c4c7;border-radius:3px;font-size:0.78em;color:#646970;">' . esc_html( '#' . $id ) . '</span>';
			}
		}
		return implode( '', $chips );
	}

	/** "$10.00 off" for fixed, "10% off" for percent. */
	private function discount_label( string $type, float $value ): string {
		if ( $type === BundleProposalService::DISCOUNT_FIXED ) {
			return sprintf( /* translators: %s: fixed discount amount */ __( '%s off', 'marketbasketanalysis' ), $this->money( $value ) );
		}
		// Trim a trailing .0000 for whole-number percents.
		$pct = rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
		return sprintf( /* translators: %s: percent discount */ __( '%s%% off', 'marketbasketanalysis' ), $pct );
	}

	/** Format a money amount using the store currency when available. */
	private function money( float $amount ): string {
		if ( function_exists( 'wc_price' ) ) {
			return wp_strip_all_tags( wc_price( $amount ) );
		}
		return number_format( $amount, 2 );
	}

	/** "Created (pending)" for the initial row, "pending to approved" otherwise. */
	private function transition_label( string $from, string $to ): string {
		if ( $from === '' ) {
			return sprintf( /* translators: %s: status entered */ __( 'Created (%s)', 'marketbasketanalysis' ), $to );
		}
		return sprintf( /* translators: 1: prior status, 2: new status */ __( '%1$s to %2$s', 'marketbasketanalysis' ), $from, $to );
	}

	/** A numeric WP user id becomes that user's display name; "system" stays. */
	private function actor_label( string $actor ): string {
		if ( $actor === '' || $actor === 'system' ) {
			return __( 'system', 'marketbasketanalysis' );
		}
		if ( ctype_digit( $actor ) ) {
			$user = get_userdata( (int) $actor );
			if ( $user instanceof \WP_User && (string) $user->display_name !== '' ) {
				return (string) $user->display_name;
			}
		}
		return $actor;
	}

	/** A coloured pill for a pipeline status. */
	private function status_badge( string $status ): string {
		$colors          = array(
			BundleProposalService::STATUS_PENDING  => array( '#fff3d1', '#7a5b00' ),
			BundleProposalService::STATUS_APPROVED => array( '#e0eaff', '#2c3e9e' ),
			BundleProposalService::STATUS_DRAFT    => array( '#eef0f6', '#3c434a' ),
			BundleProposalService::STATUS_ENABLED  => array( '#e3f0e6', '#0a6c2c' ),
			BundleProposalService::STATUS_REJECTED => array( '#fbe4e4', '#a31515' ),
		);
		list( $bg, $fg ) = $colors[ $status ] ?? array( '#eef0f6', '#3c434a' );
		return sprintf(
			'<span style="display:inline-block;padding:2px 10px;border-radius:999px;background:%1$s;color:%2$s;font-size:0.85em;font-weight:600;">%3$s</span>',
			esc_attr( $bg ),
			esc_attr( $fg ),
			esc_html( $this->status_label( $status ) )
		);
	}

	/** Human label per pipeline status, present tense, no em-dashes. */
	private function status_label( string $status ): string {
		switch ( $status ) {
			case BundleProposalService::STATUS_PENDING:
				return __( 'Pending review', 'marketbasketanalysis' );
			case BundleProposalService::STATUS_APPROVED:
				return __( 'Approved', 'marketbasketanalysis' );
			case BundleProposalService::STATUS_DRAFT:
				return __( 'Draft', 'marketbasketanalysis' );
			case BundleProposalService::STATUS_ENABLED:
				return __( 'Enabled', 'marketbasketanalysis' );
			case BundleProposalService::STATUS_REJECTED:
				return __( 'Rejected', 'marketbasketanalysis' );
			default:
				return $status;
		}
	}
}
