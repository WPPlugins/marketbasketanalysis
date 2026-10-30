<?php
/**
 * Reports admin page: the proof, pipeline, and impact of the
 * recommendations MarketBasketAnalysis generates for the store.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Repository\AttributedOrderRepository;
use MarketBasketAnalysis\WooCommerce\Service\Reporting\ReportBuilder;
use MarketBasketAnalysis\WooCommerce\Service\Reporting\ReportExporter;
use MarketBasketAnalysis\WooCommerce\Service\Reporting\ValueReport;

/**
 * A read-only surface with four report types backed by ReportBuilder,
 * all computed from existing store data plus the new
 * wp_mbawoo_reports_attributed_order table:
 *
 *   - executive:         the trial-value proof (orders influenced +
 *     attributed revenue) folded in with recommendations generated /
 *     accepted, estimated profit lift, and top bundles. The default view.
 *   - bundle_pipeline:   opportunities by action -> bundles published ->
 *     attributed orders the bundle path drove.
 *   - margin_impact:     the estimated profit lift per active opportunity,
 *     ranked, with the store scoring + cost assumptions.
 *   - window_comparison: per-pair support + lift across the two latest
 *     complete mining jobs.
 *
 * A report-type sub-nav swaps the inline preview (the render reads
 * ?type=). An Export control downloads the selected report as JSON / CSV /
 * PDF through a Content-Disposition attachment, mirroring
 * SubstitutionsPage::maybe_export_csv: the export hook runs on admin_init
 * so it can stream the file before any admin chrome is output. Both the
 * page and the export are behind the manage_woocommerce capability + a
 * nonce.
 *
 * WooCommerce port of packages/bigcommerce/app/routes/app.reports.tsx.
 */
final class ReportsPage {

	public const SLUG = 'mbawoo-reports';

	/** Nonce action protecting the report export download. */
	public const EXPORT_NONCE = 'mbawoo_reports_export';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 63 );
		// The export streams a file download, so it runs on admin_init,
		// before any admin chrome is sent, so the Content-Disposition
		// header lands cleanly. Mirrors SubstitutionsPage::maybe_export_csv.
		add_action( 'admin_init', array( $this, 'maybe_export' ) );
	}

	public function register_menu(): void {
		// Ordering is handled centrally by AdminMenu::relocate_mbawoo_submenu()
		// at priority 9999; the slug is registered in AdminMenu's grouping
		// map under "Insights".
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Reports', 'marketbasketanalysis' ),
			__( 'MBA: Reports', 'marketbasketanalysis' ),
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

	/**
	 * The selected report type, read from the request and validated
	 * against the builder allow-list (defaults to executive).
	 */
	private function current_type(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selector; no state change.
		$raw = isset( $_REQUEST['type'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['type'] ) ) : '';
		return ReportBuilder::normalize_type( $raw );
	}

	/**
	 * Stream the selected report as a download when the Export form is
	 * submitted. Hooked on admin_init so it sends the file before any
	 * admin HTML. Verifies the export nonce + the admin capability, then
	 * exits. A no-op on any other request.
	 */
	public function maybe_export(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified below before any output.
		$page = isset( $_REQUEST['page'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['page'] ) ) : '';
		if ( $page !== self::SLUG ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified below before any output.
		$intent = isset( $_REQUEST['mbawoo_export'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['mbawoo_export'] ) ) : '';
		if ( $intent !== '1' ) {
			return;
		}

		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to export reports.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::EXPORT_NONCE );

		$type = $this->current_type();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified immediately above.
		$format = isset( $_REQUEST['format'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['format'] ) ) : '';
		$format = ReportExporter::normalize_format( $format );

		$bundle = $this->builder()->build( $type );

		nocache_headers();
		header( 'Content-Type: ' . ReportExporter::content_type( $format ) );
		header( 'Content-Disposition: attachment; filename="' . ReportExporter::filename( $bundle, $format ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		switch ( $format ) {
			case ReportExporter::FORMAT_CSV:
				// fputcsv() quotes every cell and ReportExporter neutralizes
				// spreadsheet formulas, straight into the response stream.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://output response stream for fputcsv; no file is written.
				$out = fopen( 'php://output', 'w' );
				if ( $out !== false ) {
					ReportExporter::write_csv( $out, $bundle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the php://output stream opened above.
					fclose( $out );
				}
				exit;

			case ReportExporter::FORMAT_PDF:
				// The print-friendly document: a literal doctype, then the
				// document markup escaped with wp_kses() as it is printed.
				echo "<!DOCTYPE html>\n";
				echo wp_kses( ReportExporter::printable_document( $bundle ), Kses::document_allowed() );
				exit;

			case ReportExporter::FORMAT_JSON:
			default:
				// wp_send_json() encodes, prints, and exits; the
				// Content-Disposition header above makes it a download.
				wp_send_json( $bundle, 200, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		}
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		$type   = $this->current_type();
		$bundle = $this->builder()->build( $type );

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MarketBasketAnalysis: Reports', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'The proof, pipeline, and impact of the recommendations MarketBasketAnalysis generates for your store. Switch reports below, then export the one you want as JSON, CSV, or a print-friendly PDF.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_INSIGHTS, __( 'How attribution works', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		echo wp_kses( $this->type_nav_html( $type ), Kses::allowed() );

		echo wp_kses( $this->export_form_html( $type ), Kses::allowed() );

		$this->render_preview( $bundle );

		echo '</div>';
	}

	/**
	 * The report-type sub-nav (the four report links), styled as the
	 * standard WP list-table status sub-nav. The current view is bold
	 * (aria-current).
	 */
	private function type_nav_html( string $current ): string {
		$base_url = admin_url( 'admin.php?page=' . self::SLUG );
		$items    = array();
		foreach ( ReportBuilder::TYPES as $type ) {
			$url       = add_query_arg( 'type', $type, $base_url );
			$is_active = $type === $current;
			$items[]   = sprintf(
				'<a href="%s"%s>%s</a>',
				esc_url( $url ),
				$is_active ? ' class="current" aria-current="page"' : '',
				esc_html( ReportBuilder::label( $type ) )
			);
		}
		return '<ul class="subsubsub" style="margin-bottom:1em;"><li>' . implode( ' | </li><li>', $items ) . '</li></ul><div style="clear:both;"></div>';
	}

	/**
	 * The Export control: a GET form that re-enters this page with
	 * mbawoo_export=1 so the admin_init hook streams the download. The
	 * selected report type rides along as a hidden field so the export
	 * mirrors the visible preview.
	 */
	private function export_form_html( string $type ): string {
		$out  = '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" style="margin:0 0 1.5em;display:flex;gap:0.5em;align-items:center;flex-wrap:wrap;">';
		$out .= '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		$out .= '<input type="hidden" name="type" value="' . esc_attr( $type ) . '" />';
		$out .= '<input type="hidden" name="mbawoo_export" value="1" />';
		$out .= wp_nonce_field( self::EXPORT_NONCE, '_wpnonce', true, false );
		$out .= '<label for="mbawoo-report-format" style="font-weight:600;">' . esc_html__( 'Export as', 'marketbasketanalysis' ) . '</label>';
		$out .= '<select id="mbawoo-report-format" name="format">';
		foreach ( ReportExporter::FORMATS as $format ) {
			$out .= sprintf(
				'<option value="%s">%s</option>',
				esc_attr( $format ),
				esc_html( ReportExporter::format_label( $format ) )
			);
		}
		$out .= '</select>';
		$out .= '<button type="submit" class="button button-primary">' . esc_html__( 'Export', 'marketbasketanalysis' ) . '</button>';
		$out .= '</form>';
		return $out;
	}

	/**
	 * @param array<string, mixed> $bundle
	 */
	private function render_preview( array $bundle ): void {
		$type = isset( $bundle['meta']['type'] ) ? (string) $bundle['meta']['type'] : ReportBuilder::TYPE_EXECUTIVE;
		switch ( $type ) {
			case ReportBuilder::TYPE_BUNDLE_PIPELINE:
				$this->render_pipeline( $bundle );
				break;
			case ReportBuilder::TYPE_MARGIN_IMPACT:
				$this->render_margin( $bundle );
				break;
			case ReportBuilder::TYPE_WINDOW_COMPARISON:
				$this->render_window( $bundle );
				break;
			case ReportBuilder::TYPE_EXECUTIVE:
			default:
				$this->render_executive( $bundle );
				break;
		}
	}

	/**
	 * @param array<string, mixed> $bundle
	 */
	private function render_executive( array $bundle ): void {
		$r = isset( $bundle['executive'] ) && is_array( $bundle['executive'] ) ? $bundle['executive'] : null;
		if ( $r === null ) {
			$this->empty_state( __( 'No data available yet.', 'marketbasketanalysis' ) );
			return;
		}
		$cur  = $this->currency( $bundle );
		$days = isset( $bundle['meta']['window_days'] ) ? (int) $bundle['meta']['window_days'] : 0;

		$orders = (int) $r['orders_influenced'];
		if ( $orders > 0 ) {
			/* translators: 1: order count, 2: attributed revenue, 3: number of days */
			$template = _n(
				'You sold %1$d order worth %2$s generated by MarketBasketAnalysis over the last %3$d days.',
				'You sold %1$d orders worth %2$s generated by MarketBasketAnalysis over the last %3$d days.',
				$orders,
				'marketbasketanalysis'
			);
			$headline = sprintf(
				esc_html( $template ),
				$orders,
				esc_html( $this->money( (float) $r['attributed_revenue'], $cur ) ),
				$days
			);
		} else {
			$headline = esc_html__( 'MarketBasketAnalysis is watching for orders driven by your bundles and recommended pairs. Promote an opportunity to a bundle on the Opportunities page to start crediting orders here.', 'marketbasketanalysis' );
		}
		echo '<div class="notice notice-info inline" style="padding:1em 1.25em;margin:0 0 1.5em;"><p style="font-size:1.05em;margin:0;">' . wp_kses_post( $headline ) . '</p></div>';

		echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:1em;margin:0 0 1.5em;">';
		$this->stat_card( __( 'Recommendations generated', 'marketbasketanalysis' ), $this->int( (int) $r['recommendations_generated'] ), ReportBuilder::METRIC_EXEC_RECOMMENDATIONS_GENERATED, (float) (int) $r['recommendations_generated'] );
		$this->stat_card( __( 'Recommendations accepted', 'marketbasketanalysis' ), $this->int( (int) $r['recommendations_accepted'] ), ReportBuilder::METRIC_EXEC_RECOMMENDATIONS_ACCEPTED, (float) (int) $r['recommendations_accepted'] );
		$this->stat_card( __( 'Orders influenced', 'marketbasketanalysis' ), $this->int( $orders ), ReportBuilder::METRIC_EXEC_ORDERS_INFLUENCED, (float) $orders );
		$this->stat_card( __( 'Attributed revenue', 'marketbasketanalysis' ), $this->money( (float) $r['attributed_revenue'], $cur ), ReportBuilder::METRIC_EXEC_ATTRIBUTED_REVENUE, (float) $r['attributed_revenue'] );
		$this->stat_card( __( 'Estimated profit lift', 'marketbasketanalysis' ), $this->money( (float) $r['estimated_monthly_profit'], $cur ), ReportBuilder::METRIC_EXEC_ESTIMATED_PROFIT, (float) $r['estimated_monthly_profit'] );
		$this->stat_card( __( 'Bundles published', 'marketbasketanalysis' ), $this->int( (int) $r['bundles_published'] ), ReportBuilder::METRIC_EXEC_BUNDLES_PUBLISHED, (float) (int) $r['bundles_published'] );
		echo '</div>';

		echo '<h2>' . esc_html__( 'Top bundles', 'marketbasketanalysis' ) . '</h2>';
		$rows = array();
		foreach ( (array) $r['top_bundles'] as $b ) {
			$rows[] = array(
				(string) $b['product_name'],
				(string) $b['action'],
				$this->int( (int) $b['orders_influenced'] ),
				$this->money( (float) $b['attributed_revenue'], $cur ),
			);
		}
		$this->table(
			array(
				__( 'Bundle product', 'marketbasketanalysis' ),
				__( 'Action', 'marketbasketanalysis' ),
				__( 'Orders influenced', 'marketbasketanalysis' ),
				__( 'Attributed revenue', 'marketbasketanalysis' ),
			),
			$rows,
			__( 'No bundles published yet. Promote an opportunity to a bundle to see it here.', 'marketbasketanalysis' )
		);
	}

	/**
	 * @param array<string, mixed> $bundle
	 */
	private function render_pipeline( array $bundle ): void {
		$r = isset( $bundle['bundle_pipeline'] ) && is_array( $bundle['bundle_pipeline'] ) ? $bundle['bundle_pipeline'] : null;
		if ( $r === null ) {
			$this->empty_state( __( 'No data available yet.', 'marketbasketanalysis' ) );
			return;
		}
		$cur = $this->currency( $bundle );

		if ( (int) $r['total_opportunities'] === 0 ) {
			$this->empty_state( __( 'No opportunities yet. Run a mining job, then promote an opportunity to populate the pipeline.', 'marketbasketanalysis' ) );
			return;
		}

		echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:1em;margin:0 0 1.5em;">';
		$this->stat_card( __( 'Opportunities', 'marketbasketanalysis' ), $this->int( (int) $r['total_opportunities'] ), ReportBuilder::METRIC_PIPELINE_TOTAL_OPPORTUNITIES, (float) (int) $r['total_opportunities'] );
		$this->stat_card( __( 'Bundles published', 'marketbasketanalysis' ), $this->int( (int) $r['bundles_published'] ), ReportBuilder::METRIC_PIPELINE_BUNDLES_PUBLISHED, (float) (int) $r['bundles_published'] );
		$this->stat_card( __( 'Opportunities dismissed', 'marketbasketanalysis' ), $this->int( (int) $r['opportunities_dismissed'] ), ReportBuilder::METRIC_PIPELINE_OPPORTUNITIES_DISMISSED, (float) (int) $r['opportunities_dismissed'] );
		$this->stat_card( __( 'Bundle-attributed orders', 'marketbasketanalysis' ), $this->int( (int) $r['bundle_attributed_orders'] ), ReportBuilder::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_ORDERS, (float) (int) $r['bundle_attributed_orders'] );
		$this->stat_card( __( 'Bundle-attributed revenue', 'marketbasketanalysis' ), $this->money( (float) $r['bundle_attributed_revenue'], $cur ), ReportBuilder::METRIC_PIPELINE_BUNDLE_ATTRIBUTED_REVENUE, (float) $r['bundle_attributed_revenue'] );
		echo '</div>';

		echo '<h2>' . esc_html__( 'Opportunities by action', 'marketbasketanalysis' ) . '</h2>';
		$rows = array();
		foreach ( (array) $r['opportunities_by_action'] as $g ) {
			$rows[] = array( (string) $g['status'], $this->int( (int) $g['count'] ) );
		}
		$this->table(
			array( __( 'Action', 'marketbasketanalysis' ), __( 'Count', 'marketbasketanalysis' ) ),
			$rows,
			__( 'No opportunities yet.', 'marketbasketanalysis' )
		);
	}

	/**
	 * @param array<string, mixed> $bundle
	 */
	private function render_margin( array $bundle ): void {
		$r = isset( $bundle['margin_impact'] ) && is_array( $bundle['margin_impact'] ) ? $bundle['margin_impact'] : null;
		if ( $r === null ) {
			$this->empty_state( __( 'No data available yet.', 'marketbasketanalysis' ) );
			return;
		}
		$cur = $this->currency( $bundle );

		echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:1em;margin:0 0 1.5em;">';
		$this->stat_card( __( 'Scoring mode', 'marketbasketanalysis' ), (string) $r['scoring_mode'] );
		$this->stat_card( __( 'Cost mode', 'marketbasketanalysis' ), (string) $r['cost_mode'] );
		$this->stat_card( __( 'Total estimated profit lift', 'marketbasketanalysis' ), $this->money( (float) $r['total_estimated_profit'], $cur ), ReportBuilder::METRIC_MARGIN_TOTAL_PROFIT, (float) $r['total_estimated_profit'] );
		echo '</div>';

		echo '<h2>' . esc_html__( 'Opportunities by estimated profit lift', 'marketbasketanalysis' ) . '</h2>';
		$rows = array();
		foreach ( (array) $r['rows'] as $row ) {
			$rows[] = array(
				$this->int( (int) $row['rank'] ),
				(string) $row['action'],
				(string) $row['product_name'],
				number_format_i18n( (float) $row['confidence'] * 100, 1 ) . '%',
				number_format_i18n( (float) $row['lift'], 2 ),
				$this->money( (float) $row['estimated_profit'], $cur ),
			);
		}
		$this->table(
			array(
				__( 'Rank', 'marketbasketanalysis' ),
				__( 'Action', 'marketbasketanalysis' ),
				__( 'Product', 'marketbasketanalysis' ),
				__( 'Confidence', 'marketbasketanalysis' ),
				__( 'Lift', 'marketbasketanalysis' ),
				__( 'Estimated profit', 'marketbasketanalysis' ),
			),
			$rows,
			__( 'No active opportunities to score yet. Run a mining job to generate opportunities.', 'marketbasketanalysis' )
		);
		echo '<p class="description" style="margin-top:0.75em;">' . esc_html__( 'Profit figures use the store gross-margin assumption. Treat them as a directional estimate, not an accounting figure.', 'marketbasketanalysis' ) . '</p>';
	}

	/**
	 * @param array<string, mixed> $bundle
	 */
	private function render_window( array $bundle ): void {
		$r = isset( $bundle['window_comparison'] ) && is_array( $bundle['window_comparison'] ) ? $bundle['window_comparison'] : null;
		if ( $r === null ) {
			$this->empty_state( __( 'No data available yet.', 'marketbasketanalysis' ) );
			return;
		}
		$base    = isset( $r['base_job'] ) && is_array( $r['base_job'] ) ? $r['base_job'] : null;
		$compare = isset( $r['compare_job'] ) && is_array( $r['compare_job'] ) ? $r['compare_job'] : null;
		if ( $base === null || $compare === null ) {
			$this->empty_state( __( 'Two complete mining jobs are needed to compare windows. Run at least two jobs to populate this report.', 'marketbasketanalysis' ) );
			return;
		}

		echo '<p style="color:#646970;">';
		printf(
			/* translators: 1: baseline job number, 2: comparison job number */
			esc_html__( 'Comparing job #%1$d (baseline) against job #%2$d (latest).', 'marketbasketanalysis' ),
			(int) $base['seq'],
			(int) $compare['seq']
		);
		echo '</p>';

		echo '<h2>' . esc_html__( 'Pair affinity across windows', 'marketbasketanalysis' ) . '</h2>';
		$rows = array();
		foreach ( (array) $r['rows'] as $row ) {
			$rows[] = array(
				(string) $row['antecedent_name'],
				(string) $row['consequent_name'],
				$this->pct_nullable( $row['base_support'] ),
				$this->lift_nullable( $row['base_lift'] ),
				$this->pct_nullable( $row['compare_support'] ),
				$this->lift_nullable( $row['compare_lift'] ),
				$this->lift_nullable( $row['lift_delta'] ),
			);
		}
		$this->table(
			array(
				__( 'Antecedent', 'marketbasketanalysis' ),
				__( 'Consequent', 'marketbasketanalysis' ),
				__( 'Base support', 'marketbasketanalysis' ),
				__( 'Base lift', 'marketbasketanalysis' ),
				__( 'Compare support', 'marketbasketanalysis' ),
				__( 'Compare lift', 'marketbasketanalysis' ),
				__( 'Lift delta', 'marketbasketanalysis' ),
			),
			$rows,
			__( 'No comparable pairs across the two jobs yet.', 'marketbasketanalysis' )
		);
	}

	// ─── Small presentational helpers ────────────────────────────────────

	/**
	 * Render one metric stat card.
	 *
	 * When a drillable $metric key is supplied AND $numeric_value is > 0,
	 * the whole card becomes an anchor to the metric drill-down detail page
	 * (ReportMetricPage), per the non-zero gating rule: a zero value (or a
	 * plain text card such as the scoring-mode tile) renders a static card
	 * with no link affordance, so a drill-down is only ever reachable for a
	 * populated number. Mirrors the BC MetricCard non-zero gate.
	 */
	private function stat_card( string $label, string $value, ?string $metric = null, float $numeric_value = 0.0 ): void {
		$drillable = $metric !== null
			&& ReportBuilder::normalize_metric_key( $metric ) !== null
			&& $numeric_value > 0;

		$inner = sprintf(
			'<div style="color:#646970;font-size:12px;text-transform:uppercase;letter-spacing:0.5px;">%s</div>'
			. '<div style="font-size:22px;font-weight:600;color:%s;margin-top:4px;">%s</div>'
			. '<div style="color:#646970;font-size:12px;margin-top:6px;">%s</div>',
			esc_html( $label ),
			esc_attr( $drillable ? '#2271b1' : '#1d2327' ),
			esc_html( $value ),
			$drillable
				? esc_html__( 'View the records behind this number', 'marketbasketanalysis' )
				: '&nbsp;'
		);

		if ( $drillable && $metric !== null ) {
			printf(
				'<a class="card" href="%s" style="display:block;margin:0;padding:1em 1.25em;max-width:none;text-decoration:none;border-color:#c5d9ed;" aria-label="%s">%s</a>',
				esc_url( $this->metric_url( $metric ) ),
				/* translators: %s: metric label */
				esc_attr( sprintf( __( '%s: view the records behind this number', 'marketbasketanalysis' ), $label ) ),
				wp_kses( $inner, Kses::allowed() )
			);
			return;
		}

		printf(
			'<div class="card" style="margin:0;padding:1em 1.25em;max-width:none;">%s</div>',
			wp_kses( $inner, Kses::allowed() )
		);
	}

	/**
	 * URL to the hidden metric drill-down page for a metric, carrying the
	 * export nonce so the detail page can verify the click came from the
	 * Reports surface (it re-checks the nonce + capability on render).
	 */
	private function metric_url( string $metric ): string {
		return add_query_arg(
			array(
				'page'     => ReportMetricPage::SLUG,
				'metric'   => $metric,
				'_wpnonce' => wp_create_nonce( self::EXPORT_NONCE ),
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Render a data table, or an empty-state row when there are no rows.
	 *
	 * @param array<int, string>             $headers
	 * @param array<int, array<int, string>> $rows
	 */
	private function table( array $headers, array $rows, string $empty_message ): void {
		echo '<table class="widefat striped" style="margin-bottom:1.5em;">';
		echo '<thead><tr>';
		foreach ( $headers as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( $rows === array() ) {
			echo '<tr><td colspan="' . (int) count( $headers ) . '"><em>' . esc_html( $empty_message ) . '</em></td></tr>';
		} else {
			foreach ( $rows as $row ) {
				echo '<tr>';
				foreach ( $row as $cell ) {
					echo '<td>' . esc_html( $cell ) . '</td>';
				}
				echo '</tr>';
			}
		}
		echo '</tbody></table>';
	}

	private function empty_state( string $message ): void {
		echo '<div style="border:1px dashed #c3c4c7;border-radius:8px;padding:1.5em;text-align:center;color:#646970;">'
			. esc_html( $message ) . '</div>';
	}

	/**
	 * @param array<string, mixed> $bundle
	 */
	private function currency( array $bundle ): string {
		return isset( $bundle['meta']['currency'] ) ? (string) $bundle['meta']['currency'] : 'USD';
	}

	private function int( int $value ): string {
		return number_format_i18n( $value );
	}

	private function money( float $value, string $currency ): string {
		if ( function_exists( 'wc_price' ) ) {
			// wc_price returns escaped HTML; strip tags so it is safe to
			// pass through esc_html in the card / table renderers without
			// double-encoding the currency markup.
			return trim( wp_strip_all_tags( wc_price( $value, array( 'currency' => $currency ) ) ) );
		}
		$currency = $currency === '' ? 'USD' : $currency;
		return $currency . ' ' . number_format_i18n( $value, 2 );
	}

	private function pct_nullable( $fraction ): string {
		if ( $fraction === null ) {
			return __( 'n/a', 'marketbasketanalysis' );
		}
		return number_format_i18n( (float) $fraction * 100, 2 ) . '%';
	}

	private function lift_nullable( $lift ): string {
		if ( $lift === null ) {
			return __( 'n/a', 'marketbasketanalysis' );
		}
		return number_format_i18n( (float) $lift, 2 );
	}
}
