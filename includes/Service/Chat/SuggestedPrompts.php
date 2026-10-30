<?php
/**
 * Contextual starter prompts shown when the merchant opens a new
 * chat conversation. Up to 5 prompts, picked from the shop's current
 * state:
 *
 *   1. If there are unpushed high-score opportunities, suggest a
 *      review of the top one.
 *   2. If there's a recent bundle forecast alert, suggest a forecast
 *      deep-dive.
 *   3. If a weekly plan exists, surface its "what's on my plan" prompt.
 *   4. Always include at least one generic discovery prompt so a
 *      brand-new shop with no data still sees suggestions.
 *
 * Cheap COUNT/findFirst queries; no LLM call. Latency target: under 200ms.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Chat;

defined( 'ABSPATH' ) || exit;

final class SuggestedPrompts {

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * @return array<int, array{label:string, prompt:string}>
	 */
	public function get_prompts(): array {
		$out = array();

		// 1. Unpushed high-score opportunities.
		$opps  = $this->wpdb->prefix . 'mbawoo_opportunities';
		$score = $this->wpdb->get_var(
			"SELECT MAX(score) FROM {$opps} WHERE status = 'proposed'"
		);
		if ( $score !== null && (float) $score > 0 ) {
			$out[] = array(
				'label'  => 'Top opportunities',
				'prompt' => 'Show me my top 5 unpushed opportunities and explain which one I should push first.',
			);
		}

		// 2. Recent bundle forecast alert.
		$alerts_table = $this->wpdb->prefix . 'mbawoo_reports_bundle_forecast_alert';
		$alert        = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT bundle_id, suggested_action
				 FROM {$alerts_table}
				 WHERE alerted_at >= %s
				 ORDER BY alerted_at DESC
				 LIMIT 1",
				gmdate( 'Y-m-d H:i:s', time() - 7 * 86400 )
			),
			ARRAY_A
		);
		if ( is_array( $alert ) ) {
			$out[] = array(
				'label'  => 'Forecast headroom',
				'prompt' => sprintf(
					'Bundle %s has an active forecast alert (suggested: %s). Forecast the next 14 days and tell me whether to reorder.',
					(string) ( $alert['bundle_id'] ?? '' ),
					(string) ( $alert['suggested_action'] ?? '' )
				),
			);
		}

		// 3. Weekly plan.
		$plan_table = $this->wpdb->prefix . 'mbawoo_reports_weekly_plan';
		$plan       = $this->wpdb->get_var(
			"SELECT store_id FROM {$plan_table} LIMIT 1"
		);
		if ( $plan !== null ) {
			$out[] = array(
				'label'  => "This week's plan",
				'prompt' => "What's on my weekly plan and how should I prioritise it?",
			);
		}

		// 4. Generic fallbacks.
		$generic = array(
			array(
				'label'  => "Mother's Day bundle",
				'prompt' => "What's a good 3-item Mother's Day bundle for new moms based on my recent baskets?",
			),
			array(
				'label'  => 'Top complementary',
				'prompt' => 'Which products in my catalog have the strongest co-purchase signals right now?',
			),
			array(
				'label'  => 'Substitution risk',
				'prompt' => 'Are any of my best-selling products being substituted with cheaper alternatives?',
			),
		);
		foreach ( $generic as $g ) {
			if ( count( $out ) >= 5 ) {
				break;
			}
			$out[] = $g;
		}
		return array_slice( $out, 0, 5 );
	}
}
