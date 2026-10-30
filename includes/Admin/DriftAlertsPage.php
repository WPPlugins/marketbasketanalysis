<?php
/**
 * Drift alerts admin page (read-only).
 *
 * WooCommerce port of the Shopify app.drift-alerts route. Lists the
 * recorded comparisons where the hosted HUI engine and the local
 * FP-growth engine diverge by more than 20% on the same mining dataset.
 * Rows are written by {@see \MarketBasketAnalysis\WooCommerce\Service\Mining\DriftReportRecorder} (which
 * listens on the existing mbawoo_mining_drift_report action fired by
 * {@see \MarketBasketAnalysis\WooCommerce\Service\Mining\DriftAutoTrigger}) into the
 * wp_mbawoo_reports_drift_report table.
 *
 * Degrades to a neutral empty state until the auto-trigger records a
 * divergent run.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Service\Mining\DriftReportRecorder;

defined( 'ABSPATH' ) || exit;

final class DriftAlertsPage {

	public const SLUG = 'mbawoo-drift-alerts';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 68 );
	}

	public function register_menu(): void {
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Drift alerts', 'marketbasketanalysis' ),
			__( 'MBA: Drift alerts', 'marketbasketanalysis' ),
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
		try {
			$alerts = ( new DriftReportRecorder( $wpdb ) )->recent_alerts( 50 );
		} catch ( \Throwable $e ) {
			$alerts = array();
		}

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'Drift alerts', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'Alerts fire when the hosted HUI and local FP-growth engines produce results that diverge by more than 20% on the same mining dataset. A persistent string of alerts usually points to a margin-data outage or a math regression.', 'marketbasketanalysis' ) . '</p>';

		if ( $alerts === array() ) {
			echo '<div class="card" style="padding:1.25em;max-width:none;">';
			echo '<h2 style="margin-top:0;">' . esc_html__( 'No drift alerts yet', 'marketbasketanalysis' ) . '</h2>';
			echo '<p>' . esc_html__( 'When the auto-trigger detects significant divergence after a mining run, it appears here.', 'marketbasketanalysis' ) . '</p>';
			echo '</div>';
			echo '</div>';
			return;
		}

		echo '<table class="wp-list-table widefat fixed striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Alerted at', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="width:120px;">' . esc_html__( 'Divergence', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Summary', 'marketbasketanalysis' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $alerts as $alert ) {
			$this->render_row( $alert );
		}
		echo '</tbody></table>';

		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $alert
	 */
	private function render_row( array $alert ): void {
		$divergence = (float) ( $alert['divergence_total'] ?? 0 );
		$summary    = (string) ( $alert['rule_summary'] ?? '' );

		echo '<tr>';
		echo '<td>' . esc_html( self::format_time( (string) ( $alert['recorded_at'] ?? '' ) ) ) . '</td>';
		echo '<td>' . esc_html( ( round( $divergence * 1000 ) / 10 ) . '%' ) . '</td>';
		echo '<td>' . esc_html( $summary !== '' ? $summary : '-' ) . '</td>';
		echo '</tr>';
	}

	private static function format_time( string $mysql_datetime ): string {
		if ( $mysql_datetime === '' ) {
			return '';
		}
		$ts = strtotime( $mysql_datetime );
		if ( $ts === false ) {
			return $mysql_datetime;
		}
		return date_i18n( 'Y-m-d H:i', $ts );
	}
}
