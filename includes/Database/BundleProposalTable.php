<?php
/**
 * Schema definition for the bundle-proposal table
 * (wp_mbawoo_reports_bundle_proposal).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

/**
 * One row per merchant-reviewable bundle proposal. A mining run seeds a
 * pending proposal for every promoted BUNDLE opportunity; the merchant then
 * approves, rejects, or enables it from the Bundle Proposals admin page. The
 * lifecycle is pending -> approved -> draft -> enabled, with rejected as a
 * terminal branch. The state machine + the same-operation audit logging live
 * in Service\Mining\BundleProposalService.
 *
 * WooCommerce port of the BigCommerce BundleProposal Prisma model
 * (packages/bigcommerce/prisma/schema.prisma) and its migration
 * (prisma/migrations/20260709_add_bundle_proposals/migration.sql). The BC
 * model keys every row on storeHash; a WooCommerce install is single-store,
 * so the tenant column is dropped and the surrogate id is the natural key.
 *
 * Columns:
 *   id               BIGINT UNSIGNED Surrogate primary key.
 *   opportunity_id   BIGINT UNSIGNED Source opportunity, nullable. NULL when
 *                                    the proposal outlived the per-run
 *                                    opportunity wipe + re-promote, so a
 *                                    proposal a merchant already acted on is
 *                                    never orphaned by a fresh mining run.
 *   product_ids      TEXT            JSON int[] of the WC product ids that
 *                                    make up the bundle.
 *   proposed_name    VARCHAR(191)    Merchant-facing bundle name, templated
 *                                    at create time from the rule's products.
 *   proposed_description TEXT        Merchant-facing bundle description, the
 *                                    merchant-edited AI / templated copy that
 *                                    goes live with the bundle. Nullable; NULL
 *                                    until copy is drafted + saved, so an
 *                                    untouched proposal keeps the templated
 *                                    name with no description. Added in v0.12.0
 *                                    (B7): the description is now persisted +
 *                                    used, not just previewed.
 *   proposed_sku     VARCHAR(64)     Optional merchant-facing SKU. Nullable;
 *                                    coupon-based bundles do not mint a SKU,
 *                                    kept for forward-compat with a catalog
 *                                    bundle product.
 *   discount_type    VARCHAR(16)     'percent' | 'fixed'.
 *   discount_value   DECIMAL(12,4)   Percent (0..100) when 'percent';
 *                                    currency amount when 'fixed'.
 *   est_profit_lift  DECIMAL(14,4)   Estimated monthly profit lift copied
 *                                    from the source opportunity. Nullable
 *                                    when no price history was available.
 *   est_revenue_lift DECIMAL(14,4)   Estimated monthly revenue lift, copied
 *                                    the same way. Nullable.
 *   status           VARCHAR(16)     pending | approved | draft | enabled |
 *                                    rejected. Defaults to pending.
 *   created_at       DATETIME        UTC create timestamp.
 *   updated_at       DATETIME        UTC last-transition timestamp.
 *
 * Indexes:
 *   status            Group-by-status read on the admin page.
 *   opportunity_id    Idempotency lookup from the promoter (one proposal per
 *                     opportunity).
 */
final class BundleProposalTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_bundle_proposal (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			opportunity_id BIGINT UNSIGNED NULL,
			product_ids TEXT NOT NULL,
			proposed_name VARCHAR(191) NOT NULL DEFAULT '',
			proposed_description TEXT NULL,
			proposed_sku VARCHAR(64) NULL,
			discount_type VARCHAR(16) NOT NULL DEFAULT 'percent',
			discount_value DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
			est_profit_lift DECIMAL(14,4) NULL,
			est_revenue_lift DECIMAL(14,4) NULL,
			status VARCHAR(16) NOT NULL DEFAULT 'pending',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY status (status),
			KEY opportunity_id (opportunity_id)
		) {$charset_collate};";
	}
}
