<?php
/**
 * Catalog hygiene admin page.
 *
 * Lists the ranked catalog issues {@see \MarketBasketAnalysis\WooCommerce\Service\Catalog\HygieneScanner}
 * detects (dead SKUs, duplicate listings, missing reorder thresholds,
 * mis-categorized products) and lets the merchant apply a fix per row.
 * WooCommerce port of the Shopify app.catalog-hygiene route.
 *
 * The scan is read-only. Fixes are applied only on an explicit,
 * nonce-protected click:
 *   - Archive dead SKU sets the product to draft (the archive_dead_sku
 *     executor deeplinks here; this page is its confirm/apply target).
 *   - Set reorder threshold reuses the existing
 *     {@see \MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor\SetInventoryThresholdExecutor}
 *     which writes the mbawoo_inventory_threshold_overrides option.
 *   - Duplicate listings + mis-categorized rows link out to the product
 *     editor (a merge / re-tag needs a per-attribute merchant decision).
 *
 * Degrades gracefully: a clean catalog, an analytics-disabled store, or a
 * read failure all render a neutral empty state, never a fatal.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor\SetInventoryThresholdExecutor;
use MarketBasketAnalysis\WooCommerce\Service\Catalog\HygieneScanner;

defined( 'ABSPATH' ) || exit;

final class CatalogHygienePage {

	public const SLUG = 'mbawoo-catalog-hygiene';

	public const ACTION_ARCHIVE       = 'mbawoo_hygiene_archive';
	public const ACTION_SET_THRESHOLD = 'mbawoo_hygiene_set_threshold';

	private const NONCE_ARCHIVE       = 'mbawoo_hygiene_archive_nonce';
	private const NONCE_SET_THRESHOLD = 'mbawoo_hygiene_set_threshold_nonce';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 65 );
		add_action( 'admin_post_' . self::ACTION_ARCHIVE, array( $this, 'handle_archive' ) );
		add_action( 'admin_post_' . self::ACTION_SET_THRESHOLD, array( $this, 'handle_set_threshold' ) );
	}

	public function register_menu(): void {
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Catalog hygiene', 'marketbasketanalysis' ),
			__( 'MBA: Catalog hygiene', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Archive a dead SKU by setting its product to draft. The
	 * archive_dead_sku executor only drafts a deeplink here; the actual
	 * status change happens on this confirmed, nonce-protected click.
	 */
	public function handle_archive(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to archive a product.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE_ARCHIVE );

		$product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
		$status     = 'archive_failed';
		if ( $product_id > 0 && get_post_type( $product_id ) === 'product' ) {
			$result = wp_update_post(
				array(
					'ID'          => $product_id,
					'post_status' => 'draft',
				),
				true
			);
			if ( ! is_wp_error( $result ) ) {
				$status = 'archived';
			}
		}
		$this->redirect_back( $status );
	}

	/**
	 * Set a first reorder threshold for a product. Reuses the existing
	 * SetInventoryThresholdExecutor so the value lands in the same
	 * mbawoo_inventory_threshold_overrides option the forecaster reads.
	 */
	public function handle_set_threshold(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to set a reorder threshold.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE_SET_THRESHOLD );

		$product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
		$threshold  = isset( $_POST['threshold'] ) ? (int) $_POST['threshold'] : 0;
		$demand     = isset( $_POST['demand'] ) ? (int) $_POST['demand'] : 0;

		$status = 'threshold_failed';
		if ( $product_id > 0 ) {
			global $wpdb;
			$result = ( new SetInventoryThresholdExecutor( $wpdb ) )->execute(
				array(
					'productId'          => (string) $product_id,
					'suggestedThreshold' => $threshold,
					'projectedDemand'    => $demand,
				)
			);
			if ( $result['ok'] === true ) {
				$status = 'threshold_set';
			}
		}
		$this->redirect_back( $status );
	}

	private function redirect_back( string $status ): void {
		wp_safe_redirect(
			admin_url( 'admin.php?page=' . self::SLUG . '&status=' . rawurlencode( $status ) )
		);
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		global $wpdb;
		try {
			$issues = ( new HygieneScanner( $wpdb ) )->scan();
		} catch ( \Throwable $e ) {
			$issues = array();
		}

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'Catalog hygiene', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'The scanner checks your catalog for dead SKUs, duplicate listings, missing reorder thresholds, and mis-categorized products, and ranks the highest-impact problems first. Fixes apply only when you confirm them here.', 'marketbasketanalysis' ) . '</p>';

		$this->render_flash();

		if ( $issues === array() ) {
			echo '<div class="card" style="padding:1.25em;max-width:none;">';
			echo '<h2 style="margin-top:0;">' . esc_html__( 'No catalog hygiene issues detected', 'marketbasketanalysis' ) . '</h2>';
			echo '<p>' . esc_html__( 'The catalog looks clean. The scanner runs on demand and checks for dead SKUs, duplicate listings, missing reorder thresholds, and mis-categorized products.', 'marketbasketanalysis' ) . '</p>';
			echo '</div>';
			echo '</div>';
			return;
		}

		echo '<div class="notice notice-info inline" style="margin:1em 0;"><p>'
			. esc_html(
				sprintf(
					/* translators: %d: number of issues */
					_n(
						'Found %d catalog hygiene issue. The highest-impact issues surface first.',
						'Found %d catalog hygiene issues. The highest-impact issues surface first.',
						count( $issues ),
						'marketbasketanalysis'
					),
					count( $issues )
				)
			)
			. '</p></div>';

		echo '<table class="wp-list-table widefat fixed striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Issue', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Summary', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="width:80px;">' . esc_html__( 'Severity', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="width:160px;">' . esc_html__( 'Action', 'marketbasketanalysis' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $issues as $issue ) {
			$this->render_row( $issue );
		}
		echo '</tbody></table>';

		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $issue
	 */
	private function render_row( array $issue ): void {
		$kind  = (string) ( $issue['kind'] ?? '' );
		$label = str_replace( '_', ' ', $kind );

		echo '<tr>';
		echo '<td>' . esc_html( ucfirst( $label ) ) . '</td>';
		echo '<td>' . esc_html( HygieneScanner::summarize( $issue ) ) . '</td>';
		echo '<td>' . esc_html( (string) (int) ( $issue['severity'] ?? 0 ) ) . '</td>';
		echo '<td>';
		$this->render_action( $kind, $issue );
		echo '</td>';
		echo '</tr>';
	}

	/**
	 * @param array<string, mixed> $issue
	 */
	private function render_action( string $kind, array $issue ): void {
		switch ( $kind ) {
			case 'dead_sku':
				$this->render_archive_form( (int) ( $issue['productId'] ?? 0 ) );
				break;
			case 'missing_threshold':
				$this->render_threshold_form(
					(int) ( $issue['productId'] ?? 0 ),
					(int) ( $issue['suggestedThreshold'] ?? 0 ),
					(int) ( $issue['projectedDemand'] ?? 0 )
				);
				break;
			case 'duplicate_listing':
				$this->render_edit_link( (int) ( $issue['duplicateProductId'] ?? 0 ), __( 'Review duplicate', 'marketbasketanalysis' ) );
				break;
			case 'mis_categorized':
				$this->render_edit_link( (int) ( $issue['productId'] ?? 0 ), __( 'Re-categorize', 'marketbasketanalysis' ) );
				break;
			default:
				echo '-';
		}
	}

	private function render_archive_form( int $product_id ): void {
		if ( $product_id <= 0 ) {
			echo '-';
			return;
		}
		$confirm = __( 'Set this product to draft? It stops showing on the storefront until you republish it.', 'marketbasketanalysis' );
		AdminAssets::enqueue_script( AdminAssets::SCRIPT_CONFIRM );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;" data-mbawoo-confirm="' . esc_attr( $confirm ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_ARCHIVE ) . '" />';
		echo '<input type="hidden" name="product_id" value="' . esc_attr( (string) $product_id ) . '" />';
		wp_nonce_field( self::NONCE_ARCHIVE );
		echo '<button type="submit" class="button button-small">' . esc_html__( 'Archive', 'marketbasketanalysis' ) . '</button>';
		echo '</form>';
	}

	private function render_threshold_form( int $product_id, int $threshold, int $demand ): void {
		if ( $product_id <= 0 ) {
			echo '-';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_SET_THRESHOLD ) . '" />';
		echo '<input type="hidden" name="product_id" value="' . esc_attr( (string) $product_id ) . '" />';
		echo '<input type="hidden" name="threshold" value="' . esc_attr( (string) $threshold ) . '" />';
		echo '<input type="hidden" name="demand" value="' . esc_attr( (string) $demand ) . '" />';
		wp_nonce_field( self::NONCE_SET_THRESHOLD );
		echo '<button type="submit" class="button button-small">'
			. esc_html(
				sprintf(
					/* translators: %d: suggested reorder threshold */
					__( 'Set threshold %d', 'marketbasketanalysis' ),
					$threshold
				)
			)
			. '</button>';
		echo '</form>';
	}

	private function render_edit_link( int $product_id, string $label ): void {
		if ( $product_id <= 0 ) {
			echo '-';
			return;
		}
		$url = admin_url( 'post.php?post=' . $product_id . '&action=edit' );
		echo '<a class="button button-small" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	private function render_flash(): void {
		$status = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flash after a nonce-checked POST redirect.
		if ( $status === '' ) {
			return;
		}
		$map = array(
			'archived'         => array( 'success', __( 'Product archived (set to draft).', 'marketbasketanalysis' ) ),
			'archive_failed'   => array( 'error', __( 'Could not archive that product.', 'marketbasketanalysis' ) ),
			'threshold_set'    => array( 'success', __( 'Reorder threshold saved.', 'marketbasketanalysis' ) ),
			'threshold_failed' => array( 'error', __( 'Could not save the reorder threshold.', 'marketbasketanalysis' ) ),
		);
		if ( ! isset( $map[ $status ] ) ) {
			return;
		}
		[ $tone, $message ] = $map[ $status ];
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $tone ),
			esc_html( $message )
		);
	}
}
