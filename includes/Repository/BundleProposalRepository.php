<?php
/**
 * Repository over the bundle-proposal + bundle-proposal-audit tables
 * (wp_mbawoo_reports_bundle_proposal, wp_mbawoo_reports_bundle_proposal_audit).
 *
 * Persists the merchant-reviewable bundle proposals a mining run seeds and
 * the immutable audit trail of their state transitions. The repository is
 * pure data access: the state machine, the legal-transition allow-list, and
 * the "write the audit row in the same operation as the status change" rule
 * all live in Service\Mining\BundleProposalService. The page layer
 * (Admin\BundleProposalsPage) reads through here.
 *
 * WooCommerce equivalent of the BigCommerce db.bundleProposal /
 * db.bundleProposalAudit access in
 * packages/bigcommerce/app/services/promotions/bundleProposal.server.ts. The
 * BC tenant scoping (storeHash on every where) is dropped: a WooCommerce
 * install is single-store.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Repository;

defined( 'ABSPATH' ) || exit;

final class BundleProposalRepository {

	public function __construct( private readonly \wpdb $wpdb ) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_reports_bundle_proposal';
	}

	private function audit_table(): string {
		return $this->wpdb->prefix . 'mbawoo_reports_bundle_proposal_audit';
	}

	/**
	 * Insert a proposal row. discount_type is stored verbatim (the service
	 * normalizes it before calling). product_ids is a JSON int[] string.
	 * Returns the new proposal id, or 0 on failure.
	 *
	 * @param array{
	 *   opportunity_id: int|null,
	 *   product_ids: string,
	 *   proposed_name: string,
	 *   proposed_description?: string|null,
	 *   proposed_sku: string|null,
	 *   discount_type: string,
	 *   discount_value: float,
	 *   est_profit_lift: float|null,
	 *   est_revenue_lift: float|null,
	 *   status: string
	 * } $data
	 */
	public function insert( array $data ): int {
		$columns = array(
			'product_ids'    => array( (string) $data['product_ids'], '%s' ),
			'proposed_name'  => array( (string) $data['proposed_name'], '%s' ),
			'discount_type'  => array( (string) $data['discount_type'], '%s' ),
			'discount_value' => array( (float) $data['discount_value'], '%f' ),
			'status'         => array( (string) $data['status'], '%s' ),
		);

		$insert  = array();
		$formats = array();
		foreach ( $columns as $name => $pair ) {
			$insert[ $name ] = $pair[0];
			$formats[]       = $pair[1];
		}

		// Nullable columns: omit them entirely when null so the column keeps
		// its NULL value rather than being coerced to 0 / ''.
		if ( isset( $data['opportunity_id'] ) && $data['opportunity_id'] !== null ) {
			$insert['opportunity_id'] = (int) $data['opportunity_id'];
			$formats[]                = '%d';
		}
		// B7: an optional description seeded at create time (the promoter may
		// template one). Omitted when null so the column stays NULL.
		if ( isset( $data['proposed_description'] ) && $data['proposed_description'] !== null && $data['proposed_description'] !== '' ) {
			$insert['proposed_description'] = (string) $data['proposed_description'];
			$formats[]                      = '%s';
		}
		if ( isset( $data['proposed_sku'] ) && $data['proposed_sku'] !== null && $data['proposed_sku'] !== '' ) {
			$insert['proposed_sku'] = (string) $data['proposed_sku'];
			$formats[]              = '%s';
		}
		if ( isset( $data['est_profit_lift'] ) && $data['est_profit_lift'] !== null ) {
			$insert['est_profit_lift'] = (float) $data['est_profit_lift'];
			$formats[]                 = '%f';
		}
		if ( isset( $data['est_revenue_lift'] ) && $data['est_revenue_lift'] !== null ) {
			$insert['est_revenue_lift'] = (float) $data['est_revenue_lift'];
			$formats[]                  = '%f';
		}

		$ok = $this->wpdb->insert( $this->table(), $insert, $formats );
		if ( $ok === false ) {
			return 0;
		}
		return (int) $this->wpdb->insert_id;
	}

	/**
	 * Update a proposal's status (and bump updated_at). Returns true when a
	 * row was changed. The audit row is written separately by the service in
	 * the same logical operation; this method only moves the status column.
	 */
	public function update_status( int $proposal_id, string $status ): bool {
		if ( $proposal_id <= 0 ) {
			return false;
		}
		$updated = $this->wpdb->update(
			$this->table(),
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $proposal_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Persist the merchant's EDITED bundle name + description onto a still-open
	 * proposal, so the name AND description the approve / create path uses are
	 * the ones they chose rather than the silently-templated copy (B7). Only
	 * mutates a proposal that is not already enabled / rejected (a terminal
	 * proposal's copy is read-only). A null description clears the column (the
	 * merchant blanked it); a non-null one is trimmed + capped. Returns true
	 * only when a row was actually changed. Mirrors the BC bundle-proposals
	 * "save-bundle-copy" persist (db.bundleProposal.updateMany writing
	 * proposedName + proposedDescription with the status notIn guard).
	 *
	 * @param string[] $not_in Statuses that block the edit (terminal states).
	 */
	public function update_copy( int $proposal_id, string $name, ?string $description, array $not_in ): bool {
		if ( $proposal_id <= 0 || $name === '' ) {
			return false;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $not_in ), '%s' ) );
		$sql          = "UPDATE {$this->table()}
				SET proposed_name = %s, proposed_description = %s, updated_at = %s
				WHERE id = %d AND status NOT IN ({$placeholders})";
		// A blank / null description is stored as SQL NULL (clearing it) rather
		// than an empty string, matching the BC normalizeBundleCopy contract.
		$desc_value = ( $description === null || trim( $description ) === '' )
			? null
			: $this->trim_description( $description );
		$args       = array_merge(
			array( $this->trim_name( $name ), $desc_value, current_time( 'mysql', true ), $proposal_id ),
			$not_in
		);
		$updated    = $this->wpdb->query( $this->wpdb->prepare( $sql, $args ) );
		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Back-compat shim: persist only the edited name (leaving the description
	 * untouched). Kept so existing callers that have no description to save
	 * still work; new callers should use update_copy() to persist both.
	 *
	 * @param string[] $not_in Statuses that block the rename (terminal states).
	 */
	public function update_name( int $proposal_id, string $name, array $not_in ): bool {
		if ( $proposal_id <= 0 || $name === '' ) {
			return false;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $not_in ), '%s' ) );
		$sql          = "UPDATE {$this->table()}
				SET proposed_name = %s, updated_at = %s
				WHERE id = %d AND status NOT IN ({$placeholders})";
		$args         = array_merge(
			array( $this->trim_name( $name ), current_time( 'mysql', true ), $proposal_id ),
			$not_in
		);
		$updated      = $this->wpdb->query( $this->wpdb->prepare( $sql, $args ) );
		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Write one audit row. from_status is the empty string on the initial
	 * "created" row. Returns true on insert.
	 */
	public function insert_audit(
		int $proposal_id,
		string $from_status,
		string $to_status,
		string $actor,
		?string $note
	): bool {
		if ( $proposal_id <= 0 ) {
			return false;
		}
		$data    = array(
			'proposal_id' => $proposal_id,
			'from_status' => $from_status,
			'to_status'   => $to_status,
			'actor'       => $actor !== '' ? $actor : 'system',
		);
		$formats = array( '%d', '%s', '%s', '%s' );
		if ( $note !== null ) {
			$data['note'] = $this->trim_note( $note );
			$formats[]    = '%s';
		}
		$ok = $this->wpdb->insert( $this->audit_table(), $data, $formats );
		return $ok !== false;
	}

	/** Find one proposal by id, or null. */
	public function find( int $proposal_id ): ?array {
		if ( $proposal_id <= 0 ) {
			return null;
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT id, opportunity_id, product_ids, proposed_name, proposed_description, proposed_sku,
					discount_type, discount_value, est_profit_lift, est_revenue_lift,
					status, created_at, updated_at
				 FROM {$this->table()}
				 WHERE id = %d",
				$proposal_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $this->map_proposal( $row ) : null;
	}

	/**
	 * The proposal already seeded for an opportunity, if any. Powers the
	 * promoter's per-opportunity idempotency: a re-run never duplicates a
	 * proposal or resets one a merchant already acted on.
	 */
	public function find_by_opportunity( int $opportunity_id ): ?array {
		if ( $opportunity_id <= 0 ) {
			return null;
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT id, opportunity_id, product_ids, proposed_name, proposed_description, proposed_sku,
					discount_type, discount_value, est_profit_lift, est_revenue_lift,
					status, created_at, updated_at
				 FROM {$this->table()}
				 WHERE opportunity_id = %d
				 LIMIT 1",
				$opportunity_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $this->map_proposal( $row ) : null;
	}

	/**
	 * Newest-first list of proposals (capped) for the admin page. The page
	 * groups by status client-side, matching the BC review route.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_recent( int $limit = 200 ): array {
		$limit = max( 1, min( 500, $limit ) );
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, opportunity_id, product_ids, proposed_name, proposed_description, proposed_sku,
					discount_type, discount_value, est_profit_lift, est_revenue_lift,
					status, created_at, updated_at
				 FROM {$this->table()}
				 ORDER BY created_at DESC, id DESC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[] = $this->map_proposal( $row );
		}
		return $out;
	}

	/**
	 * Audit rows for a set of proposals, oldest first, keyed by proposal id.
	 * One query feeds every card's inline trail.
	 *
	 * @param int[] $proposal_ids
	 * @return array<int, array<int, array{id:int, from_status:string, to_status:string, actor:string, note:string, at:string}>>
	 */
	public function audits_for( array $proposal_ids ): array {
		$ids = array();
		foreach ( $proposal_ids as $id ) {
			$int = (int) $id;
			if ( $int > 0 ) {
				$ids[ $int ] = $int;
			}
		}
		$ids = array_values( $ids );
		if ( $ids === array() ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = "SELECT id, proposal_id, from_status, to_status, actor, note, at
				FROM {$this->audit_table()}
				WHERE proposal_id IN ({$placeholders})
				ORDER BY at ASC, id ASC";
		$rows         = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $ids ), ARRAY_A );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$proposal_id           = (int) $row['proposal_id'];
			$out[ $proposal_id ][] = array(
				'id'          => (int) $row['id'],
				'from_status' => (string) $row['from_status'],
				'to_status'   => (string) $row['to_status'],
				'actor'       => (string) $row['actor'],
				'note'        => isset( $row['note'] ) ? (string) $row['note'] : '',
				'at'          => (string) $row['at'],
			);
		}
		return $out;
	}

	/**
	 * Count of proposals per status, for the page header summary.
	 *
	 * @return array<string, int>
	 */
	public function counts_by_status(): array {
		$rows = $this->wpdb->get_results(
			"SELECT status, COUNT(*) AS total FROM {$this->table()} GROUP BY status",
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['total'];
		}
		return $out;
	}

	/** Trim a free-form note to the column width (255), preserving multibyte. */
	private function trim_note( string $note ): string {
		$note = trim( $note );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $note, 0, 255 );
		}
		return substr( $note, 0, 255 );
	}

	/**
	 * Trim an edited bundle name to the contract cap (120), matching the BC
	 * route's name.slice(0, 120) and the editable-form maxlength. Preserves
	 * multibyte.
	 */
	private function trim_name( string $name ): string {
		$name = trim( $name );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $name, 0, 120 );
		}
		return substr( $name, 0, 120 );
	}

	/**
	 * Trim an edited bundle description to the contract cap (2000), matching
	 * the BC normalizeBundleCopy description.slice(0, 2000) and the
	 * editable-form maxlength. Preserves multibyte.
	 */
	private function trim_description( string $description ): string {
		$description = trim( $description );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $description, 0, 2000 );
		}
		return substr( $description, 0, 2000 );
	}

	/**
	 * Normalize a raw DB row into the typed shape the rest of the code reads.
	 * opportunity_id stays null when the column is NULL (a proposal that
	 * outlived its source opportunity); the lift columns stay null with no
	 * price history.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function map_proposal( array $row ): array {
		return array(
			'id'                   => (int) $row['id'],
			'opportunity_id'       => ( $row['opportunity_id'] === null || $row['opportunity_id'] === '' )
				? null
				: (int) $row['opportunity_id'],
			'product_ids'          => (string) $row['product_ids'],
			'proposed_name'        => (string) $row['proposed_name'],
			'proposed_description' => ( ! array_key_exists( 'proposed_description', $row ) || $row['proposed_description'] === null || $row['proposed_description'] === '' )
				? null
				: (string) $row['proposed_description'],
			'proposed_sku'         => ( $row['proposed_sku'] === null || $row['proposed_sku'] === '' )
				? null
				: (string) $row['proposed_sku'],
			'discount_type'        => (string) $row['discount_type'],
			'discount_value'       => (float) $row['discount_value'],
			'est_profit_lift'      => $row['est_profit_lift'] === null ? null : (float) $row['est_profit_lift'],
			'est_revenue_lift'     => $row['est_revenue_lift'] === null ? null : (float) $row['est_revenue_lift'],
			'status'               => (string) $row['status'],
			'created_at'           => (string) $row['created_at'],
			'updated_at'           => (string) $row['updated_at'],
		);
	}
}
