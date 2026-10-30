<?php
/**
 * Schema definition for the checkout A/B conversion-attribution table
 * (wp_mbawoo_reports_checkout_assembly_conversion) -- #10 Phase 3 follow-up.
 *
 * One row per order that joined back to a CheckoutAssemblyEvent
 * (treatment or control). Written by the woocommerce_thankyou hook
 * after order placement. (store_id, cart_id, order_id) is unique so
 * a duplicate fire of the hook doesn't double-attribute.
 *
 * Columns:
 *   conversion_id           BIGINT UNSIGNED  Surrogate primary key.
 *   store_id                INT UNSIGNED     Multisite scope (0 on single store).
 *   cart_id                 VARCHAR(64)      Cart id we bucketed on.
 *   arm_id                  VARCHAR(16)      "treatment" or "control".
 *   order_id                BIGINT UNSIGNED  WC order post id.
 *   converted_at            DATETIME         UTC timestamp.
 *   line_item_value_delta   DECIMAL(12,2)    Sum of matched line totals.
 *
 * Indexes:
 *   uniq_store_cart_order   — idempotency on hook replay.
 *   store_arm_converted     — per-arm conversion-rate aggregation.
 *   store_converted         — date-range scans.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class CheckoutAssemblyConversionTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_checkout_assembly_conversion (
			conversion_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			store_id INT UNSIGNED NOT NULL DEFAULT 0,
			cart_id VARCHAR(64) NOT NULL,
			arm_id VARCHAR(16) NOT NULL,
			order_id BIGINT UNSIGNED NOT NULL,
			converted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			line_item_value_delta DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			PRIMARY KEY (conversion_id),
			UNIQUE KEY uniq_store_cart_order (store_id, cart_id, order_id),
			KEY store_arm_converted (store_id, arm_id, converted_at),
			KEY store_converted (store_id, converted_at)
		) {$charset_collate};";
	}
}
