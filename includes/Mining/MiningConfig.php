<?php
/**
 * Immutable per-job mining settings. One instance per mining run,
 * resolved from a wp_mbawoo_jobs row at job-start time so that runtime
 * setting changes mid-mine don't pull the rug out from under the
 * engine.
 *
 * Mirrors the Magento module's MiningConfig — same shape so engines
 * can be ported with minimal translation.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

final class MiningConfig {

	public function __construct(
		private readonly int $job_id,
		private readonly int $window_days,
		private readonly int $max_itemset_size,
		private readonly float $min_support,
		private readonly float $min_confidence,
		private readonly float $min_lift,
		private readonly int $max_rules
	) {}

	public function job_id(): int {
		return $this->job_id; }
	public function window_days(): int {
		return $this->window_days; }
	public function max_itemset_size(): int {
		return $this->max_itemset_size; }
	public function min_support(): float {
		return $this->min_support; }
	public function min_confidence(): float {
		return $this->min_confidence; }
	public function min_lift(): float {
		return $this->min_lift; }
	public function max_rules(): int {
		return $this->max_rules; }
}
