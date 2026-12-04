<?php
/**
 * Batch-inserts mining rules into wp_mbawoo_rules. We use a single
 * multi-row INSERT per chunk (default 500) rather than 500 individual
 * inserts — orders-of-magnitude faster on shared hosts.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Repository;

use MarketBasketAnalysis\WooCommerce\Mining\PairSource;

defined( 'ABSPATH' ) || exit;

final class RuleRepository {

	private const CHUNK_SIZE = 500;

	public function __construct( private readonly \wpdb $wpdb ) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_rules';
	}

	/**
	 * @param array<int, array{
	 *     antecedent: int[],
	 *     consequent_id: int,
	 *     support: float,
	 *     confidence: float,
	 *     lift: float,
	 *     revenue_score?: float,
	 *     source?: string,
	 *     ai_reason?: string,
	 * }> $rules
	 */
	public function insert_for_job( int $job_id, array $rules ): int {
		if ( $rules === array() ) {
			return 0;
		}

		$inserted = 0;
		foreach ( array_chunk( $rules, self::CHUNK_SIZE ) as $chunk ) {
			$placeholders = array();
			$values       = array();
			foreach ( $chunk as $rule ) {
				$antecedent = array_values( array_map( 'intval', $rule['antecedent'] ) );

				// Denormalized single-antecedent id: the sole product_id
				// when the antecedent has exactly one element, else 0.
				// Drives the indexed storefront/REST single-product
				// lookup (KEY job_single_ant) and, by being 0 for
				// multi-item rules, keeps that lookup from leaking
				// multi-item rules onto single-product pages. The 0
				// default in the schema also covers rows that pre-date
				// the column (backfilled by Activator::maybe_upgrade).
				$antecedent_single_id = count( $antecedent ) === 1 ? (int) $antecedent[0] : 0;

				// `source` says where the pair comes from (Mining\PairSource):
				// orders unless the engine marks it as an AI suggestion, which
				// also carries the one-sentence reason.
				$source = PairSource::AI === (string) ( $rule['source'] ?? PairSource::ORDERS ) ? PairSource::AI : PairSource::ORDERS;

				$placeholders[] = '(%d, %s, %d, %d, %f, %f, %f, %f, %s, %s)';
				array_push(
					$values,
					$job_id,
					wp_json_encode( $antecedent ),
					$antecedent_single_id,
					(int) $rule['consequent_id'],
					(float) $rule['support'],
					(float) $rule['confidence'],
					(float) $rule['lift'],
					// revenue_score is HUI-specific; other engines
					// leave it at 0.0. The schema default also covers
					// rows that pre-date the column being added.
					(float) ( $rule['revenue_score'] ?? 0.0 ),
					$source,
					(string) ( $rule['ai_reason'] ?? '' )
				);
			}

			$sql = 'INSERT INTO %i
				(job_id, antecedent_json, antecedent_single_id, consequent_id, support, confidence, lift, revenue_score, source, ai_reason)
				VALUES ' . implode( ', ', $placeholders );

			$result = $this->wpdb->query(
				$this->wpdb->prepare( $sql, array_merge( array( $this->table() ), $values ) )
			);
			if ( is_int( $result ) || is_string( $result ) ) {
				$inserted += (int) $result;
			}
		}

		return $inserted;
	}

	public function delete_for_job( int $job_id ): void {
		$this->wpdb->delete( $this->table(), array( 'job_id' => $job_id ), array( '%d' ) );
	}
}
