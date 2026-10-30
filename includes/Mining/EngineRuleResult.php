<?php
/**
 * Engine output: a list of rules plus a metrics block.
 *
 * Each rule is represented as an associative array for ease of
 * serialization into wp_mbawoo_rules. We don't use a value object per
 * rule because the typical run emits thousands of rules and PHP
 * object allocation overhead becomes measurable.
 *
 * Rule shape:
 *   [
 *     'antecedent'      => int[],   // item IDs (size 1..3)
 *     'consequent_id'   => int,
 *     'support'         => float,
 *     'confidence'      => float,
 *     'lift'            => float,
 *   ]
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

final class EngineRuleResult {

	/**
	 * @param array<int, array{antecedent: int[], consequent_id: int, support: float, confidence: float, lift: float}> $rules
	 */
	public function __construct(
		public readonly array $rules,
		public readonly MiningMetrics $metrics
	) {}
}
