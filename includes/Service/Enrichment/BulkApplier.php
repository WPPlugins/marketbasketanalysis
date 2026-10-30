<?php
/**
 * Bulk write-back orchestrator for the catalog enrichment service.
 *
 * The single-suggestion apply path (Enricher::apply_by_cache_id) writes one
 * approved field back to the WooCommerce product. This is the "apply
 * selected" layer the admin page wires its checkbox selection to: given a
 * set of cache_ids the merchant ticked, it applies each one and returns an
 * aggregate the page renders in a single notice. WooCommerce port of
 * packages/bigcommerce/app/services/enrichment/bulkApply.server.ts.
 *
 * Best-effort: one suggestion failing (deleted product, expired row) never
 * aborts the batch. Each id is wrapped; failures are counted so the merchant
 * sees "3 applied, 1 already applied, 1 failed". Idempotent: each underlying
 * apply is isApplied-aware, so an already-applied id in the selection is a
 * no-op success rather than a double write. De-dups + caps the id list so a
 * runaway selection cannot fire an unbounded number of product writes.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Enrichment;

defined( 'ABSPATH' ) || exit;

final class BulkApplier {

	/** Hard cap on ids applied in a single bulk action. */
	public const BULK_APPLY_MAX = 50;

	/**
	 * Per-id apply seam. Defaults to Enricher::apply_by_cache_id; tests
	 * inject a stub so the orchestration runs without a DB or LLM. Takes a
	 * cache_id, returns the same shape apply_by_cache_id does.
	 *
	 * @var callable(int):array{ok:bool,already_applied?:bool,error?:string,field_type?:string}
	 */
	private $apply_one;

	/**
	 * @param callable(int):array{ok:bool,already_applied?:bool,error?:string,field_type?:string}|null $apply_one
	 */
	public function __construct( ?callable $apply_one = null ) {
		if ( $apply_one !== null ) {
			$this->apply_one = $apply_one;
		} else {
			global $wpdb;
			$enricher        = new Enricher( $wpdb );
			$this->apply_one = static fn( int $cache_id ): array => $enricher->apply_by_cache_id( $cache_id );
		}
	}

	/**
	 * Apply every selected suggestion. De-dups the id list and caps it at
	 * BULK_APPLY_MAX. Returns an aggregate the admin page maps to a notice.
	 *
	 * @param array<int,int|string> $cache_ids
	 * @return array{
	 *   ok:bool,
	 *   attempted:int,
	 *   applied:int,
	 *   skipped_already_applied:int,
	 *   failed:int,
	 *   reason?:string,
	 * }
	 */
	public function apply_selected( array $cache_ids ): array {
		$base = array(
			'ok'                      => true,
			'attempted'               => 0,
			'applied'                 => 0,
			'skipped_already_applied' => 0,
			'failed'                  => 0,
		);

		$ids = $this->dedupe( $cache_ids );
		if ( $ids === array() ) {
			return array_merge(
				$base,
				array(
					'ok'     => false,
					'reason' => 'no_selection',
				)
			);
		}
		if ( count( $ids ) > self::BULK_APPLY_MAX ) {
			return array_merge(
				$base,
				array(
					'ok'     => false,
					'reason' => 'too_many_selected',
				)
			);
		}

		foreach ( $ids as $cache_id ) {
			++$base['attempted'];
			try {
				$result = ( $this->apply_one )( $cache_id );
			} catch ( \Throwable $e ) {
				++$base['failed'];
				continue;
			}
			if ( $result['ok'] && ! empty( $result['already_applied'] ) ) {
				++$base['skipped_already_applied'];
			} elseif ( $result['ok'] ) {
				++$base['applied'];
			} else {
				++$base['failed'];
			}
		}

		$base['ok'] = $base['failed'] === 0;
		return $base;
	}

	/**
	 * De-dup + coerce the raw id list to positive ints, preserving order.
	 *
	 * @param array<int,int|string> $cache_ids
	 * @return array<int,int>
	 */
	private function dedupe( array $cache_ids ): array {
		$seen = array();
		$out  = array();
		foreach ( $cache_ids as $raw ) {
			$id = (int) $raw;
			if ( $id <= 0 || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = $id;
		}
		return $out;
	}
}
