<?php
/**
 * Returns insights admin page.
 *
 * WooCommerce port of the Shopify app.returns-insights route. Ranks
 * products by return rate and shows a suggested action per row. The
 * rollup is computed by {@see \MarketBasketAnalysis\WooCommerce\Service\Returns\ReturnRateRollup} from
 * the wc_order_product_lookup net-quantity signal (the same signal the
 * return-aware mining engine reads), so no new tracking is added.
 *
 * The page reads the persisted rollup. On first view (or on demand via
 * the Refresh button) it recomputes. Only products with at least
 * ReturnRateRollup::MIN_SAMPLE orders appear, so a single return never
 * dominates the ranking. Degrades to a neutral empty state when there is
 * no return data yet.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Service\Returns\ReturnRateRollup;

defined( 'ABSPATH' ) || exit;

final class ReturnsInsightsPage {

	public const SLUG = 'mbawoo-returns-insights';

	public const ACTION_REFRESH = 'mbawoo_returns_refresh';

	private const NONCE_REFRESH = 'mbawoo_returns_refresh_nonce';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 67 );
		add_action( 'admin_post_' . self::ACTION_REFRESH, array( $this, 'handle_refresh' ) );
	}

	public function register_menu(): void {
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Returns insights', 'marketbasketanalysis' ),
			__( 'MBA: Returns insights', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function handle_refresh(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to refresh returns insights.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE_REFRESH );

		global $wpdb;
		try {
			( new ReturnRateRollup( $wpdb ) )->recompute();
			$status = 'refreshed';
		} catch ( \Throwable $e ) {
			$status = 'refresh_failed';
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&status=' . rawurlencode( $status ) ) );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		global $wpdb;
		$rollup = new ReturnRateRollup( $wpdb );

		// First-view auto-compute: if the rollup has never run, populate it
		// once so the page shows data instead of an empty state on a store
		// that already has returns.
		try {
			if ( ! $rollup->has_rows() ) {
				$rollup->recompute();
			}
			$rows = $rollup->top_returners( 20 );
		} catch ( \Throwable $e ) {
			$rows = array();
		}

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<div style="display:flex;align-items:baseline;justify-content:space-between;gap:1em;flex-wrap:wrap;">';
		echo '<h1 style="margin:0;">' . esc_html__( 'Returns insights', 'marketbasketanalysis' ) . '</h1>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_REFRESH ) . '" />';
		wp_nonce_field( self::NONCE_REFRESH );
		echo '<button type="submit" class="button">' . esc_html__( 'Refresh', 'marketbasketanalysis' ) . '</button>';
		echo '</form>';
		echo '</div>';

		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: minimum order sample */
				__( 'Products ranked by return rate. Only products with at least %d orders appear, so a single return does not distort the ranking.', 'marketbasketanalysis' ),
				ReturnRateRollup::MIN_SAMPLE
			)
		) . '</p>';

		$this->render_flash();

		if ( $rows === array() ) {
			echo '<div class="card" style="padding:1.25em;max-width:none;">';
			echo '<h2 style="margin-top:0;">' . esc_html__( 'No return data yet', 'marketbasketanalysis' ) . '</h2>';
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: minimum order sample */
					__( 'Once at least %d orders per product are recorded (with their refunds), the top returners surface here with a suggested action.', 'marketbasketanalysis' ),
					ReturnRateRollup::MIN_SAMPLE
				)
			) . '</p>';
			echo '</div>';
			echo '</div>';
			return;
		}

		echo '<table class="wp-list-table widefat fixed striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Product', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="width:90px;">' . esc_html__( 'Returns', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="width:90px;">' . esc_html__( 'Orders', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="width:90px;">' . esc_html__( 'Rate', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="width:200px;">' . esc_html__( 'Suggested action', 'marketbasketanalysis' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$this->render_row( $row );
		}
		echo '</tbody></table>';

		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function render_row( array $row ): void {
		$product_id = (int) ( $row['product_id'] ?? 0 );
		$rate       = (float) ( $row['return_rate'] ?? 0 );

		echo '<tr>';
		echo '<td>' . wp_kses( $this->product_cell( $product_id ), Kses::allowed() ) . '</td>';
		echo '<td>' . esc_html( (string) (int) ( $row['returns_count'] ?? 0 ) ) . '</td>';
		echo '<td>' . esc_html( (string) (int) ( $row['orders_count'] ?? 0 ) ) . '</td>';
		echo '<td>' . esc_html( number_format( $rate * 100, 1 ) . '%' ) . '</td>';
		echo '<td>' . esc_html( ReturnRateRollup::suggest_action( $rate ) ) . '</td>';
		echo '</tr>';
	}

	private function product_cell( int $product_id ): string {
		if ( $product_id <= 0 ) {
			return esc_html__( 'Unknown product', 'marketbasketanalysis' );
		}
		$title = get_the_title( $product_id );
		$label = is_string( $title ) && $title !== ''
			? $title
			: sprintf(
				/* translators: %d: product id */
				__( 'Product #%d', 'marketbasketanalysis' ),
				$product_id
			);
		$url = admin_url( 'post.php?post=' . $product_id . '&action=edit' );
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	private function render_flash(): void {
		$status = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flash after a nonce-checked POST redirect.
		if ( $status === 'refreshed' ) {
			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html__( 'Returns insights refreshed.', 'marketbasketanalysis' ) . '</p></div>';
		} elseif ( $status === 'refresh_failed' ) {
			echo '<div class="notice notice-error is-dismissible"><p>'
				. esc_html__( 'Could not refresh returns insights.', 'marketbasketanalysis' ) . '</p></div>';
		}
	}
}
