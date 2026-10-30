<?php
/**
 * Admin page: Notion connector status + Connect button.
 *
 * Renders three sections:
 *   1. Settings form: client_id / client_secret / parent_page_id
 *   2. Connect button: builds the api.notion.com/v1/oauth/authorize URL
 *      via NotionOAuth::build_auth_url and redirects
 *   3. Status: workspace name + the four created page ids
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Rest\ConnectorIntegrationController;
use MarketBasketAnalysis\WooCommerce\Service\Integrations\ConnectionRepository;
use MarketBasketAnalysis\WooCommerce\Service\Integrations\Notion\NotionDelivery;
use MarketBasketAnalysis\WooCommerce\Service\Integrations\Notion\NotionOAuth;

defined( 'ABSPATH' ) || exit;

final class NotionIntegrationPage {

	public const SLUG  = 'mbawoo-integrations-notion';
	public const NONCE = 'mbawoo_notion_admin';

	public const OPT_PARENT_PAGE_ID = 'mbawoo_reports_notion_parent_page_id';

	/**
	 * Whitelisted error codes that may appear in the `?error=` query
	 * arg. Anything not in this list is rendered as a generic
	 * "unknown error" message to prevent attacker-controlled copy
	 * from being displayed inside our admin notice.
	 */
	private static function error_message_for( string $code ): string {
		switch ( $code ) {
			case 'missing_client_id':
				return __( 'Notion client_id is not set. Save credentials before connecting.', 'marketbasketanalysis' );
			case 'oauth_failed':
				return __( 'Notion OAuth exchange failed. Please try connecting again.', 'marketbasketanalysis' );
			case 'access_denied':
				return __( 'Notion authorization was denied.', 'marketbasketanalysis' );
			case 'state_mismatch':
				return __( 'Notion OAuth state mismatch -- the connect flow was tampered with or expired. Please try again.', 'marketbasketanalysis' );
			case 'sync_failed':
				return __( 'Notion page sync failed. Check the WC > Status > Logs for details.', 'marketbasketanalysis' );
			case 'notion_not_configured':
				return __( 'Notion connector is not configured.', 'marketbasketanalysis' );
			default:
				return __( 'An error occurred while connecting to Notion.', 'marketbasketanalysis' );
		}
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 73 );
		add_action( 'admin_post_mbawoo_notion_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_mbawoo_notion_connect', array( $this, 'handle_connect' ) );
		add_action( 'admin_post_mbawoo_notion_disconnect', array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_mbawoo_notion_sync_now', array( $this, 'handle_sync_now' ) );
	}

	public function register_menu(): void {
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Notion', 'marketbasketanalysis' ),
			__( 'MBA: Notion', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function handle_save(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE );
		update_option( ConnectorIntegrationController::OPT_NOTION_CLIENT_ID, sanitize_text_field( wp_unslash( $_POST['notion_client_id'] ?? '' ) ) );
		update_option( ConnectorIntegrationController::OPT_NOTION_CLIENT_SECRET, sanitize_text_field( wp_unslash( $_POST['notion_client_secret'] ?? '' ) ) );
		update_option( self::OPT_PARENT_PAGE_ID, sanitize_text_field( wp_unslash( $_POST['notion_parent_page_id'] ?? '' ) ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&saved=1' ) );
		exit;
	}

	public function handle_connect(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE );
		$client_id = (string) get_option( ConnectorIntegrationController::OPT_NOTION_CLIENT_ID, '' );
		if ( $client_id === '' ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&error=missing_client_id' ) );
			exit;
		}
		$parent = (string) get_option( self::OPT_PARENT_PAGE_ID, '' );
		global $wpdb;
		$repo  = new ConnectionRepository( $wpdb );
		$oauth = new NotionOAuth( $repo );
		$url   = $oauth->build_auth_url( $client_id, ConnectorIntegrationController::notion_redirect_uri(), 0, $parent !== '' ? $parent : null );
		// External OAuth authorization redirect: wp_safe_redirect() would reject the provider host. The URL is built server-side from a fixed provider endpoint, not user input.
		wp_redirect( $url['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	public function handle_disconnect(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE );
		global $wpdb;
		( new ConnectionRepository( $wpdb ) )->delete( ConnectionRepository::PROVIDER_NOTION, 0 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&disconnected=1' ) );
		exit;
	}

	public function handle_sync_now(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE );
		global $wpdb;
		$repo     = new ConnectionRepository( $wpdb );
		$delivery = new NotionDelivery( $wpdb, $repo );
		$result   = $delivery->sync_pages( 0 );
		$flag     = $result['ok'] ? 'synced=1' : 'error=sync_failed';
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&' . $flag ) );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			return;
		}
		global $wpdb;
		$repo = new ConnectionRepository( $wpdb );
		$row  = $repo->find_by_provider_store( ConnectionRepository::PROVIDER_NOTION, 0 );

		$client_id     = (string) get_option( ConnectorIntegrationController::OPT_NOTION_CLIENT_ID, '' );
		$client_secret = (string) get_option( ConnectorIntegrationController::OPT_NOTION_CLIENT_SECRET, '' );
		$parent        = (string) get_option( self::OPT_PARENT_PAGE_ID, '' );
		$action_url    = admin_url( 'admin-post.php' );
		$redirect_uri  = ConnectorIntegrationController::notion_redirect_uri();

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MBA Notion connector', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'Mirror mined insights into a Notion database.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_INTEGRATIONS, __( 'About integrations', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		// Notion needs a parent page to create the MBA pages under; a
		// connection with no parent page set cannot sync, so we mark it
		// "needs config" until the parent page id is provided.
		IntegrationBranding::render_header(
			ConnectionRepository::PROVIDER_NOTION,
			$row !== null,
			$row !== null && $parent === '',
			__( 'Mirrors mined insights into a Notion database.', 'marketbasketanalysis' ),
			'mbawoo_notion_connect',
			self::NONCE
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'marketbasketanalysis' ) . '</p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
		if ( isset( $_GET['connected'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Notion connected.', 'marketbasketanalysis' ) . '</p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
		if ( isset( $_GET['disconnected'] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Notion disconnected.', 'marketbasketanalysis' ) . '</p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
		if ( isset( $_GET['synced'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Pages synced.', 'marketbasketanalysis' ) . '</p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
		if ( isset( $_GET['error'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
			$msg = self::error_message_for( sanitize_key( wp_unslash( $_GET['error'] ) ) );
			echo '<div class="notice notice-error"><p>' . esc_html( $msg ) . '</p></div>';
		}

		$nav_sections = array(
			array(
				'id'    => 'mbawoo-section-oauth',
				'label' => __( 'OAuth configuration', 'marketbasketanalysis' ),
			),
			array(
				'id'    => 'mbawoo-connection-status',
				'label' => __( 'Connection status', 'marketbasketanalysis' ),
			),
		);
		echo wp_kses( SectionNav::render( $nav_sections ), Kses::allowed() );

		echo '<h2 id="mbawoo-section-oauth" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">' . esc_html__( 'OAuth configuration', 'marketbasketanalysis' ) . '</h2>';
		echo '<p><strong>' . esc_html__( 'Redirect URI:', 'marketbasketanalysis' ) . '</strong> <code>' . esc_html( $redirect_uri ) . '</code></p>';

		echo '<form method="post" action="' . esc_url( $action_url ) . '">';
		echo '<input type="hidden" name="action" value="mbawoo_notion_save">';
		wp_nonce_field( self::NONCE );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th><label for="mbawoo-notion-client-id">' . esc_html__( 'Client ID', 'marketbasketanalysis' ) . '</label></th>';
		echo '<td><input type="text" id="mbawoo-notion-client-id" name="notion_client_id" class="regular-text" value="' . esc_attr( $client_id ) . '"></td></tr>';
		echo '<tr><th><label for="mbawoo-notion-client-secret">' . esc_html__( 'Client secret', 'marketbasketanalysis' ) . '</label></th>';
		echo '<td><input type="password" id="mbawoo-notion-client-secret" name="notion_client_secret" class="regular-text" value="' . esc_attr( $client_secret ) . '"></td></tr>';
		echo '<tr><th><label for="mbawoo-notion-parent-page-id">' . esc_html__( 'Parent page ID', 'marketbasketanalysis' ) . '</label></th>';
		echo '<td><input type="text" id="mbawoo-notion-parent-page-id" name="notion_parent_page_id" class="regular-text" value="' . esc_attr( $parent ) . '">';
		echo '<p class="description">' . esc_html__( 'The Notion page id under which the four MBA pages will be created.', 'marketbasketanalysis' ) . '</p></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Save', 'marketbasketanalysis' ) );
		echo '</form>';

		echo '<h2 id="mbawoo-connection-status" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">' . esc_html__( 'Connection status', 'marketbasketanalysis' ) . '</h2>';
		if ( $row === null ) {
			echo '<p>' . esc_html__( 'Notion is not connected.', 'marketbasketanalysis' ) . '</p>';
			echo '<form method="post" action="' . esc_url( $action_url ) . '">';
			echo '<input type="hidden" name="action" value="mbawoo_notion_connect">';
			wp_nonce_field( self::NONCE );
			submit_button( __( 'Connect to Notion', 'marketbasketanalysis' ), 'primary' );
			echo '</form>';
		} else {
			$meta = $repo->metadata( $row );
			echo '<table class="widefat striped"><tbody>';
			echo '<tr><th>' . esc_html__( 'Workspace ID', 'marketbasketanalysis' ) . '</th><td><code>' . esc_html( (string) ( $meta['workspace_id'] ?? '' ) ) . '</code></td></tr>';
			echo '<tr><th>' . esc_html__( 'Workspace name', 'marketbasketanalysis' ) . '</th><td>' . esc_html( (string) ( $meta['workspace_name'] ?? '' ) ) . '</td></tr>';
			echo '<tr><th>' . esc_html__( 'Parent page', 'marketbasketanalysis' ) . '</th><td><code>' . esc_html( (string) ( $meta['parent_page_id'] ?? '' ) ) . '</code></td></tr>';
			echo '<tr><th>' . esc_html__( 'Connected at', 'marketbasketanalysis' ) . '</th><td>' . esc_html( (string) ( $row['created_at'] ?? '' ) ) . '</td></tr>';
			echo '</tbody></table>';

			if ( isset( $meta['page_links'] ) && is_array( $meta['page_links'] ) && $meta['page_links'] !== array() ) {
				echo '<h3>' . esc_html__( 'Synced pages', 'marketbasketanalysis' ) . '</h3>';
				echo '<table class="widefat striped"><tbody>';
				foreach ( $meta['page_links'] as $type => $page_id ) {
					echo '<tr><th>' . esc_html( (string) $type ) . '</th><td><code>' . esc_html( (string) $page_id ) . '</code></td></tr>';
				}
				echo '</tbody></table>';
			}

			echo '<form method="post" action="' . esc_url( $action_url ) . '" style="margin-top:1em; display:inline">';
			echo '<input type="hidden" name="action" value="mbawoo_notion_sync_now">';
			wp_nonce_field( self::NONCE );
			submit_button( __( 'Sync now', 'marketbasketanalysis' ), 'secondary', 'submit', false );
			echo '</form>';

			echo '<form method="post" action="' . esc_url( $action_url ) . '" style="margin-top:1em; display:inline; margin-left:1em">';
			echo '<input type="hidden" name="action" value="mbawoo_notion_disconnect">';
			wp_nonce_field( self::NONCE );
			submit_button( __( 'Disconnect Notion', 'marketbasketanalysis' ), 'delete', 'submit', false );
			echo '</form>';
		}
		echo '</div>';
	}
}
