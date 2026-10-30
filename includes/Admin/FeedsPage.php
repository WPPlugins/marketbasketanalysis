<?php
/**
 * Admin page for the product-feed exports (Google Merchant Center,
 * Meta Catalog, TikTok Shop).
 *
 * Merchants come here to mint or revoke the per-feed bearer tokens
 * that the scheduled fetchers on Google / Meta / TikTok use to pull
 * the live feed URL, and to confirm the last-fetched heartbeat per
 * feed type.
 *
 * The plaintext token is shown ONCE on the page load immediately
 * after Generate is clicked, and never again. The merchant's
 * responsibility to paste it into the merchant-center admin before
 * navigating away.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Repository\FeedTokenRepository;
use MarketBasketAnalysis\WooCommerce\Rest\RestApi;

defined( 'ABSPATH' ) || exit;

final class FeedsPage {

	public const SLUG = 'mbawoo-feeds';

	/**
	 * Stash for the just-minted plaintext, displayed once. Stored on
	 * the instance (not in a transient) because we always render the
	 * banner on the same request that minted the token; after the
	 * post-redirect-get redirect, $this is a fresh instance and the
	 * banner gracefully disappears.
	 */
	private ?string $just_minted_plaintext = null;
	private ?string $just_minted_feed_type = null;

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 62 );
		add_action( 'admin_post_mbawoo_feed_token_generate', array( $this, 'handle_generate' ) );
		add_action( 'admin_post_mbawoo_feed_token_revoke', array( $this, 'handle_revoke' ) );
	}

	public function register_menu(): void {
		// Ordering is normalized by AdminMenu::relocate_mbawoo_submenu()
		// (priority 9999); the position here is incidental.
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Feeds', 'marketbasketanalysis' ),
			__( 'MBA: Feeds', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function handle_generate(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to generate feed tokens.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( 'mbawoo_feed_token_generate' );

		$feed_type = isset( $_POST['feed_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['feed_type'] ) ) : '';
		if ( ! FeedTokenRepository::is_valid_feed_type( $feed_type ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&error=invalid_feed_type' ) );
			exit;
		}

		global $wpdb;
		$repo   = new FeedTokenRepository( $wpdb );
		$result = $repo->mint( $feed_type );
		if ( $result === null ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&error=mint_failed' ) );
			exit;
		}

		// Stash the plaintext in a single-use transient keyed by user
		// id + feed type. The render method reads + deletes it so the
		// post-redirect-get round-trip shows the new token exactly
		// once. Using the user id keeps two admins on the same
		// dashboard from clobbering each other's pending banners.
		set_transient(
			self::pending_transient_key( get_current_user_id(), $feed_type ),
			$result['plaintext'],
			60
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::SLUG,
					'generated' => $feed_type,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_revoke(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to revoke feed tokens.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( 'mbawoo_feed_token_revoke' );

		$token_id = isset( $_POST['token_id'] ) ? absint( $_POST['token_id'] ) : 0;
		if ( $token_id <= 0 ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&error=invalid_token' ) );
			exit;
		}

		global $wpdb;
		$repo = new FeedTokenRepository( $wpdb );
		$repo->revoke_by_id( $token_id );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::SLUG,
					'revoked' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'marketbasketanalysis' ) );
		}

		global $wpdb;
		$repo   = new FeedTokenRepository( $wpdb );
		$active = $repo->active_by_feed_type();

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MarketBasketAnalysis: Feeds', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'Generate scheduled-fetch tokens for Google Merchant Center, Meta Catalog, and TikTok Shop. Each feed URL is enriched with mined substitutes and compatible accessories from your latest completed mining job.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_PRODUCT_FEEDS, __( 'About product feeds', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		$this->render_just_minted_banner();
		$this->render_query_notices();

		echo '<table class="widefat fixed striped" style="margin-top:1em;">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Feed', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Public URL', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Token prefix', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Last fetched', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="width:200px;">' . esc_html__( 'Actions', 'marketbasketanalysis' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';

		$rows = array(
			FeedTokenRepository::FEED_GMC    => array(
				'label' => __( 'Google Merchant Center', 'marketbasketanalysis' ),
				'route' => 'google-merchant-center',
			),
			FeedTokenRepository::FEED_META   => array(
				'label' => __( 'Meta Catalog (Facebook + Instagram)', 'marketbasketanalysis' ),
				'route' => 'meta-catalog',
			),
			FeedTokenRepository::FEED_TIKTOK => array(
				'label' => __( 'TikTok Shop', 'marketbasketanalysis' ),
				'route' => 'tiktok-shop',
			),
		);

		foreach ( $rows as $feed_type => $row ) {
			$this->render_feed_row( $feed_type, $row['label'], $row['route'], $active[ $feed_type ] ?? null );
		}

		echo '</tbody></table>';

		// Onboarding crib sheet for new merchants. Three steps map
		// 1:1 to what they do in each merchant-center admin.
		echo '<h2 style="margin-top:2em;">' . esc_html__( 'How to wire up a merchant', 'marketbasketanalysis' ) . '</h2>';
		echo '<ol>';
		echo '<li>' . esc_html__( 'Click Generate for the feed you want to enable. Copy the plaintext token; it is shown only once.', 'marketbasketanalysis' ) . '</li>';
		echo '<li>' . esc_html__( 'In Google Merchant Center / Meta Commerce Manager / TikTok Shop Seller Center, add a new product feed of type "Scheduled fetch" and paste the Public URL from the table above.', 'marketbasketanalysis' ) . '</li>';
		echo '<li>' . esc_html__( 'When the merchant center asks how often to fetch, pick Daily. The first fetch should land within an hour; check the Last fetched column on this page to confirm.', 'marketbasketanalysis' ) . '</li>';
		echo '</ol>';
		echo '</div>';
	}

	private function render_just_minted_banner(): void {
		// Picks up the plaintext stashed in a transient by
		// handle_generate(). Single-use: delete after read so a page
		// reload doesn't re-expose it.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only banner trigger
		$feed_type = isset( $_GET['generated'] ) ? sanitize_key( wp_unslash( (string) $_GET['generated'] ) ) : '';
		if ( $feed_type === '' || ! FeedTokenRepository::is_valid_feed_type( $feed_type ) ) {
			return;
		}
		$key       = self::pending_transient_key( get_current_user_id(), $feed_type );
		$plaintext = get_transient( $key );
		if ( ! is_string( $plaintext ) || $plaintext === '' ) {
			return;
		}
		delete_transient( $key );

		$label = self::feed_label_for_banner( $feed_type );

		echo '<div class="notice notice-success" style="padding:1em;">';
		echo '<p><strong>' . esc_html__( 'New feed token generated.', 'marketbasketanalysis' ) . '</strong> ';
		echo esc_html(
			sprintf(
			/* translators: %s: feed name (Google Merchant Center / Meta Catalog / TikTok Shop) */
				__( 'Copy the token below now. It is shown only once and cannot be recovered. Paste it into your %s merchant-center scheduled-fetch config or use it as the ?api_key= query parameter on the public URL.', 'marketbasketanalysis' ),
				$label
			)
		);
		echo '</p>';
		printf(
			'<p><code style="display:inline-block;padding:0.5em 0.75em;background:#f6f7f7;border:1px solid #c3c4c7;border-radius:3px;font-size:13px;user-select:all;">%s</code></p>',
			esc_html( $plaintext )
		);
		echo '</div>';
	}

	private function render_query_notices(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only banner trigger
		$error = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( (string) $_GET['error'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only banner trigger
		$revoked = isset( $_GET['revoked'] ) && (int) $_GET['revoked'] === 1;
		if ( $error === 'invalid_feed_type' ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Invalid feed type. Pick one of Google Merchant Center, Meta Catalog, or TikTok Shop.', 'marketbasketanalysis' ) . '</p></div>';
		} elseif ( $error === 'mint_failed' ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Could not create a new token. Check your database connection and try again.', 'marketbasketanalysis' ) . '</p></div>';
		} elseif ( $error === 'invalid_token' ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Invalid token id.', 'marketbasketanalysis' ) . '</p></div>';
		}
		if ( $revoked ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Token revoked. The scheduled fetcher will start returning 401 immediately.', 'marketbasketanalysis' ) . '</p></div>';
		}
	}

	/**
	 * @param array{token_id:int, feed_type:string, token_prefix:string, last_fetched_at:?string, created_at:string}|null $row
	 */
	private function render_feed_row( string $feed_type, string $label, string $route, ?array $row ): void {
		$public_url = rest_url( RestApi::NAMESPACE . '/feeds/' . $route );
		echo '<tr>';
		echo '<td><strong>' . esc_html( $label ) . '</strong></td>';
		echo '<td><code style="word-break:break-all;">' . esc_html( $public_url ) . '</code></td>';

		if ( $row !== null ) {
			echo '<td><code>' . esc_html( (string) $row['token_prefix'] ) . '...</code></td>';
			$last_fetched = $row['last_fetched_at'];
			if ( $last_fetched === null || $last_fetched === '' ) {
				echo '<td><em>' . esc_html__( 'never', 'marketbasketanalysis' ) . '</em></td>';
			} else {
				$timestamp = strtotime( $last_fetched . ' UTC' );
				if ( $timestamp === false ) {
					echo '<td>' . esc_html( $last_fetched ) . '</td>';
				} else {
					$human = sprintf(
						/* translators: %s: relative time, e.g. "23 minutes" */
						esc_html__( '%s ago', 'marketbasketanalysis' ),
						human_time_diff( $timestamp, time() )
					);
					echo '<td title="' . esc_attr( $last_fetched . ' UTC' ) . '">' . esc_html( $human ) . '</td>';
				}
			}
			$this->render_revoke_form( (int) $row['token_id'] );
		} else {
			echo '<td><em>' . esc_html__( 'no active token', 'marketbasketanalysis' ) . '</em></td>';
			echo '<td><em>' . esc_html__( 'never', 'marketbasketanalysis' ) . '</em></td>';
			$this->render_generate_form( $feed_type );
		}
		echo '</tr>';
	}

	private function render_generate_form( string $feed_type ): void {
		$action = admin_url( 'admin-post.php' );
		$nonce  = wp_create_nonce( 'mbawoo_feed_token_generate' );
		echo '<td>';
		printf(
			'<form method="post" action="%s" style="margin:0;">'
				. '<input type="hidden" name="action" value="mbawoo_feed_token_generate" />'
				. '<input type="hidden" name="feed_type" value="%s" />'
				. '<input type="hidden" name="_wpnonce" value="%s" />'
				. '<button type="submit" class="button button-primary">%s</button>'
				. '</form>',
			esc_url( $action ),
			esc_attr( $feed_type ),
			esc_attr( $nonce ),
			esc_html__( 'Generate', 'marketbasketanalysis' )
		);
		echo '</td>';
	}

	private function render_revoke_form( int $token_id ): void {
		$action  = admin_url( 'admin-post.php' );
		$nonce   = wp_create_nonce( 'mbawoo_feed_token_revoke' );
		$confirm = __( 'Revoke this token? The scheduled fetcher will stop working until you generate a new one.', 'marketbasketanalysis' );
		AdminAssets::enqueue_script( AdminAssets::SCRIPT_CONFIRM );
		echo '<td>';
		printf(
			'<form method="post" action="%s" style="margin:0;" data-mbawoo-confirm="%s">'
				. '<input type="hidden" name="action" value="mbawoo_feed_token_revoke" />'
				. '<input type="hidden" name="token_id" value="%d" />'
				. '<input type="hidden" name="_wpnonce" value="%s" />'
				. '<button type="submit" class="button button-link-delete">%s</button>'
				. '</form>',
			esc_url( $action ),
			esc_attr( $confirm ),
			(int) $token_id,
			esc_attr( $nonce ),
			esc_html__( 'Revoke + Re-generate', 'marketbasketanalysis' )
		);
		echo '</td>';
	}

	private static function pending_transient_key( int $user_id, string $feed_type ): string {
		return 'mbawoo_feed_token_pending_' . $user_id . '_' . $feed_type;
	}

	private static function feed_label_for_banner( string $feed_type ): string {
		return match ( $feed_type ) {
			FeedTokenRepository::FEED_GMC    => 'Google Merchant Center',
			FeedTokenRepository::FEED_META   => 'Meta Catalog',
			FeedTokenRepository::FEED_TIKTOK => 'TikTok Shop',
			default                          => $feed_type,
		};
	}
}
