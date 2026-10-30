<?php
/**
 * Report export serializers.
 *
 * Turns a report bundle (from ReportBuilder::build) into one of three
 * downloadable formats:
 *
 *   - json: the raw bundle, pretty-printed via wp_json_encode (a stable
 *     machine shape).
 *   - csv:  a flat, spreadsheet-friendly table whose columns depend on the
 *     report type, written through an fputcsv() memory buffer so quoting /
 *     escaping is RFC 4180 correct. Cells are formula-neutralized first
 *     (OWASP CSV-injection mitigation), matching the Substitutions /
 *     feed-builder convention.
 *   - pdf:  a print-friendly, self-contained HTML document the merchant's
 *     browser renders and can "Save as PDF" / print. No heavyweight PDF
 *     binary dependency (forbidden in the WP.org free path); the document
 *     header states it is a print-friendly export.
 *
 * Each serializer returns the body + content-type + a suggested filename
 * so the admin page can attach a Content-Disposition header. Pure (no DB,
 * no I/O), so they unit-test against a fixture bundle.
 *
 * WooCommerce port of
 * packages/bigcommerce/app/services/reporting/reportExport.server.ts.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Reporting;

defined( 'ABSPATH' ) || exit;

final class ReportExporter {

	public const FORMAT_JSON = 'json';
	public const FORMAT_CSV  = 'csv';
	public const FORMAT_PDF  = 'pdf';

	/** Doctype line of the print-friendly export document. */
	public const DOCTYPE = '<!DOCTYPE html>';

	public const FORMATS = array(
		self::FORMAT_JSON,
		self::FORMAT_CSV,
		self::FORMAT_PDF,
	);

	/** Coerce an arbitrary string into a known export format (default json). */
	public static function normalize_format( string $format ): string {
		return in_array( $format, self::FORMATS, true ) ? $format : self::FORMAT_JSON;
	}

	/** Human-readable label for the format selector. */
	public static function format_label( string $format ): string {
		switch ( self::normalize_format( $format ) ) {
			case self::FORMAT_CSV:
				return __( 'CSV', 'marketbasketanalysis' );
			case self::FORMAT_PDF:
				return __( 'PDF (print-friendly)', 'marketbasketanalysis' );
			case self::FORMAT_JSON:
			default:
				return __( 'JSON', 'marketbasketanalysis' );
		}
	}

	/** The content type each format streams with. */
	public static function content_type( string $format ): string {
		switch ( self::normalize_format( $format ) ) {
			case self::FORMAT_CSV:
				return 'text/csv; charset=utf-8';
			case self::FORMAT_PDF:
				// The PDF export is print-ready HTML (no binary dependency),
				// so the content type is HTML and the filename ends in .html.
				return 'text/html; charset=utf-8';
			case self::FORMAT_JSON:
			default:
				return 'application/json; charset=utf-8';
		}
	}

	/** Suggested download filename for the bundle in the given format. */
	public static function filename( array $bundle, string $format ): string {
		$format = self::normalize_format( $format );
		$type   = isset( $bundle['meta']['type'] ) ? (string) $bundle['meta']['type'] : 'report';
		$ext    = $format === self::FORMAT_PDF ? 'html' : $format;
		return 'mbawoo-report-' . $type . '-' . gmdate( 'Ymd-His' ) . '.' . $ext;
	}

	/**
	 * Serialize a report bundle in the requested format.
	 *
	 * @param array<string, mixed> $bundle
	 */
	public static function serialize( array $bundle, string $format ): string {
		switch ( self::normalize_format( $format ) ) {
			case self::FORMAT_CSV:
				return self::to_csv( $bundle );
			case self::FORMAT_PDF:
				return self::to_printable_html( $bundle );
			case self::FORMAT_JSON:
			default:
				return (string) wp_json_encode( $bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		}
	}

	// ─── CSV ─────────────────────────────────────────────────────────────

	/**
	 * Flatten the selected report into CSV via an fputcsv() buffer. The
	 * column shape is report-specific. A report with no rows still emits
	 * its header so the file is never empty / ambiguous.
	 *
	 * @param array<string, mixed> $bundle
	 */
	private static function to_csv( array $bundle ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory php://temp stream for fputcsv; WP_Filesystem has no stream equivalent and no file is written.
		$buffer = fopen( 'php://temp', 'r+' );
		if ( $buffer === false ) {
			return '';
		}

		self::write_csv( $buffer, $bundle );

		rewind( $buffer );
		$out = (string) stream_get_contents( $buffer );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the php://temp stream opened above.
		fclose( $buffer );
		return $out;
	}

	/**
	 * Write the CSV form of a report bundle to an open stream (a php://temp
	 * buffer for serialize(), or php://output for a download). Every row
	 * goes through fputcsv() after formula-neutralizing each cell, so the
	 * stream only ever receives quoted, escaped CSV.
	 *
	 * @param resource             $stream Writable stream.
	 * @param array<string, mixed> $bundle
	 */
	public static function write_csv( $stream, array $bundle ): void {
		$meta = isset( $bundle['meta'] ) && is_array( $bundle['meta'] ) ? $bundle['meta'] : array();
		$type = isset( $meta['type'] ) ? (string) $meta['type'] : ReportBuilder::TYPE_EXECUTIVE;

		// A small metadata preamble so a downstream spreadsheet keeps the
		// report + window context.
		self::put_row( $stream, array( 'report', isset( $meta['label'] ) ? (string) $meta['label'] : '' ) );
		self::put_row( $stream, array( 'generated_at', isset( $meta['generated_at'] ) ? (string) $meta['generated_at'] : '' ) );
		self::put_row( $stream, array( 'window_days', isset( $meta['window_days'] ) ? (string) (int) $meta['window_days'] : '0' ) );
		self::put_row( $stream, array( 'currency', isset( $meta['currency'] ) ? (string) $meta['currency'] : '' ) );
		self::put_row( $stream, array() );

		switch ( $type ) {
			case ReportBuilder::TYPE_BUNDLE_PIPELINE:
				self::pipeline_csv( $stream, $bundle );
				break;
			case ReportBuilder::TYPE_MARGIN_IMPACT:
				self::margin_csv( $stream, $bundle );
				break;
			case ReportBuilder::TYPE_WINDOW_COMPARISON:
				self::window_csv( $stream, $bundle );
				break;
			case ReportBuilder::TYPE_EXECUTIVE:
			default:
				self::executive_csv( $stream, $bundle );
				break;
		}
	}

	/**
	 * Write one CSV row through fputcsv after formula-neutralizing every
	 * cell. fputcsv handles RFC 4180 quoting; the neutralizer guards
	 * against spreadsheet formula injection.
	 *
	 * @param resource             $buffer
	 * @param array<int, scalar>   $cells
	 */
	private static function put_row( $buffer, array $cells ): void {
		$safe = array();
		foreach ( $cells as $cell ) {
			$safe[] = self::neutralize( (string) $cell );
		}
		// Pass the delimiter, enclosure, and an EMPTY escape string
		// explicitly: PHP 8.4 deprecates the implicit "\\" escape, and an
		// empty escape keeps the output strictly RFC 4180 (a literal
		// backslash is never special; only the enclosure is doubled).
		fputcsv( $buffer, $safe, ',', '"', '' );
	}

	/** Formula-neutralize a CSV cell (OWASP CSV-injection mitigation). */
	private static function neutralize( string $value ): string {
		if ( $value === '' ) {
			return '';
		}
		$first = $value[0];
		if ( $first === '=' || $first === '+' || $first === '-' || $first === '@'
			|| $first === "\t" || $first === "\r" ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * @param resource             $buffer
	 * @param array<string, mixed> $bundle
	 */
	private static function executive_csv( $buffer, array $bundle ): void {
		$r = isset( $bundle['executive'] ) && is_array( $bundle['executive'] ) ? $bundle['executive'] : null;
		self::put_row( $buffer, array( 'metric', 'value' ) );
		if ( $r === null ) {
			return;
		}
		self::put_row( $buffer, array( 'recommendations_generated', (string) (int) $r['recommendations_generated'] ) );
		self::put_row( $buffer, array( 'recommendations_accepted', (string) (int) $r['recommendations_accepted'] ) );
		self::put_row( $buffer, array( 'orders_influenced', (string) (int) $r['orders_influenced'] ) );
		self::put_row( $buffer, array( 'attributed_revenue', self::num( (float) $r['attributed_revenue'] ) ) );
		self::put_row( $buffer, array( 'estimated_monthly_profit', self::num( (float) $r['estimated_monthly_profit'] ) ) );
		self::put_row( $buffer, array( 'bundles_published', (string) (int) $r['bundles_published'] ) );
		self::put_row( $buffer, array() );
		self::put_row( $buffer, array( 'top_bundle_product', 'action', 'orders_influenced', 'attributed_revenue', 'estimated_profit' ) );
		foreach ( (array) $r['top_bundles'] as $b ) {
			self::put_row(
				$buffer,
				array(
					(string) $b['product_name'],
					(string) $b['action'],
					(string) (int) $b['orders_influenced'],
					self::num( (float) $b['attributed_revenue'] ),
					self::num( (float) $b['estimated_profit'] ),
				)
			);
		}
	}

	/**
	 * @param resource             $buffer
	 * @param array<string, mixed> $bundle
	 */
	private static function pipeline_csv( $buffer, array $bundle ): void {
		$r = isset( $bundle['bundle_pipeline'] ) && is_array( $bundle['bundle_pipeline'] ) ? $bundle['bundle_pipeline'] : null;
		self::put_row( $buffer, array( 'stage', 'key', 'value' ) );
		if ( $r === null ) {
			return;
		}
		foreach ( (array) $r['opportunities_by_action'] as $g ) {
			self::put_row( $buffer, array( 'opportunity_action', (string) $g['status'], (string) (int) $g['count'] ) );
		}
		self::put_row( $buffer, array( 'opportunities_total', '', (string) (int) $r['total_opportunities'] ) );
		self::put_row( $buffer, array( 'bundles_published', '', (string) (int) $r['bundles_published'] ) );
		self::put_row( $buffer, array( 'opportunities_dismissed', '', (string) (int) $r['opportunities_dismissed'] ) );
		self::put_row( $buffer, array( 'bundle_attributed_orders', '', (string) (int) $r['bundle_attributed_orders'] ) );
		self::put_row( $buffer, array( 'bundle_attributed_revenue', '', self::num( (float) $r['bundle_attributed_revenue'] ) ) );
	}

	/**
	 * @param resource             $buffer
	 * @param array<string, mixed> $bundle
	 */
	private static function margin_csv( $buffer, array $bundle ): void {
		$r = isset( $bundle['margin_impact'] ) && is_array( $bundle['margin_impact'] ) ? $bundle['margin_impact'] : null;
		if ( $r === null ) {
			self::put_row( $buffer, array( 'rank', 'action', 'product', 'confidence', 'lift', 'estimated_profit' ) );
			return;
		}
		self::put_row( $buffer, array( 'scoring_mode', (string) $r['scoring_mode'] ) );
		self::put_row( $buffer, array( 'cost_mode', (string) $r['cost_mode'] ) );
		self::put_row( $buffer, array( 'total_estimated_profit', self::num( (float) $r['total_estimated_profit'] ) ) );
		self::put_row( $buffer, array() );
		self::put_row( $buffer, array( 'rank', 'action', 'product', 'confidence', 'lift', 'estimated_profit' ) );
		foreach ( (array) $r['rows'] as $row ) {
			self::put_row(
				$buffer,
				array(
					(string) (int) $row['rank'],
					(string) $row['action'],
					(string) $row['product_name'],
					self::num( (float) $row['confidence'], 6 ),
					self::num( (float) $row['lift'], 4 ),
					self::num( (float) $row['estimated_profit'] ),
				)
			);
		}
	}

	/**
	 * @param resource             $buffer
	 * @param array<string, mixed> $bundle
	 */
	private static function window_csv( $buffer, array $bundle ): void {
		$r = isset( $bundle['window_comparison'] ) && is_array( $bundle['window_comparison'] ) ? $bundle['window_comparison'] : null;
		if ( $r === null ) {
			self::put_row( $buffer, array( 'antecedent', 'consequent', 'base_support', 'base_lift', 'compare_support', 'compare_lift', 'lift_delta' ) );
			return;
		}
		$base    = isset( $r['base_job'] ) && is_array( $r['base_job'] ) ? $r['base_job'] : null;
		$compare = isset( $r['compare_job'] ) && is_array( $r['compare_job'] ) ? $r['compare_job'] : null;
		self::put_row( $buffer, array( 'base_job', $base !== null ? '#' . (int) $base['seq'] : '', $base !== null ? (string) $base['created_at'] : '' ) );
		self::put_row( $buffer, array( 'compare_job', $compare !== null ? '#' . (int) $compare['seq'] : '', $compare !== null ? (string) $compare['created_at'] : '' ) );
		self::put_row( $buffer, array() );
		self::put_row( $buffer, array( 'antecedent', 'consequent', 'base_support', 'base_lift', 'compare_support', 'compare_lift', 'lift_delta' ) );
		foreach ( (array) $r['rows'] as $row ) {
			self::put_row(
				$buffer,
				array(
					(string) $row['antecedent_name'],
					(string) $row['consequent_name'],
					self::nullable_num( $row['base_support'], 6 ),
					self::nullable_num( $row['base_lift'], 4 ),
					self::nullable_num( $row['compare_support'], 6 ),
					self::nullable_num( $row['compare_lift'], 4 ),
					self::nullable_num( $row['lift_delta'], 4 ),
				)
			);
		}
	}

	// ─── Printable HTML (the "PDF" export) ───────────────────────────────

	/**
	 * A self-contained, print-friendly HTML document. No external CSS /
	 * fonts / scripts so it renders identically offline and prints cleanly
	 * to PDF. The header states it is a print-friendly export the merchant
	 * can save as PDF.
	 *
	 * This document is served as a file download (Content-Disposition:
	 * attachment) and opened outside WordPress, so it carries its own
	 * presentation as style attributes (see inline_styles()) rather than a
	 * stylesheet: nothing to enqueue, and it still renders offline.
	 *
	 * @param array<string, mixed> $bundle
	 */
	private static function to_printable_html( array $bundle ): string {
		return self::DOCTYPE . "\n" . self::printable_document( $bundle );
	}

	/**
	 * The print-friendly export document without its doctype line: the
	 * <html> element and everything inside it, with the presentation
	 * applied as style attributes. The admin download prints DOCTYPE as a
	 * literal and runs this markup through wp_kses() at the point of output.
	 *
	 * @param array<string, mixed> $bundle
	 */
	public static function printable_document( array $bundle ): string {
		$meta     = isset( $bundle['meta'] ) && is_array( $bundle['meta'] ) ? $bundle['meta'] : array();
		$label    = isset( $meta['label'] ) ? (string) $meta['label'] : '';
		$gen      = isset( $meta['generated_at'] ) ? (string) $meta['generated_at'] : '';
		$days     = isset( $meta['window_days'] ) ? (int) $meta['window_days'] : 0;
		$sections = self::html_sections( $bundle );

		$title = self::esc( $label ) . ' - MarketBasketAnalysis';
		$intro = sprintf(
			/* translators: %d: number of days in the report window */
			esc_html__( 'Generated %1$s, covering the last %2$d days.', 'marketbasketanalysis' ),
			self::esc( $gen ),
			$days
		);
		$note = esc_html__( 'This is a print-friendly export. Use your browser Print dialog and choose "Save as PDF" to produce a PDF copy.', 'marketbasketanalysis' );

		$document = '<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>' . $title . '</title>
<meta name="color-scheme" content="light" />
</head>
<body>
  <h1>' . self::esc( $label ) . '</h1>
  <p class="sub">' . esc_html__( 'MarketBasketAnalysis for WooCommerce', 'marketbasketanalysis' ) . '</p>
  <p class="sub">' . $intro . '</p>
  ' . $sections . '
  <p class="note">' . $note . '</p>
</body>
</html>';

		return strtr( $document, self::inline_styles() );
	}

	/**
	 * Presentation for the export document, applied as style attributes on
	 * the fixed tags and classes this class emits. Every dynamic value in
	 * the document is HTML-escaped, so these literal tag strings can only
	 * come from the templates above, never from report data.
	 *
	 * @return array<string, string> Literal opening tag => styled opening tag.
	 */
	private static function inline_styles(): array {
		$cell       = 'text-align:left;padding:0.45rem 0.6rem;border-bottom:1px solid #eef0f5;';
		$muted_caps = 'color:#5a5a72;text-transform:uppercase;letter-spacing:0.03em;';
		return array(
			'<body>'                => '<body style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#1c1c28;margin:0;padding:2rem;background:#ffffff;">',
			'<h1>'                  => '<h1 style="font-size:1.5rem;margin:0 0 0.25rem;">',
			'<h2>'                  => '<h2 style="font-size:1.05rem;margin:1.5rem 0 0.5rem;">',
			'<p class="sub">'       => '<p class="sub" style="color:#5a5a72;font-size:0.9rem;margin:0 0 0.25rem;">',
			'<p class="note">'      => '<p class="note" style="background:#f7f8fa;border:1px solid #e3e6ee;border-radius:8px;padding:0.6rem 0.85rem;font-size:0.82rem;color:#5a5a72;margin:0.75rem 0 0;break-inside:avoid;">',
			'<table>'               => '<table style="width:100%;border-collapse:collapse;font-size:0.88rem;margin-top:0.4rem;">',
			'<th>'                  => '<th style="' . $cell . $muted_caps . 'font-size:0.74rem;">',
			'<td>'                  => '<td style="' . $cell . '">',
			' class="empty">'       => ' class="empty" style="' . $cell . 'color:#8a8aa0;font-style:italic;">',
			'<div class="metrics">' => '<div class="metrics" style="display:flex;flex-wrap:wrap;gap:1rem;margin-top:0.5rem;">',
			'<div class="metric">'  => '<div class="metric" style="box-sizing:border-box;border:1px solid #e3e6ee;border-radius:8px;padding:0.7rem 1rem;min-width:150px;">',
			'<div class="label">'   => '<div class="label" style="font-size:0.72rem;' . $muted_caps . '">',
			'<div class="value">'   => '<div class="value" style="font-size:1.3rem;font-weight:700;margin-top:0.2rem;">',
		);
	}

	/**
	 * @param array<string, mixed> $bundle
	 */
	private static function html_sections( array $bundle ): string {
		$type = isset( $bundle['meta']['type'] ) ? (string) $bundle['meta']['type'] : ReportBuilder::TYPE_EXECUTIVE;
		switch ( $type ) {
			case ReportBuilder::TYPE_BUNDLE_PIPELINE:
				return self::pipeline_html( $bundle );
			case ReportBuilder::TYPE_MARGIN_IMPACT:
				return self::margin_html( $bundle );
			case ReportBuilder::TYPE_WINDOW_COMPARISON:
				return self::window_html( $bundle );
			case ReportBuilder::TYPE_EXECUTIVE:
			default:
				return self::executive_html( $bundle );
		}
	}

	/**
	 * @param array<string, mixed> $bundle
	 */
	private static function executive_html( array $bundle ): string {
		$r = isset( $bundle['executive'] ) && is_array( $bundle['executive'] ) ? $bundle['executive'] : null;
		if ( $r === null ) {
			return '<p class="note">' . esc_html__( 'No data available.', 'marketbasketanalysis' ) . '</p>';
		}
		$cur     = isset( $bundle['meta']['currency'] ) ? (string) $bundle['meta']['currency'] : 'USD';
		$metrics = self::metric_card( __( 'Recommendations generated', 'marketbasketanalysis' ), self::fmt_int( (int) $r['recommendations_generated'] ) )
			. self::metric_card( __( 'Recommendations accepted', 'marketbasketanalysis' ), self::fmt_int( (int) $r['recommendations_accepted'] ) )
			. self::metric_card( __( 'Orders influenced', 'marketbasketanalysis' ), self::fmt_int( (int) $r['orders_influenced'] ) )
			. self::metric_card( __( 'Attributed revenue', 'marketbasketanalysis' ), self::fmt_money( (float) $r['attributed_revenue'], $cur ) )
			. self::metric_card( __( 'Estimated profit lift', 'marketbasketanalysis' ), self::fmt_money( (float) $r['estimated_monthly_profit'], $cur ) )
			. self::metric_card( __( 'Bundles published', 'marketbasketanalysis' ), self::fmt_int( (int) $r['bundles_published'] ) );

		$rows = array();
		foreach ( (array) $r['top_bundles'] as $b ) {
			$rows[] = array(
				(string) $b['product_name'],
				(string) $b['action'],
				self::fmt_int( (int) $b['orders_influenced'] ),
				self::fmt_money( (float) $b['attributed_revenue'], $cur ),
			);
		}
		$table = self::html_table(
			array(
				__( 'Bundle product', 'marketbasketanalysis' ),
				__( 'Action', 'marketbasketanalysis' ),
				__( 'Orders influenced', 'marketbasketanalysis' ),
				__( 'Attributed revenue', 'marketbasketanalysis' ),
			),
			$rows
		);
		return '<div class="metrics">' . $metrics . '</div><h2>' . esc_html__( 'Top bundles', 'marketbasketanalysis' ) . '</h2>' . $table;
	}

	/**
	 * @param array<string, mixed> $bundle
	 */
	private static function pipeline_html( array $bundle ): string {
		$r = isset( $bundle['bundle_pipeline'] ) && is_array( $bundle['bundle_pipeline'] ) ? $bundle['bundle_pipeline'] : null;
		if ( $r === null ) {
			return '<p class="note">' . esc_html__( 'No data available.', 'marketbasketanalysis' ) . '</p>';
		}
		$cur         = isset( $bundle['meta']['currency'] ) ? (string) $bundle['meta']['currency'] : 'USD';
		$summary     = self::html_table(
			array( __( 'Stage', 'marketbasketanalysis' ), __( 'Value', 'marketbasketanalysis' ) ),
			array(
				array( __( 'Opportunities total', 'marketbasketanalysis' ), self::fmt_int( (int) $r['total_opportunities'] ) ),
				array( __( 'Bundles published', 'marketbasketanalysis' ), self::fmt_int( (int) $r['bundles_published'] ) ),
				array( __( 'Opportunities dismissed', 'marketbasketanalysis' ), self::fmt_int( (int) $r['opportunities_dismissed'] ) ),
				array( __( 'Bundle-attributed orders', 'marketbasketanalysis' ), self::fmt_int( (int) $r['bundle_attributed_orders'] ) ),
				array( __( 'Bundle-attributed revenue', 'marketbasketanalysis' ), self::fmt_money( (float) $r['bundle_attributed_revenue'], $cur ) ),
			)
		);
		$action_rows = array();
		foreach ( (array) $r['opportunities_by_action'] as $g ) {
			$action_rows[] = array( (string) $g['status'], self::fmt_int( (int) $g['count'] ) );
		}
		$by_action = self::html_table(
			array( __( 'Opportunity action', 'marketbasketanalysis' ), __( 'Count', 'marketbasketanalysis' ) ),
			$action_rows
		);
		return '<h2>' . esc_html__( 'Funnel summary', 'marketbasketanalysis' ) . '</h2>' . $summary
			. '<h2>' . esc_html__( 'Opportunities by action', 'marketbasketanalysis' ) . '</h2>' . $by_action;
	}

	/**
	 * @param array<string, mixed> $bundle
	 */
	private static function margin_html( array $bundle ): string {
		$r = isset( $bundle['margin_impact'] ) && is_array( $bundle['margin_impact'] ) ? $bundle['margin_impact'] : null;
		if ( $r === null ) {
			return '<p class="note">' . esc_html__( 'No data available.', 'marketbasketanalysis' ) . '</p>';
		}
		$cur     = isset( $bundle['meta']['currency'] ) ? (string) $bundle['meta']['currency'] : 'USD';
		$summary = self::html_table(
			array( __( 'Setting', 'marketbasketanalysis' ), __( 'Value', 'marketbasketanalysis' ) ),
			array(
				array( __( 'Scoring mode', 'marketbasketanalysis' ), (string) $r['scoring_mode'] ),
				array( __( 'Cost mode', 'marketbasketanalysis' ), (string) $r['cost_mode'] ),
				array( __( 'Total estimated profit lift', 'marketbasketanalysis' ), self::fmt_money( (float) $r['total_estimated_profit'], $cur ) ),
			)
		);
		$rows    = array();
		foreach ( (array) $r['rows'] as $row ) {
			$rows[] = array(
				self::fmt_int( (int) $row['rank'] ),
				(string) $row['action'],
				(string) $row['product_name'],
				self::fmt_pct( (float) $row['confidence'] ),
				number_format_i18n( (float) $row['lift'], 2 ),
				self::fmt_money( (float) $row['estimated_profit'], $cur ),
			);
		}
		$table  = self::html_table(
			array(
				__( 'Rank', 'marketbasketanalysis' ),
				__( 'Action', 'marketbasketanalysis' ),
				__( 'Product', 'marketbasketanalysis' ),
				__( 'Confidence', 'marketbasketanalysis' ),
				__( 'Lift', 'marketbasketanalysis' ),
				__( 'Estimated profit', 'marketbasketanalysis' ),
			),
			$rows
		);
		$caveat = esc_html__( 'Profit figures use the store gross-margin assumption. Treat them as a directional estimate, not an accounting figure.', 'marketbasketanalysis' );
		return '<h2>' . esc_html__( 'Scoring assumptions', 'marketbasketanalysis' ) . '</h2>' . $summary
			. '<h2>' . esc_html__( 'Opportunities by estimated profit lift', 'marketbasketanalysis' ) . '</h2>' . $table
			. '<p class="note">' . $caveat . '</p>';
	}

	/**
	 * @param array<string, mixed> $bundle
	 */
	private static function window_html( array $bundle ): string {
		$r = isset( $bundle['window_comparison'] ) && is_array( $bundle['window_comparison'] ) ? $bundle['window_comparison'] : null;
		if ( $r === null ) {
			return '<p class="note">' . esc_html__( 'No data available.', 'marketbasketanalysis' ) . '</p>';
		}
		$base    = isset( $r['base_job'] ) && is_array( $r['base_job'] ) ? $r['base_job'] : null;
		$compare = isset( $r['compare_job'] ) && is_array( $r['compare_job'] ) ? $r['compare_job'] : null;
		if ( $base === null || $compare === null ) {
			return '<p class="note">' . esc_html__( 'Two complete mining jobs are needed to compare windows. Run at least two jobs to populate this report.', 'marketbasketanalysis' ) . '</p>';
		}
		$header = self::html_table(
			array( __( 'Window', 'marketbasketanalysis' ), __( 'Job', 'marketbasketanalysis' ), __( 'Created', 'marketbasketanalysis' ) ),
			array(
				array( __( 'Baseline', 'marketbasketanalysis' ), '#' . self::fmt_int( (int) $base['seq'] ), (string) $base['created_at'] ),
				array( __( 'Comparison', 'marketbasketanalysis' ), '#' . self::fmt_int( (int) $compare['seq'] ), (string) $compare['created_at'] ),
			)
		);
		$rows   = array();
		foreach ( (array) $r['rows'] as $row ) {
			$rows[] = array(
				(string) $row['antecedent_name'],
				(string) $row['consequent_name'],
				self::fmt_pct_nullable( $row['base_support'] ),
				self::fmt_lift_nullable( $row['base_lift'] ),
				self::fmt_pct_nullable( $row['compare_support'] ),
				self::fmt_lift_nullable( $row['compare_lift'] ),
				self::fmt_lift_nullable( $row['lift_delta'] ),
			);
		}
		$table = self::html_table(
			array(
				__( 'Antecedent', 'marketbasketanalysis' ),
				__( 'Consequent', 'marketbasketanalysis' ),
				__( 'Base support', 'marketbasketanalysis' ),
				__( 'Base lift', 'marketbasketanalysis' ),
				__( 'Compare support', 'marketbasketanalysis' ),
				__( 'Compare lift', 'marketbasketanalysis' ),
				__( 'Lift delta', 'marketbasketanalysis' ),
			),
			$rows
		);
		return '<h2>' . esc_html__( 'Compared windows', 'marketbasketanalysis' ) . '</h2>' . $header
			. '<h2>' . esc_html__( 'Pair affinity across windows', 'marketbasketanalysis' ) . '</h2>' . $table;
	}

	// ─── Small HTML helpers ──────────────────────────────────────────────

	private static function metric_card( string $label, string $value ): string {
		return '<div class="metric"><div class="label">' . self::esc( $label ) . '</div><div class="value">' . self::esc( $value ) . '</div></div>';
	}

	/**
	 * @param array<int, string>          $headers
	 * @param array<int, array<int, string>> $rows
	 */
	private static function html_table( array $headers, array $rows ): string {
		$head = '';
		foreach ( $headers as $h ) {
			$head .= '<th>' . self::esc( $h ) . '</th>';
		}
		if ( $rows === array() ) {
			$body = '<tr><td colspan="' . count( $headers ) . '" class="empty">'
				. esc_html__( 'No rows in this report yet.', 'marketbasketanalysis' ) . '</td></tr>';
		} else {
			$body = '';
			foreach ( $rows as $row ) {
				$cells = '';
				foreach ( $row as $cell ) {
					$cells .= '<td>' . self::esc( $cell ) . '</td>';
				}
				$body .= '<tr>' . $cells . '</tr>';
			}
		}
		return '<table><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table>';
	}

	/** HTML-escape a value for safe interpolation into the print document. */
	private static function esc( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
	}

	private static function fmt_int( int $value ): string {
		return number_format_i18n( $value );
	}

	private static function fmt_money( float $value, string $currency ): string {
		$currency = $currency === '' ? 'USD' : $currency;
		return $currency . ' ' . number_format_i18n( $value, 2 );
	}

	private static function fmt_pct( float $fraction ): string {
		return number_format_i18n( $fraction * 100, 2 ) . '%';
	}

	private static function fmt_pct_nullable( $fraction ): string {
		if ( $fraction === null ) {
			return __( 'n/a', 'marketbasketanalysis' );
		}
		return self::fmt_pct( (float) $fraction );
	}

	private static function fmt_lift_nullable( $lift ): string {
		if ( $lift === null ) {
			return __( 'n/a', 'marketbasketanalysis' );
		}
		return number_format_i18n( (float) $lift, 2 );
	}

	// ─── Small numeric helpers (CSV) ─────────────────────────────────────

	/** Plain (locale-neutral) numeric string for a CSV cell. */
	private static function num( float $value, int $decimals = 2 ): string {
		return number_format( $value, $decimals, '.', '' );
	}

	private static function nullable_num( $value, int $decimals ): string {
		if ( $value === null ) {
			return '';
		}
		return self::num( (float) $value, $decimals );
	}
}
