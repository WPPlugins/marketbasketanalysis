<?php
/**
 * Schema definition for the diagnostic-events table
 * (wp_mbawoo_reports_diagnostic_events).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Engine and config transparency: a structured, append-only record of
 * what happened during a mining run plus system events, surfaced to
 * advanced merchants on the Diagnostics admin page and exportable as a
 * redacted JSON bundle for support. Single-tenant (one store per WC
 * install), so there is no per-store key column; every row belongs to
 * this site.
 *
 * Columns:
 *   id           BIGINT UNSIGNED  Primary key (autoincrement).
 *   event_uid    CHAR(32)         Per-event unique id (dedupe + row key
 *                                  in the admin table / export bundle).
 *   job_id       BIGINT UNSIGNED  Owning mining job (NULL for system
 *                                  events not tied to a run).
 *   ts           DATETIME         UTC timestamp the event was recorded.
 *   category     VARCHAR(16)      mining|webhook|api|llm|promotion|system.
 *   phase        VARCHAR(32)      Run phase (extracting|mining|scoring|
 *                                  persisted|...), NULL for non-phase events.
 *   level        VARCHAR(8)       info|warn|error.
 *   code         VARCHAR(48)      Stable machine code (orders_counted,
 *                                  engine_selected, mined, completed, ...).
 *   message      TEXT             Human-readable one-liner.
 *   detail       LONGTEXT         Redacted JSON detail (emails hashed,
 *                                  size-capped), NULL when there is none.
 *   duration_ms  INT UNSIGNED     Wall-clock for the phase, NULL when N/A.
 *
 * Indexes mirror the BigCommerce DiagnosticEvent model: by ts (newest
 * first for the log), by level (error triage), by (category, ts) (the
 * deep-view category filter). Rolling 30-day retention is enforced by
 * DiagnosticEvents::prune_events(); old rows age out so the table never
 * grows without bound.
 *
 * Loaded from MarketBasketAnalysis\WooCommerce\Setup\Activator::create_tables() so re-activation and
 * the runtime dbDelta upgrade path both pick the schema up.
 */
final class DiagnosticEventsTable {

	/**
	 * Build the CREATE TABLE statement. Static (no constructor / state)
	 * so Activator can call it without owning an instance, matching the
	 * other Database\*Table classes.
	 *
	 * duration_ms is nullable, so it is declared without NOT NULL and
	 * with no DEFAULT; dbDelta backfills NULL for existing rows on an
	 * in-place upgrade. job_id and phase are likewise nullable.
	 */
	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_diagnostic_events (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_uid CHAR(32) NOT NULL,
			job_id BIGINT UNSIGNED NULL,
			ts DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			category VARCHAR(16) NOT NULL DEFAULT 'system',
			phase VARCHAR(32) NULL,
			level VARCHAR(8) NOT NULL DEFAULT 'info',
			code VARCHAR(48) NOT NULL DEFAULT '',
			message TEXT NOT NULL,
			detail LONGTEXT NULL,
			duration_ms INT UNSIGNED NULL,
			PRIMARY KEY (id),
			UNIQUE KEY event_uid (event_uid),
			KEY ts (ts),
			KEY level (level),
			KEY category_ts (category, ts),
			KEY job_id (job_id)
		) {$charset_collate};";
	}
}
