<?php
/**
 * Persistence helper for autonomous-agent approval drafts.
 *
 * Lives in MarketBasketAnalysis\WooCommerce\Repository to mirror the existing repository layout
 * (FeedTokenRepository, SubstitutionRepository). All writes go through
 * this class so the admin controllers don't need direct wpdb access
 * for routine status transitions.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Repository;

use MarketBasketAnalysis\WooCommerce\Database\AgentApprovalTable;

defined( 'ABSPATH' ) || exit;

final class AgentApprovalRepository {

	/** @var \wpdb */
	private $wpdb;

	private string $table;

	public function __construct( $wpdb ) {
		$this->wpdb  = $wpdb;
		$this->table = AgentApprovalTable::table_name( $wpdb->prefix );
	}

	/**
	 * Insert a new draft. Returns the new approval_id, or 0 on failure.
	 *
	 * @param array<string,mixed> $row
	 */
	public function enqueue( array $row ): int {
		$defaults = array(
			'plan_id'        => '',
			'action_index'   => 0,
			'action_type'    => '',
			'headline'       => '',
			'rationale'      => '',
			'priority'       => 'medium',
			'payload_json'   => '{}',
			'status'         => AgentApprovalTable::STATUS_QUEUED,
			'autonomy_level' => 'assisted',
			'created_at'     => gmdate( 'Y-m-d H:i:s' ),
		);
		$row      = array_merge( $defaults, $row );

		$ok = $this->wpdb->insert(
			$this->table,
			array(
				'plan_id'        => (string) $row['plan_id'],
				'action_index'   => (int) $row['action_index'],
				'action_type'    => (string) $row['action_type'],
				'headline'       => (string) $row['headline'],
				'rationale'      => (string) $row['rationale'],
				'priority'       => (string) $row['priority'],
				'payload_json'   => is_string( $row['payload_json'] ) ? $row['payload_json'] : (string) wp_json_encode( $row['payload_json'] ),
				'status'         => (string) $row['status'],
				'autonomy_level' => (string) $row['autonomy_level'],
				'created_at'     => (string) $row['created_at'],
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( $ok === false ) {
			return 0;
		}
		return (int) $this->wpdb->insert_id;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function list_by_status( string $status, int $limit = 50 ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE status = %s ORDER BY created_at DESC LIMIT %d",
				$status,
				$limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/** @return array<string,mixed>|null */
	public function find( int $approval_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE approval_id = %d",
				$approval_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	public function approve( int $approval_id, int $user_id ): bool {
		return $this->transition( $approval_id, AgentApprovalTable::STATUS_APPROVED, $user_id );
	}

	public function reject( int $approval_id, int $user_id ): bool {
		return $this->transition( $approval_id, AgentApprovalTable::STATUS_REJECTED, $user_id );
	}

	/**
	 * Mark queued rows older than `$age_seconds` as expired. Returns the
	 * number of rows updated. Used by the cron tick so the queue never
	 * grows unbounded.
	 */
	public function expire_stale( int $age_seconds ): int {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 60, $age_seconds ) );
		$count  = (int) $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table}
                 SET status = %s, decided_at = %s
                 WHERE status = %s AND created_at < %s",
				AgentApprovalTable::STATUS_EXPIRED,
				gmdate( 'Y-m-d H:i:s' ),
				AgentApprovalTable::STATUS_QUEUED,
				$cutoff
			)
		);
		return $count;
	}

	/**
	 * Count rows by status. Used by the admin badge.
	 *
	 * @return array<string,int>
	 */
	public function counts_by_status(): array {
		$rows = $this->wpdb->get_results(
			"SELECT status, COUNT(*) AS c FROM {$this->table} GROUP BY status",
			ARRAY_A
		);
		$out  = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$out[ (string) $row['status'] ] = (int) $row['c'];
			}
		}
		return $out;
	}

	/**
	 * Has the agent already queued this (plan_id, action_index)?
	 * Idempotency guard so the cron tick can re-run without duplicating.
	 */
	public function exists( string $plan_id, int $action_index ): bool {
		$found = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table} WHERE plan_id = %s AND action_index = %d",
				$plan_id,
				$action_index
			)
		);
		return $found > 0;
	}

	/**
	 * Return the set of action_index values already queued for this
	 * plan_id. Used by the AutonomousAgent loop to skip per-iteration
	 * `exists()` round-trips -- one query up front, in-memory set
	 * lookups per loop iteration.
	 *
	 * @return array<int,bool> Map from action_index => true for every
	 *                         already-queued row.
	 */
	public function existing_indexes_for_plan( string $plan_id ): array {
		$rows = $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT action_index FROM {$this->table} WHERE plan_id = %s",
				$plan_id
			)
		);
		$set  = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$set[ (int) $r ] = true;
			}
		}
		return $set;
	}

	private function transition( int $approval_id, string $status, int $user_id ): bool {
		$ok = $this->wpdb->update(
			$this->table,
			array(
				'status'     => $status,
				'decided_at' => gmdate( 'Y-m-d H:i:s' ),
				'decided_by' => $user_id,
			),
			array( 'approval_id' => $approval_id ),
			array( '%s', '%s', '%d' ),
			array( '%d' )
		);
		return $ok !== false && (int) $ok > 0;
	}
}
