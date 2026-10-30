<?php
/**
 * Per-run metrics emitted by an engine. Persisted to wp_mbawoo_jobs so
 * the admin can report "found N rules from M transactions in T ms"
 * after the run.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

final class MiningMetrics {

	public function __construct(
		public readonly int $transactions_analyzed,
		public readonly int $distinct_items,
		public readonly int $candidate_pairs,
		public readonly int $rules_emitted
	) {}
}
