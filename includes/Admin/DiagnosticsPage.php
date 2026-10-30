<?php
/**
 * Diagnostics admin page: engine and config transparency.
 *
 * A support-and-trust surface that shows a merchant exactly what the
 * engine did. Three things live here:
 *
 *   1. Run details, the EFFECTIVE config of the latest mining run (the
 *      engine that ran and why it changed, the thresholds, the data scope,
 *      the timing, the status / error).
 *   2. The diagnostic event log, the structured record of what happened
 *      during runs plus system events. Every row's detail is already
 *      PII-redacted at write time.
 *   3. Export, a downloadable redacted JSON bundle (the latest job's
 *      config plus the recent events) a merchant can hand to support.
 *
 * Views (see TransparencyAccess):
 *   basic  the latest run's details, a recent-events summary (last 20),
 *          and the Export button.
 *   deep   the full filterable event log (level + category filters via
 *          GET query params) with per-event redacted detail.
 *   Export is always available; it is a support aid and the detail is
 *   already redacted.
 *
 * Mirrors packages/bigcommerce/app/routes/app.diagnostics.tsx, adapted to
 * the WordPress admin-page + admin-post + $wpdb conventions.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Diagnostics\DiagnosticEvents;
use MarketBasketAnalysis\WooCommerce\Diagnostics\TransparencyAccess;

defined( 'ABSPATH' ) || exit;

final class DiagnosticsPage {

	public const SLUG = 'mbawoo-diagnostics';

	/** Nonce action protecting the redacted-JSON export download. */
	public const EXPORT_NONCE  = 'mbawoo_diagnostics_export';
	public const EXPORT_ACTION = 'mbawoo_diagnostics_export';

	/** Number of events shown in the basic (summary) view. */
	private const SUMMARY_LIMIT = 20;

	/** Number of events loaded for the deep (full-log) view and the export. */
	private const DEEP_LIMIT = 200;

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 64 );
		// Export streams a file download, so it runs through admin-post
		// (not the page render) to set the Content-Disposition header
		// cleanly before any admin chrome is output.
		add_action( 'admin_post_' . self::EXPORT_ACTION, array( $this, 'handle_export' ) );
	}

	public function register_menu(): void {
		// Ordering is handled centrally by
		// AdminMenu::relocate_mbawoo_submenu() at priority 9999; this page is
		// added to that grouping map under "Insights".
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Diagnostics', 'marketbasketanalysis' ),
			__( 'MBA: Diagnostics', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	private function store(): DiagnosticEvents {
		global $wpdb;
		return new DiagnosticEvents( $wpdb );
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		$store  = $this->store();
		$access = TransparencyAccess::for_site();

		// Best-effort retention prune so old events age out; never blocks
		// the page (prune_events swallows its own failures).
		$store->prune_events();

		$deep = $access->deep();

		// Deep view applies the GET filters over the larger window; the
		// basic view just renders the first SUMMARY_LIMIT rows. Filters are
		// read-only GET params (no nonce needed for a read), validated by
		// the store's allowlist when applied.
		$filter_level    = $deep ? $this->read_filter( 'level', DiagnosticEvents::LEVEL_INFO, DiagnosticEvents::LEVEL_WARN, DiagnosticEvents::LEVEL_ERROR ) : '';
		$filter_category = $deep ? $this->read_filter(
			'category',
			DiagnosticEvents::CATEGORY_MINING,
			DiagnosticEvents::CATEGORY_WEBHOOK,
			DiagnosticEvents::CATEGORY_API,
			DiagnosticEvents::CATEGORY_LLM,
			DiagnosticEvents::CATEGORY_PROMOTION,
			DiagnosticEvents::CATEGORY_SYSTEM
		) : '';

		$query = array( 'limit' => $deep ? self::DEEP_LIMIT : self::SUMMARY_LIMIT );
		if ( $deep && $filter_level !== '' ) {
			$query['level'] = $filter_level;
		}
		if ( $deep && $filter_category !== '' ) {
			$query['category'] = $filter_category;
		}
		$events = $store->query_events( $query );

		$latest_job = $this->latest_job_row();

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';

		echo '<h1>' . esc_html__( 'MarketBasketAnalysis: Diagnostics', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'See exactly what the engine did: the effective config of your latest run, the diagnostic event log, and a downloadable bundle you can share with support. Customer data stays out: every event detail is redacted when it is recorded.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_DIAGNOSTICS, __( 'About diagnostics', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		$this->render_export_button();
		$this->render_run_details( $latest_job, $store );

		if ( $deep ) {
			$this->render_deep_log( $events, $filter_level, $filter_category );
		} else {
			$this->render_basic_log( $events );
		}

		echo '</div>';
	}

	/**
	 * Read and validate a GET filter against an allowlist of values. Any
	 * value outside the allowlist (or absent) returns '' (no filter).
	 */
	private function read_filter( string $key, string ...$allowed ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change; value is allowlisted below.
		$raw = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ) : '';
		return in_array( $raw, $allowed, true ) ? $raw : '';
	}

	/** The Export button: a nonce-protected admin-post GET that downloads the bundle. */
	private function render_export_button(): void {
		$url = wp_nonce_url(
			add_query_arg( 'action', self::EXPORT_ACTION, admin_url( 'admin-post.php' ) ),
			self::EXPORT_NONCE
		);
		echo '<p style="margin:1em 0 1.5em;display:flex;align-items:center;gap:0.75em;flex-wrap:wrap;">';
		echo '<a class="button button-primary" href="' . esc_url( $url ) . '">';
		esc_html_e( 'Export diagnostics (JSON)', 'marketbasketanalysis' );
		echo '</a>';
		echo '<span class="description">' . esc_html__( 'Downloads the latest run config plus the recent redacted events.', 'marketbasketanalysis' ) . '</span>';
		echo '</p>';
	}

	/**
	 * Render the effective config of the latest mining run. Reads the raw
	 * job row (so the values shown are exactly what the engine used) and
	 * the engine_fallback diagnostic (if any) so the panel can explain WHY
	 * the engine changed.
	 *
	 * @param array<string, mixed>|null $job
	 */
	private function render_run_details( ?array $job, DiagnosticEvents $store ): void {
		echo '<h2>' . esc_html__( 'Latest run', 'marketbasketanalysis' ) . '</h2>';

		if ( $job === null ) {
			echo '<p class="description">' . esc_html__( 'No mining runs yet. Run a job from the Jobs page to populate the run details and the event log.', 'marketbasketanalysis' ) . '</p>';
			return;
		}

		$job_id          = (int) $job['job_id'];
		$fallback        = $store->latest_by_code( 'engine_fallback', $job_id );
		$fallback_reason = '';
		if ( is_array( $fallback ) && isset( $fallback['detail'] ) && is_string( $fallback['detail'] ) ) {
			$decoded = json_decode( $fallback['detail'], true );
			if ( is_array( $decoded ) && isset( $decoded['reason'] ) && is_string( $decoded['reason'] ) ) {
				$fallback_reason = $decoded['reason'];
			}
		}

		$rows = array(
			__( 'Job', 'marketbasketanalysis' )            => sprintf( '#%d', $job_id ),
			__( 'Status', 'marketbasketanalysis' )         => (string) ( $job['status'] ?? '' ),
			__( 'Engine', 'marketbasketanalysis' )         => (string) ( $job['engine'] ?? '' ),
			__( 'Window (days)', 'marketbasketanalysis' )  => (string) (int) ( $job['window_days'] ?? 0 ),
			__( 'Min support', 'marketbasketanalysis' )    => (string) ( $job['min_support'] ?? '' ),
			__( 'Min confidence', 'marketbasketanalysis' ) => (string) ( $job['min_confidence'] ?? '' ),
			__( 'Min lift', 'marketbasketanalysis' )       => (string) ( $job['min_lift'] ?? '' ),
			__( 'Max itemset size', 'marketbasketanalysis' ) => (string) (int) ( $job['max_itemset_size'] ?? 0 ),
			__( 'Max rules', 'marketbasketanalysis' )      => (string) (int) ( $job['max_rules'] ?? 0 ),
			__( 'Transactions analyzed', 'marketbasketanalysis' ) => (string) (int) ( $job['transactions_analyzed'] ?? 0 ),
			__( 'Rules emitted', 'marketbasketanalysis' )  => (string) (int) ( $job['rules_emitted'] ?? 0 ),
			__( 'Runtime (ms)', 'marketbasketanalysis' )   => (string) (int) ( $job['runtime_ms'] ?? 0 ),
			__( 'Started', 'marketbasketanalysis' )        => (string) ( $job['started_at'] ?? '' ),
			__( 'Finished', 'marketbasketanalysis' )       => (string) ( $job['finished_at'] ?? '' ),
		);

		echo '<table class="widefat striped" style="max-width:680px;">';
		echo '<tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr>';
			echo '<th scope="row" style="width:200px;">' . esc_html( (string) $label ) . '</th>';
			echo '<td>' . esc_html( $value === '' ? '-' : $value ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody>';
		echo '</table>';

		$error_message = (string) ( $job['error_message'] ?? '' );
		if ( $error_message !== '' ) {
			echo '<p style="margin-top:0.75em;"><strong>' . esc_html__( 'Error:', 'marketbasketanalysis' ) . '</strong> ' . esc_html( $error_message ) . '</p>';
		}
		if ( $fallback_reason !== '' ) {
			echo '<p style="margin-top:0.75em;"><strong>' . esc_html__( 'Engine changed:', 'marketbasketanalysis' ) . '</strong> ' . esc_html( $fallback_reason ) . '</p>';
		}
	}

	/**
	 * Basic recent-events summary (the view when the deep log is not
	 * available).
	 *
	 * @param list<array<string, mixed>> $events
	 */
	private function render_basic_log( array $events ): void {
		echo '<h2 style="margin-top:1.5em;">' . esc_html__( 'Recent events', 'marketbasketanalysis' ) . '</h2>';
		if ( $events === array() ) {
			echo '<p class="description">' . esc_html__( 'No diagnostic events yet.', 'marketbasketanalysis' ) . '</p>';
		} else {
			$this->render_events_table( $events, false );
		}
	}

	/**
	 * Deep full filterable log with per-event detail. Filters are
	 * applied at query time; this renders the filter controls (a GET form)
	 * and the table.
	 *
	 * @param list<array<string, mixed>> $events
	 */
	private function render_deep_log( array $events, string $filter_level, string $filter_category ): void {
		echo '<h2 style="margin-top:1.5em;">' . esc_html(
			sprintf(
				/* translators: %d: number of diagnostic events shown */
				__( 'Event log (%d)', 'marketbasketanalysis' ),
				count( $events )
			)
		) . '</h2>';

		// Filter controls. A plain GET form keeps the chosen filters in the
		// URL (shareable, back-button-safe) and needs no nonce because it
		// changes no state.
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" style="margin-bottom:1em;display:flex;gap:0.5em;flex-wrap:wrap;align-items:center;">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';

		echo '<label for="mbawoo-diag-level" class="screen-reader-text">' . esc_html__( 'Filter by level', 'marketbasketanalysis' ) . '</label>';
		echo '<select id="mbawoo-diag-level" name="level">';
		$this->render_option( '', __( 'All levels', 'marketbasketanalysis' ), $filter_level );
		$this->render_option( DiagnosticEvents::LEVEL_INFO, __( 'Info', 'marketbasketanalysis' ), $filter_level );
		$this->render_option( DiagnosticEvents::LEVEL_WARN, __( 'Warn', 'marketbasketanalysis' ), $filter_level );
		$this->render_option( DiagnosticEvents::LEVEL_ERROR, __( 'Error', 'marketbasketanalysis' ), $filter_level );
		echo '</select>';

		echo '<label for="mbawoo-diag-category" class="screen-reader-text">' . esc_html__( 'Filter by category', 'marketbasketanalysis' ) . '</label>';
		echo '<select id="mbawoo-diag-category" name="category">';
		$this->render_option( '', __( 'All categories', 'marketbasketanalysis' ), $filter_category );
		$this->render_option( DiagnosticEvents::CATEGORY_MINING, __( 'Mining', 'marketbasketanalysis' ), $filter_category );
		$this->render_option( DiagnosticEvents::CATEGORY_WEBHOOK, __( 'Webhook', 'marketbasketanalysis' ), $filter_category );
		$this->render_option( DiagnosticEvents::CATEGORY_API, __( 'API', 'marketbasketanalysis' ), $filter_category );
		$this->render_option( DiagnosticEvents::CATEGORY_LLM, __( 'LLM', 'marketbasketanalysis' ), $filter_category );
		$this->render_option( DiagnosticEvents::CATEGORY_PROMOTION, __( 'Promotion', 'marketbasketanalysis' ), $filter_category );
		$this->render_option( DiagnosticEvents::CATEGORY_SYSTEM, __( 'System', 'marketbasketanalysis' ), $filter_category );
		echo '</select>';

		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'marketbasketanalysis' ) . '</button>';
		echo '</form>';

		if ( $events === array() ) {
			echo '<p class="description">' . esc_html__( 'No diagnostic events match the current filters.', 'marketbasketanalysis' ) . '</p>';
			return;
		}
		$this->render_events_table( $events, true );
	}

	private function render_option( string $value, string $label, string $current ): void {
		printf(
			'<option value="%s"%s>%s</option>',
			esc_attr( $value ),
			selected( $value, $current, false ),
			esc_html( $label )
		);
	}

	/**
	 * Render the events table. When $with_detail is true (deep view) the
	 * phase, duration, and a collapsible redacted-detail row are shown.
	 *
	 * @param list<array<string, mixed>> $events
	 */
	private function render_events_table( array $events, bool $with_detail ): void {
		echo '<table class="widefat striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Time', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Level', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Category', 'marketbasketanalysis' ) . '</th>';
		if ( $with_detail ) {
			echo '<th>' . esc_html__( 'Phase', 'marketbasketanalysis' ) . '</th>';
		}
		echo '<th>' . esc_html__( 'Code', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Message', 'marketbasketanalysis' ) . '</th>';
		if ( $with_detail ) {
			echo '<th style="text-align:right;">' . esc_html__( 'Duration', 'marketbasketanalysis' ) . '</th>';
		}
		echo '</tr></thead>';
		echo '<tbody>';

		foreach ( $events as $event ) {
			$detail      = isset( $event['detail'] ) && is_string( $event['detail'] ) ? $event['detail'] : '';
			$duration_ms = $event['duration_ms'];
			echo '<tr>';
			echo '<td>' . esc_html( (string) ( $event['ts'] ?? '' ) ) . '</td>';
			echo '<td>' . wp_kses( $this->level_badge( (string) ( $event['level'] ?? 'info' ) ), Kses::allowed() ) . '</td>';
			echo '<td>' . esc_html( (string) ( $event['category'] ?? '' ) ) . '</td>';
			if ( $with_detail ) {
				$phase = (string) ( $event['phase'] ?? '' );
				echo '<td>' . esc_html( $phase === '' ? '-' : $phase ) . '</td>';
			}
			echo '<td><code>' . esc_html( (string) ( $event['code'] ?? '' ) ) . '</code></td>';
			echo '<td>' . esc_html( (string) ( $event['message'] ?? '' ) ) . '</td>';
			if ( $with_detail ) {
				echo '<td style="text-align:right;">' . esc_html( $duration_ms === null ? '-' : $duration_ms . 'ms' ) . '</td>';
			}
			echo '</tr>';

			if ( $with_detail && $detail !== '' && $detail !== 'null' ) {
				$colspan = 7;
				// Pretty-print the already-redacted JSON for readability.
				$decoded = json_decode( $detail, true );
				$pretty  = ( null !== $decoded || 'null' === $detail )
					? (string) wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
					: $detail;
				echo '<tr><td colspan="' . (int) $colspan . '" style="padding:0;">';
				echo '<details style="margin:0 0 0.25em;"><summary style="cursor:pointer;padding:0.35em 0.5em;color:#2271b1;">' . esc_html__( 'Detail', 'marketbasketanalysis' ) . '</summary>';
				echo '<pre style="margin:0;padding:0.75em 1em;background:#f6f7f9;border:1px solid #e6e8f0;border-radius:6px;overflow-x:auto;white-space:pre-wrap;word-break:break-word;font-size:12px;">' . esc_html( $pretty ) . '</pre>';
				echo '</details>';
				echo '</td></tr>';
			}
		}

		echo '</tbody>';
		echo '</table>';
	}

	private function level_badge( string $level ): string {
		$palette = array(
			'info'  => array(
				'bg' => '#e0eaff',
				'fg' => '#0d52ff',
			),
			'warn'  => array(
				'bg' => '#fff3d1',
				'fg' => '#7a5b00',
			),
			'error' => array(
				'bg' => '#fbe4e4',
				'fg' => '#a31515',
			),
		);
		$colors  = $palette[ $level ] ?? $palette['info'];
		return sprintf(
			'<span style="display:inline-block;padding:1px 8px;border-radius:999px;background:%s;color:%s;font-size:11px;font-weight:600;text-transform:capitalize;">%s</span>',
			esc_attr( $colors['bg'] ),
			esc_attr( $colors['fg'] ),
			esc_html( $level )
		);
	}

	/**
	 * The latest mining-job row (raw, so the values are exactly what the
	 * engine used). Returns null when there are no jobs.
	 *
	 * @return array<string, mixed>|null
	 */
	private function latest_job_row(): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'mbawoo_jobs';
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i ORDER BY created_at DESC, job_id DESC LIMIT 1',
				$table
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Stream the redacted diagnostics bundle as a JSON file download.
	 * Available to ALL tiers (it is a support aid): the bundle is the
	 * latest job's config plus the recent redacted events. The detail is
	 * already redacted at write time, so this re-exposes nothing. Nonce +
	 * capability gated.
	 */
	public function handle_export(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to export diagnostics.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::EXPORT_NONCE );

		$store  = $this->store();
		$events = $store->query_events( array( 'limit' => self::DEEP_LIMIT ) );

		// Decode each event's redacted detail so the bundle carries real
		// JSON (not an escaped string). The detail is already redacted, so
		// decoding re-exposes nothing.
		$serialized = array();
		foreach ( $events as $event ) {
			$detail       = isset( $event['detail'] ) && is_string( $event['detail'] ) ? json_decode( $event['detail'], true ) : null;
			$serialized[] = array(
				'event_uid'   => (string) ( $event['event_uid'] ?? '' ),
				'job_id'      => isset( $event['job_id'] ) && $event['job_id'] !== null ? (int) $event['job_id'] : null,
				'ts'          => (string) ( $event['ts'] ?? '' ),
				'category'    => (string) ( $event['category'] ?? '' ),
				'phase'       => isset( $event['phase'] ) && $event['phase'] !== null ? (string) $event['phase'] : null,
				'level'       => (string) ( $event['level'] ?? '' ),
				'code'        => (string) ( $event['code'] ?? '' ),
				'message'     => (string) ( $event['message'] ?? '' ),
				'detail'      => $detail,
				'duration_ms' => isset( $event['duration_ms'] ) && $event['duration_ms'] !== null ? (int) $event['duration_ms'] : null,
			);
		}

		$bundle = array(
			'plugin'       => 'marketbasketanalysis-woocommerce',
			'version'      => MBAWOO_VERSION,
			'generated_at' => gmdate( 'c' ),
			'latest_job'   => $this->latest_job_row(),
			'events'       => $serialized,
		);

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="mbawoo-diagnostics.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		// The bundle is machine-readable JSON, not HTML. wp_send_json()
		// encodes it, sends it with the JSON content type, and exits; the
		// Content-Disposition header above makes the browser save it.
		wp_send_json( $bundle, 200, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	}
}
