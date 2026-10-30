<?php
/**
 * Mining engine contract. Every engine, sql_pairs, fp_growth,
 * ai_catalog (cold-start), and hui, implements
 * this interface. The runner depends on the interface so engines are
 * interchangeable.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

interface EngineInterface {

	/**
	 * Canonical engine name as stored in wp_mbawoo_jobs.engine.
	 */
	public function name(): string;

	/**
	 * Mine rules for the given job. The engine assumes that the
	 * extractor has already populated whatever intermediate state it
	 * needs (item map + transaction list) — the runner is the only
	 * caller and it sequences extract → mine.
	 */
	public function mine( MiningConfig $cfg, array $transactions ): EngineRuleResult;
}
