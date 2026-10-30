<?php
/**
 * Schema definition for the attribution-capture table
 * (wp_mbawoo_reports_attributed_order).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

/**
 * One row per WooCommerce order MarketBasketAnalysis can credit to one
 * of its activated recommendations. Written best-effort by the
 * AttributionCapture worker on the woocommerce_order_status_completed /
 * woocommerce_order_status_processing transitions; never on the hot
 * order-placement path. This is the WooCommerce port of the BigCommerce
 * AttributedOrder Prisma model
 * (packages/bigcommerce/app/services/reporting/attributionCapture.server.ts).
 *
 * It is DISTINCT from the weekly-plan attribution worker
 * (Service\Assistant\AttributionTracker, which credits typed-action
 * executions in wp_mbawoo_reports_weekly_plan_action_execution): this table
 * proves the standing value of the recommendation surface itself, not a
 * single Execute click.
 *
 * Two grounded signals populate it (strongest first), mirroring the
 * BigCommerce matcher:
 *   - "bundle_promotion": the order applied a coupon this app created
 *     from an activated bundle opportunity (the strongest claim: the
 *     shopper received the exact cart discount the app wired).
 *   - "recommended_pair": the order's line items contain BOTH sides of
 *     an ACTIVE opportunity's recommended pair (every antecedent product
 *     plus the consequent product), even with no discount applied.
 *
 * order_id is UNIQUE so a webhook / status-transition replay can never
 * double-count: a second capture for the same order is an idempotent
 * no-op. No customer identifier is ever stored; only the order id, the
 * triggering product ids, and the attributed subtotal.
 *
 * Columns:
 *   id                  BIGINT UNSIGNED Surrogate primary key.
 *   order_id            BIGINT UNSIGNED WC order id (UNIQUE: idempotency).
 *   opportunity_id      BIGINT UNSIGNED Crediting opportunity (0 when the
 *                                       coupon could not be resolved to one).
 *   attribution_type    VARCHAR(32)     'bundle_promotion' | 'recommended_pair'.
 *   revenue             DECIMAL(12,2)   Attributed subtotal in store currency.
 *   currency            VARCHAR(3)       ISO-4217 currency code.
 *   bundle_product_ids  TEXT            JSON int[] of the products that matched.
 *   created_at          DATETIME        UTC capture timestamp.
 *
 * Indexes:
 *   uniq_order            Idempotency on status-transition replay.
 *   type_created          Windowed by-type aggregation for the reports.
 *   opportunity_id        Top-bundle join from the report builder.
 */
final class AttributedOrderTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_attributed_order (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			order_id BIGINT UNSIGNED NOT NULL,
			opportunity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			attribution_type VARCHAR(32) NOT NULL,
			revenue DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			currency VARCHAR(3) NOT NULL DEFAULT 'USD',
			bundle_product_ids TEXT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY uniq_order (order_id),
			KEY type_created (attribution_type, created_at),
			KEY opportunity_id (opportunity_id)
		) {$charset_collate};";
	}
}
