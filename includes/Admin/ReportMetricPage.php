<?php
/**
 * Reports metric drill-down detail page (hidden admin screen).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Repository\AttributedOrderRepository;
use MarketBasketAnalysis\WooCommerce\Service\Reporting\ReportBuilder;
use MarketBasketAnalysis\WooCommerce\Service\Reporting\ValueReport;

/**
 * Each non-zero stat card on the Reports page (ReportsPage) links here to
 * show the records that make up the number. The ?metric= query arg is a
 * ReportBuilder metric key; this page resolves it, then asks the builder
 * for the breakdown (ReportBuilder::build_breakdown) sourced from the SAME
 * tenant reads the matching report card already aggregates, so a drill-down
 * can never show a number the card did not:
 *
 *   - Orders influenced / Attributed revenue -> the attributed-order rows in
 *     the window (order, revenue, attribution type, date).
 *   - Recommendations generated / Opportunities -> the active opportunities.
 *   - Recommendations accepted / Bundles published -> the opportunities
 *     promoted to a bundle.
 *   - Opportunities dismissed -> the suppressed opportunities.
 *   - Bundle-attributed orders / revenue -> the bundle-path attributed orders.
 *   - Estimated profit lift / Total estimated profit lift -> the per-
 *     opportunity profit-lift breakdown.
 *
 * Registered as a HIDDEN admin page (add_submenu_page with a null parent,
 * exactly like OnboardingHub): it is a click target from the Reports cards,
 * not a nav tab, so it must not appear in the WC submenu. It reads ?metric=
 * plus the Reports export nonce (so a drill-down click is verifiably a click
 * from the Reports surface, not a bare URL guess), re-checks the
 * manage_woocommerce capability, and renders through the shared AdminLayout
 * + a widefat table.
 *
 * Non-zero gating lives on ReportsPage (a zero card emits no link), so this
 * page is only reached for a populated number; reaching it directly for an
 * empty metric still renders a graceful empty state. Read-only.
 *
 * WooCommerce port of
 * packages/bigcommerce/app/routes/app.reports.$metric.tsx.
 */
final class ReportMetricPage {

	public const SLUG = 'mbawoo-report-metric';

	public function register_hooks(): void {
		// Priority 65 keeps it after ReportsPage (63) + OnboardingHub (64)
		// so the relocate pass that reorders the visible Insights group has
		// already run; this hidden page is never part of that group.
		add_action( 'admin_menu', array( $this, 'register_menu' ), 65 );
	}

	/**
	 * Register as a hidden admin page: a null (empty) parent slug keeps it
	 * out of the WC submenu (it is a drill-down target, not a nav tab,
	 * exactly like OnboardingHub) while still wiring the render callback so
	 * admin.php?page=mbawoo-report-metric resolves.
	 */
	public function register_menu(): void {
		add_submenu_page(
			'',
			__( 'MBA: Report detail', 'marketbasketanalysis' ),
			__( 'MBA: Report detail', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/** Construct the builder against the live wpdb + repositories. */
	private function builder(): ReportBuilder {
		global $wpdb;
		$attributed = new AttributedOrderRepository( $wpdb );
		$value      = new ValueReport( $wpdb, $attributed );
		return new ReportBuilder( $wpdb, $attributed, $value );
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		// The Reports cards link here with the export nonce, so the drill-down
		// is a verifiable click from the Reports surface rather than a bare
		// URL. A read-only view, so a failed nonce is a soft denial (not a
		// state-changing wp_die), but we still require it.
		check_admin_referer( ReportsPage::EXPORT_NONCE );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified immediately above.
		$raw    = isset( $_REQUEST['metric'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['metric'] ) ) : '';
		$metric = ReportBuilder::normalize_metric_key( $raw );

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';

		if ( $metric === null ) {
			echo '<h1>' . esc_html__( 'MarketBasketAnalysis: report detail', 'marketbasketanalysis' ) . '</h1>';
			$this->back_link( ReportBuilder::TYPE_EXECUTIVE );
			$this->empty_state( __( 'Unknown report metric.', 'marketbasketanalysis' ) );
			echo '</div>';
			return;
		}

		$breakdown   = $this->builder()->build_breakdown( $metric );
		$report_type = isset( $breakdown['report_type'] ) ? (string) $breakdown['report_type'] : ReportBuilder::TYPE_EXECUTIVE;
		$label       = isset( $breakdown['label'] ) ? (string) $breakdown['label'] : ReportBuilder::metric_label( $metric );
		$currency    = isset( $breakdown['currency'] ) ? (string) $breakdown['currency'] : 'USD';

		$this->back_link( $report_type );

		echo '<h1>' . esc_html( $label ) . '</h1>';
		echo '<p>' . esc_html( (string) ( $breakdown['description'] ?? '' ) ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_INSIGHTS, __( 'How attribution works', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		// The headline number this drill-down explains, formatted with the
		// column's own format heuristic (revenue/profit metrics render as
		// money, counts as integers).
		echo '<div class="card" style="margin:0 0 1.5em;padding:1em 1.25em;max-width:none;border-color:#c5d9ed;">';
		echo '<div style="color:#646970;font-size:12px;text-transform:uppercase;letter-spacing:0.5px;">' . esc_html( $label ) . '</div>';
		echo '<div style="font-size:26px;font-weight:600;color:#2271b1;margin-top:4px;">' . esc_html( $this->headline( $breakdown, $currency ) ) . '</div>';
		echo '</div>';

		$this->render_table( $breakdown, $currency );

		echo '</div>';
	}

	/**
	 * The "back to <report>" link to the originating Reports tab, carrying
	 * the type so the merchant returns to the tab they drilled in from.
	 */
	private function back_link( string $report_type ): void {
		$url = add_query_arg(
			array(
				'page' => ReportsPage::SLUG,
				'type' => ReportBuilder::normalize_type( $report_type ),
			),
			admin_url( 'admin.php' )
		);
		printf(
			'<p style="margin:0 0 0.75em;"><a href="%s">&larr; %s</a></p>',
			esc_url( $url ),
			esc_html( ReportBuilder::label( $report_type ) )
		);
	}

	/**
	 * Render the breakdown rows as a widefat table, or an empty-state when
	 * there are no underlying records. Each cell is formatted per its
	 * column's declared format (money / percent / number / text).
	 *
	 * @param array<string, mixed> $breakdown
	 */
	private function render_table( array $breakdown, string $currency ): void {
		$columns = isset( $breakdown['columns'] ) && is_array( $breakdown['columns'] ) ? $breakdown['columns'] : array();
		$rows    = isset( $breakdown['rows'] ) && is_array( $breakdown['rows'] ) ? $breakdown['rows'] : array();

		if ( $rows === array() ) {
			$this->empty_state( __( 'No underlying records to show for this number yet.', 'marketbasketanalysis' ) );
			return;
		}

		echo '<table class="widefat striped" style="margin-bottom:1.5em;">';
		echo '<thead><tr>';
		foreach ( $columns as $col ) {
			$align = ! empty( $col['right_align'] ) ? 'text-align:right;' : 'text-align:left;';
			echo '<th style="' . esc_attr( $align ) . '">' . esc_html( (string) ( $col['label'] ?? '' ) ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			foreach ( $columns as $col ) {
				$key    = (string) ( $col['key'] ?? '' );
				$format = (string) ( $col['format'] ?? 'text' );
				$align  = ! empty( $col['right_align'] ) ? 'text-align:right;' : 'text-align:left;';
				$value  = $row[ $key ] ?? null;
				echo '<td style="' . esc_attr( $align ) . '">' . esc_html( $this->cell( $value, $format, $currency ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Format one breakdown cell per its column format. Mirrors the BC
	 * renderCell helper.
	 *
	 * @param mixed $value
	 */
	private function cell( $value, string $format, string $currency ): string {
		if ( $value === null ) {
			return __( 'n/a', 'marketbasketanalysis' );
		}
		switch ( $format ) {
			case 'money':
				return $this->money( (float) $value, $currency );
			case 'percent':
				return number_format_i18n( (float) $value, 2 ) . '%';
			case 'number':
				return number_format_i18n( (float) $value, ( (float) $value === floor( (float) $value ) ) ? 0 : 2 );
			case 'text':
			default:
				return (string) $value;
		}
	}

	/**
	 * The headline figure for the metric: money for a revenue/profit metric
	 * (its breakdown carries a money column), an integer count otherwise.
	 *
	 * @param array<string, mixed> $breakdown
	 */
	private function headline( array $breakdown, string $currency ): string {
		$value  = (float) ( $breakdown['value'] ?? 0 );
		$metric = (string) ( $breakdown['metric'] ?? '' );
		// Revenue + profit metrics summarise a money total; every other metric
		// summarises a row count.
		$money_metrics = array(
			ReportBuilder::METRIC_EXEC_ATTRIBUTED_REVENUE,
			ReportBuilder::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_REVENUE,
			ReportBuilder::METRIC_EXEC_ESTIMATED_PROFIT,
			ReportBuilder::METRIC_MARGIN_TOTAL_PROFIT,
		);
		return in_array( $metric, $money_metrics, true )
			? $this->money( $value, $currency )
			: number_format_i18n( (int) round( $value ) );
	}

	private function money( float $value, string $currency ): string {
		if ( function_exists( 'wc_price' ) ) {
			// wc_price returns escaped HTML; strip tags so it is safe to pass
			// through esc_html in the renderers without double-encoding.
			return trim( wp_strip_all_tags( wc_price( $value, array( 'currency' => $currency ) ) ) );
		}
		$currency = $currency === '' ? 'USD' : $currency;
		return $currency . ' ' . number_format_i18n( $value, 2 );
	}

	private function empty_state( string $message ): void {
		echo '<div style="border:1px dashed #c3c4c7;border-radius:8px;padding:1.5em;text-align:center;color:#646970;">'
			. esc_html( $message ) . '</div>';
	}
}
