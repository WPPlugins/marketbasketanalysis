<?php
/**
 * Admin page: API key management for the paid recommendations API.
 *
 * Reads from + writes to wp_mbawoo_api_keys (existing schema). Provides:
 *   - Create new key: shows plaintext exactly once (sha256 stored)
 *   - Revoke key: sets revoked_at = now()
 *   - Lists active + revoked keys with last_used_at
 *
 * Plaintext format: "mba_live_<random>". The `mba_live_` prefix
 * matches the Shopify backend's API key naming convention so
 * downstream MCP / agent clients can detect it by regex.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

final class ApiKeyAdminPage {

	public const SLUG  = 'mbawoo-api-keys';
	public const NONCE = 'mbawoo_api_key_action';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 68 );
		add_action( 'admin_post_mbawoo_create_api_key', array( $this, 'handle_create' ) );
		add_action( 'admin_post_mbawoo_revoke_api_key', array( $this, 'handle_revoke' ) );
	}

	public function register_menu(): void {
		// Hidden page (no menu row): reached from the Settings screen, which
		// AdminMenu::HIDDEN_PAGES keeps highlighted while this page is open.
		add_submenu_page(
			'',
			__( 'MBA: API Keys', 'marketbasketanalysis' ),
			__( 'MBA: API Keys', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function handle_create(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE );

		$label = isset( $_POST['key_label'] ) ? sanitize_text_field( wp_unslash( $_POST['key_label'] ) ) : 'Untitled';
		$label = $label === '' ? 'Untitled' : substr( $label, 0, 100 );

		$plaintext = self::generate_plaintext();
		$hash      = hash( 'sha256', $plaintext );
		$prefix    = substr( $plaintext, 0, 12 );

		global $wpdb;
		$table = $wpdb->prefix . 'mbawoo_api_keys';
		$wpdb->insert(
			$table,
			array(
				'label'      => $label,
				'key_hash'   => $hash,
				'key_prefix' => $prefix,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%s' )
		);

		// Stash plaintext into a one-shot transient so the render path
		// can show it once.
		set_transient(
			'mbawoo_new_api_key_' . get_current_user_id(),
			array(
				'plaintext' => $plaintext,
				'prefix'    => $prefix,
			),
			60
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&created=1' ) );
		exit;
	}

	public function handle_revoke(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE );
		$key_id = isset( $_POST['key_id'] ) ? (int) $_POST['key_id'] : 0;
		if ( $key_id <= 0 ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
			exit;
		}
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . 'mbawoo_api_keys',
			array( 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ),
			array( 'key_id' => $key_id ),
			array( '%s' ),
			array( '%d' )
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&revoked=1' ) );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			return;
		}
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT key_id, label, key_prefix, last_used_at, revoked_at, created_at
             FROM {$wpdb->prefix}mbawoo_api_keys
             ORDER BY created_at DESC LIMIT 100",
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();

		$action_url = admin_url( 'admin-post.php' );

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MBA API keys', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'API keys authenticate requests to the MBA recommendations API.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_API_KEYS, __( 'Using the API', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		$this->render_value_statement();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
		if ( isset( $_GET['created'] ) ) {
			$stash = get_transient( 'mbawoo_new_api_key_' . get_current_user_id() );
			if ( is_array( $stash ) && isset( $stash['plaintext'] ) ) {
				delete_transient( 'mbawoo_new_api_key_' . get_current_user_id() );
				echo '<div class="notice notice-success"><p><strong>'
					. esc_html__( 'API key created. Copy it now, it will not be shown again:', 'marketbasketanalysis' )
					. '</strong></p><p><code>' . esc_html( (string) $stash['plaintext'] ) . '</code></p></div>';
			}
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
		if ( isset( $_GET['revoked'] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Key revoked.', 'marketbasketanalysis' ) . '</p></div>';
		}

		$nav_sections = array(
			array(
				'id'    => 'mbawoo-section-create-key',
				'label' => __( 'Create new key', 'marketbasketanalysis' ),
			),
			array(
				'id'    => 'mbawoo-section-existing-keys',
				'label' => __( 'Existing keys', 'marketbasketanalysis' ),
			),
		);
		echo wp_kses( SectionNav::render( $nav_sections ), Kses::allowed() );

		echo '<h2 id="mbawoo-section-create-key" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">' . esc_html__( 'Create new key', 'marketbasketanalysis' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( $action_url ) . '">';
		echo '<input type="hidden" name="action" value="mbawoo_create_api_key">';
		wp_nonce_field( self::NONCE );
		echo '<p><label>' . esc_html__( 'Label', 'marketbasketanalysis' ) . ' ';
		echo '<input type="text" name="key_label" maxlength="100" required></label></p>';
		submit_button( __( 'Create key', 'marketbasketanalysis' ) );
		echo '</form>';

		echo '<h2 id="mbawoo-section-existing-keys" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">' . esc_html__( 'Existing keys', 'marketbasketanalysis' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Label', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Prefix', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Created', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Last used', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Actions', 'marketbasketanalysis' ) . '</th>';
		echo '</tr></thead><tbody>';
		if ( $rows === array() ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No keys yet.', 'marketbasketanalysis' ) . '</td></tr>';
		} else {
			foreach ( $rows as $r ) {
				$status = ( $r['revoked_at'] ?? null ) ? 'revoked' : 'active';
				echo '<tr>';
				echo '<td>' . esc_html( (string) $r['label'] ) . '</td>';
				echo '<td><code>' . esc_html( (string) $r['key_prefix'] ) . '</code></td>';
				echo '<td>' . esc_html( (string) $r['created_at'] ) . '</td>';
				echo '<td>' . esc_html( (string) ( $r['last_used_at'] ?? '—' ) ) . '</td>';
				echo '<td>' . esc_html( $status ) . '</td>';
				echo '<td>';
				if ( $status === 'active' ) {
					echo '<form method="post" action="' . esc_url( $action_url ) . '" style="display:inline">';
					echo '<input type="hidden" name="action" value="mbawoo_revoke_api_key">';
					echo '<input type="hidden" name="key_id" value="' . esc_attr( (string) $r['key_id'] ) . '">';
					wp_nonce_field( self::NONCE );
					echo '<button type="submit" class="button-link-delete">' . esc_html__( 'Revoke', 'marketbasketanalysis' ) . '</button>';
					echo '</form>';
				}
				echo '</td></tr>';
			}
		}
		echo '</tbody></table>';
		echo '</div>';
	}

	/**
	 * Benefit-led header block above the key list. Explains what API keys
	 * unlock (programmatic + AI-agent access to this store's recommendation
	 * and substitution intelligence via the public REST API and the MCP
	 * server) so a merchant landing here understands why they would mint a
	 * key before they see the form. Behavior is unchanged; this is copy
	 * only, styled to match the inline-card idiom used on the Dashboard.
	 */
	private function render_value_statement(): void {
		// Native WP `.card` surface; inline styles carry only the WP-accent
		// left border and the wider max-width / padding the card token lacks.
		echo '<div class="card" style="max-width:760px;margin:1em 0 1.5em;padding:1.25em 1.5em;border-left:4px solid #2271b1;">';
		echo '<h2 style="margin-top:0;font-size:15px;">' . esc_html__( 'Give agents and external systems access to your store intelligence', 'marketbasketanalysis' ) . '</h2>';
		echo '<p style="margin-bottom:0.75em;">' . esc_html__( 'A key grants programmatic and AI-agent access to your store\'s recommendation and substitution intelligence over the public REST API and the MCP server. Let AI agents, headless storefronts, and external systems query the same mined bundles and cross-sells your storefront uses, without exporting any data.', 'marketbasketanalysis' ) . '</p>';
		echo '<ul style="margin:0 0 0 1.25em;list-style:disc;color:#3c434a;">';
		echo '<li>' . esc_html__( 'REST API: fetch recommendations and substitutions for any product from your own backend or storefront.', 'marketbasketanalysis' ) . '</li>';
		echo '<li>' . esc_html__( 'MCP server: let AI agents (assistants, shopping copilots) read your store intelligence as a tool.', 'marketbasketanalysis' ) . '</li>';
		echo '<li>' . esc_html__( 'Each key is shown once, scoped to read access, and revocable here at any time.', 'marketbasketanalysis' ) . '</li>';
		echo '</ul>';


		echo '</div>';
	}

	private static function generate_plaintext(): string {
		return 'mba_live_' . bin2hex( random_bytes( 18 ) );
	}
}
