<?php
/**
 * Diagnostic event store (engine and config transparency).
 *
 * A structured, append-only record of what happened during a mining run
 * plus system events, surfaced to advanced merchants on the Diagnostics
 * admin page and exportable as a redacted JSON bundle for support.
 *
 * Recording is BEST-EFFORT: a diagnostic write must never break the path
 * it observes, so every write is wrapped so it can never throw into the
 * caller (the mining runner). PII discipline matches the rest of the
 * plugin and the BigCommerce build: `detail` is redacted before it is
 * persisted (emails hashed with the house SHA-256 rule, size-capped), so
 * the log carries no raw customer data.
 *
 * Single-tenant: a WooCommerce install is one store, so unlike the
 * BigCommerce model there is no storeHash column or filter; every row
 * belongs to this site.
 *
 * Ported from
 * packages/bigcommerce/app/services/diagnostics/diagnosticEvent.server.ts
 * (recordDiagnosticEvent / redactDetail / queryDiagnosticEvents /
 * pruneDiagnosticEvents), adapted to $wpdb + WordPress conventions.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Diagnostics;

defined( 'ABSPATH' ) || exit;

final class DiagnosticEvents {

	/** Event categories, matching the BigCommerce DiagnosticCategory union. */
	public const CATEGORY_MINING    = 'mining';
	public const CATEGORY_WEBHOOK   = 'webhook';
	public const CATEGORY_API       = 'api';
	public const CATEGORY_LLM       = 'llm';
	public const CATEGORY_PROMOTION = 'promotion';
	public const CATEGORY_SYSTEM    = 'system';

	/** Event levels. */
	public const LEVEL_INFO  = 'info';
	public const LEVEL_WARN  = 'warn';
	public const LEVEL_ERROR = 'error';

	/**
	 * Allowed category set. Anything outside this list is coerced to
	 * 'system' on write so a typo can never widen the vocabulary.
	 *
	 * @var list<string>
	 */
	private const CATEGORIES = array(
		self::CATEGORY_MINING,
		self::CATEGORY_WEBHOOK,
		self::CATEGORY_API,
		self::CATEGORY_LLM,
		self::CATEGORY_PROMOTION,
		self::CATEGORY_SYSTEM,
	);

	/**
	 * Allowed level set. Anything outside this list is coerced to 'info'.
	 *
	 * @var list<string>
	 */
	private const LEVELS = array(
		self::LEVEL_INFO,
		self::LEVEL_WARN,
		self::LEVEL_ERROR,
	);

	/** Rolling retention window, in days, for prune_events(). */
	private const RETENTION_DAYS = 30;

	/**
	 * Detail size cap, in bytes, before the redacted JSON is truncated
	 * into a { truncated: true, raw: ... } wrapper. Matches the
	 * MAX_DETAIL_BYTES constant in the BigCommerce store.
	 */
	private const MAX_DETAIL_BYTES = 8000;

	/** Default and hard ceiling for query_events() result counts. */
	private const DEFAULT_LIMIT = 200;
	private const MAX_LIMIT     = 1000;

	public function __construct( private readonly \wpdb $wpdb ) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_reports_diagnostic_events';
	}

	/**
	 * Best-effort write. NEVER throws into the caller's path: a diagnostic
	 * write failing must not break the mining run it observes, so the
	 * whole body is wrapped in a try/catch that swallows everything.
	 *
	 * $detail is redacted (emails hashed, size-capped) before it is
	 * persisted; pass any serializable structure and trust that no raw
	 * customer data lands in the row.
	 *
	 * @param array{
	 *   category?: string,
	 *   code?: string,
	 *   message?: string,
	 *   level?: string,
	 *   job_id?: int|null,
	 *   phase?: string|null,
	 *   detail?: mixed,
	 *   duration_ms?: int|null
	 * } $args
	 */
	public function record_event( array $args ): void {
		try {
			$category = (string) ( $args['category'] ?? self::CATEGORY_SYSTEM );
			if ( ! in_array( $category, self::CATEGORIES, true ) ) {
				$category = self::CATEGORY_SYSTEM;
			}

			$level = (string) ( $args['level'] ?? self::LEVEL_INFO );
			if ( ! in_array( $level, self::LEVELS, true ) ) {
				$level = self::LEVEL_INFO;
			}

			$job_id = $args['job_id'] ?? null;
			$job_id = ( $job_id === null ) ? null : (int) $job_id;

			$phase = $args['phase'] ?? null;
			$phase = ( $phase === null || $phase === '' ) ? null : (string) $phase;

			$duration_ms = $args['duration_ms'] ?? null;
			$duration_ms = ( $duration_ms === null ) ? null : max( 0, (int) $duration_ms );

			$detail = $this->redact_detail( $args['detail'] ?? null );

			// Column order + format mirror the values array below so $wpdb
			// builds a fully-prepared INSERT (no string interpolation of
			// user-influenced data into SQL).
			$data    = array(
				'event_uid'   => $this->new_event_uid(),
				'job_id'      => $job_id,
				'ts'          => current_time( 'mysql', true ),
				'category'    => $category,
				'phase'       => $phase,
				'level'       => $level,
				'code'        => mb_substr( (string) ( $args['code'] ?? '' ), 0, 48 ),
				'message'     => (string) ( $args['message'] ?? '' ),
				'detail'      => $detail,
				'duration_ms' => $duration_ms,
			);
			$formats = array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' );

			$this->wpdb->insert( $this->table(), $data, $formats );
		} catch ( \Throwable $e ) {
			// Diagnostics must never break the observed path. Swallow.
			unset( $e );
		}
	}

	/**
	 * Make a detail value safe to persist: JSON round-trip to guarantee
	 * serializability, replace any email-looking substring with the house
	 * SHA-256 hash, and cap the size so a huge error body cannot bloat the
	 * row. Returns null when there is nothing to store (so the column
	 * stays NULL), matching redactDetail() in the BigCommerce store.
	 *
	 * @param mixed $detail
	 */
	public function redact_detail( $detail ): ?string {
		if ( $detail === null ) {
			return null;
		}

		$json = wp_json_encode( $detail );
		if ( ! is_string( $json ) || $json === 'null' ) {
			return null;
		}

		$scrubbed = $this->scrub_emails( $json );

		if ( strlen( $scrubbed ) > self::MAX_DETAIL_BYTES ) {
			// Truncated JSON is no longer parseable, so wrap the raw text
			// in a small valid envelope instead of storing broken JSON.
			$wrapped = wp_json_encode(
				array(
					'truncated' => true,
					'raw'       => substr( $scrubbed, 0, self::MAX_DETAIL_BYTES ),
				)
			);
			return is_string( $wrapped ) ? $wrapped : null;
		}

		return $scrubbed;
	}

	/**
	 * Replace every email-looking substring in a string with a stable
	 * hashed token ("email_<first 12 hex of sha256(lowercased email)>"),
	 * matching the house PII rule used across the plugin and the
	 * BigCommerce hashEmail() helper.
	 */
	private function scrub_emails( string $text ): string {
		$pattern = '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/';
		$result  = preg_replace_callback(
			$pattern,
			static function ( array $m ): string {
				return 'email_' . substr( hash( 'sha256', strtolower( $m[0] ) ), 0, 12 );
			},
			$text
		);
		// preg_replace_callback returns null on failure; fall back to the
		// original text so a regex backtrack limit never drops the row.
		return is_string( $result ) ? $result : $text;
	}

	/**
	 * List events for the Diagnostics page, newest first. Every filter is
	 * applied through $wpdb->prepare so no caller value reaches SQL
	 * unbound. `detail` is already redacted at write time.
	 *
	 * @param array{
	 *   level?: string,
	 *   category?: string,
	 *   job_id?: int,
	 *   since?: string,
	 *   limit?: int
	 * } $filters
	 *
	 * @return list<array<string, mixed>>
	 */
	public function query_events( array $filters = array() ): array {
		$where  = array();
		$params = array();

		if ( isset( $filters['level'] ) && in_array( (string) $filters['level'], self::LEVELS, true ) ) {
			$where[]  = 'level = %s';
			$params[] = (string) $filters['level'];
		}
		if ( isset( $filters['category'] ) && in_array( (string) $filters['category'], self::CATEGORIES, true ) ) {
			$where[]  = 'category = %s';
			$params[] = (string) $filters['category'];
		}
		if ( isset( $filters['job_id'] ) && (int) $filters['job_id'] > 0 ) {
			$where[]  = 'job_id = %d';
			$params[] = (int) $filters['job_id'];
		}
		if ( isset( $filters['since'] ) && (string) $filters['since'] !== '' ) {
			$where[]  = 'ts >= %s';
			$params[] = (string) $filters['since'];
		}

		$limit = isset( $filters['limit'] ) ? (int) $filters['limit'] : self::DEFAULT_LIMIT;
		$limit = max( 1, min( self::MAX_LIMIT, $limit ) );

		$table     = $this->table();
		$where_sql = $where === array() ? '' : ' WHERE ' . implode( ' AND ', $where );

		// $table is built from $wpdb->prefix (trusted) plus a static
		// suffix; the WHERE clause uses only %s/%d placeholders, and the
		// LIMIT is a sanitized int. Assemble the SQL then prepare it.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted prefix; all dynamic values are %s/%d placeholders prepared below.
		$sql      = "SELECT id, event_uid, job_id, ts, category, phase, level, code, message, detail, duration_ms
			FROM {$table}{$where_sql}
			ORDER BY ts DESC, id DESC
			LIMIT %d";
		$params[] = $limit;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql uses only placeholders; values bound here.
		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $params ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Rolling retention: delete events older than the 30-day window.
	 * Best-effort (returns 0 on any failure). Called from the Diagnostics
	 * page load so old rows age out without a dedicated cron entry.
	 *
	 * @return int Number of rows deleted (0 on failure).
	 */
	public function prune_events(): int {
		try {
			$cutoff  = gmdate( 'Y-m-d H:i:s', time() - ( self::RETENTION_DAYS * DAY_IN_SECONDS ) );
			$table   = $this->table();
			$deleted = $this->wpdb->query(
				$this->wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted prefix; cutoff is a %s placeholder.
					"DELETE FROM {$table} WHERE ts < %s",
					$cutoff
				)
			);
			return is_numeric( $deleted ) ? (int) $deleted : 0;
		} catch ( \Throwable $e ) {
			unset( $e );
			return 0;
		}
	}

	/**
	 * The most recent event carrying a given code (optionally for one
	 * job). Used by the Diagnostics page to pull the engine_fallback
	 * reason for the latest run so the effective-config panel can explain
	 * WHY the engine changed. Returns null when none matches.
	 *
	 * @return array<string, mixed>|null
	 */
	public function latest_by_code( string $code, ?int $job_id = null ): ?array {
		$table   = $this->table();
		$params  = array( $code );
		$job_sql = '';
		if ( $job_id !== null && $job_id > 0 ) {
			$job_sql  = ' AND job_id = %d';
			$params[] = $job_id;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted prefix; code/job_id are placeholders.
		$sql = "SELECT id, event_uid, job_id, ts, category, phase, level, code, message, detail, duration_ms
			FROM {$table}
			WHERE code = %s{$job_sql}
			ORDER BY ts DESC, id DESC
			LIMIT 1";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql uses only placeholders; values bound here.
		$row = $this->wpdb->get_row( $this->wpdb->prepare( $sql, $params ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * 32-char hex event id. Prefers wp_generate_uuid4() (dashes stripped);
	 * falls back to a hashed random+time when the UUID helper is missing
	 * (very old WP), so record_event() never depends on a single source.
	 */
	private function new_event_uid(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return str_replace( '-', '', wp_generate_uuid4() );
		}
		return substr( hash( 'sha256', uniqid( (string) wp_rand(), true ) ), 0, 32 );
	}
}
