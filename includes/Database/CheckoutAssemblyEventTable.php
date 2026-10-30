<?php
/**
 * Schema definition for the per-call checkout assembly telemetry table
 * (wp_mbawoo_reports_checkout_assembly_event) -- #10 Phase 3 follow-up.
 *
 * One row per assemble call (treatment or control). The Experiment
 * service writes a row every time the assemble endpoint is hit;
 * the admin dashboard joins on store_id +
 * created_at to surface impression counts + latency stats; the
 * conversion-tracking handler joins on (store_id, cart_id) to
 * attribute orders.
 *
 * Columns:
 *   event_id            BIGINT UNSIGNED   Surrogate primary key.
 *   store_id            INT UNSIGNED      Multisite scope (0 on single store).
 *   cart_id             VARCHAR(64)       WC cart session id.
 *   session_id          VARCHAR(64)       Optional session id (== cart_id by default).
 *   arm_id              VARCHAR(16)       "treatment" or "control".
 *   tokens_in           INT UNSIGNED      LLM prompt tokens (0 on control / no-LLM).
 *   tokens_out          INT UNSIGNED      LLM completion tokens.
 *   model               VARCHAR(64)       Provider model id ('' on no-LLM).
 *   latency_ms          INT UNSIGNED      Wall-clock duration of the call.
 *   fallback_reason     VARCHAR(64) NULL  null on clean treatment path.
 *   bundle_product_ids  TEXT              JSON array of product ids surfaced.
 *   created_at          DATETIME          UTC timestamp.
 *
 * Indexes:
 *   store_created    — dashboard date range scans.
 *   store_cart       — conversion-tracking join key.
 *   store_arm_created— per-arm impression aggregation.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class CheckoutAssemblyEventTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_checkout_assembly_event (
			event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			store_id INT UNSIGNED NOT NULL DEFAULT 0,
			cart_id VARCHAR(64) NOT NULL,
			session_id VARCHAR(64) NOT NULL DEFAULT '',
			arm_id VARCHAR(16) NOT NULL,
			tokens_in INT UNSIGNED NOT NULL DEFAULT 0,
			tokens_out INT UNSIGNED NOT NULL DEFAULT 0,
			model VARCHAR(64) NOT NULL DEFAULT '',
			latency_ms INT UNSIGNED NOT NULL DEFAULT 0,
			fallback_reason VARCHAR(64) NULL,
			bundle_product_ids TEXT NOT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (event_id),
			KEY store_created (store_id, created_at),
			KEY store_cart (store_id, cart_id),
			KEY store_arm_created (store_id, arm_id, created_at)
		) {$charset_collate};";
	}
}
