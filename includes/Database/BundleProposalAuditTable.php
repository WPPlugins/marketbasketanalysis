<?php
/**
 * Schema definition for the bundle-proposal audit table
 * (wp_mbawoo_reports_bundle_proposal_audit).
 *
 * One immutable row per BundleProposal state transition, written in the
 * SAME operation as the status change (see Service\Mining\BundleProposalService)
 * so a proposal always carries a complete who/when/from->to/note trail. The
 * Bundle Proposals admin page renders these inline under each proposal card.
 *
 * WooCommerce port of the BigCommerce BundleProposalAudit Prisma model
 * (packages/bigcommerce/prisma/schema.prisma); the BC tenant column
 * (storeHash) is dropped for the single-store WooCommerce install.
 *
 * Columns:
 *   id           BIGINT UNSIGNED Surrogate primary key.
 *   proposal_id  BIGINT UNSIGNED The bundle proposal this row audits.
 *   from_status  VARCHAR(16)     The status the proposal left. Empty string
 *                                on the initial "created" row (no prior
 *                                status).
 *   to_status    VARCHAR(16)     The status the proposal entered.
 *   actor        VARCHAR(64)     Who performed the transition: a WP user id
 *                                (stringified) for a merchant action, or
 *                                'system' for a pipeline-created proposal.
 *   note         VARCHAR(255)    Free-form, non-PII note. Nullable.
 *   at           DATETIME        UTC transition timestamp.
 *
 * Indexes:
 *   proposal_at  Inline per-proposal trail read, oldest first.
 *   status_at    By-status windowed audit read.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class BundleProposalAuditTable {

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		return "CREATE TABLE {$prefix}mbawoo_reports_bundle_proposal_audit (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			proposal_id BIGINT UNSIGNED NOT NULL,
			from_status VARCHAR(16) NOT NULL DEFAULT '',
			to_status VARCHAR(16) NOT NULL,
			actor VARCHAR(64) NOT NULL DEFAULT 'system',
			note VARCHAR(255) NULL,
			at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY proposal_at (proposal_id, at),
			KEY status_at (to_status, at)
		) {$charset_collate};";
	}
}
