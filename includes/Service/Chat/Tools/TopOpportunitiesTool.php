<?php
/**
 * "top_opportunities" chat tool.
 *
 * Reads the highest-scoring proposed opportunities for the shop. The
 * orchestrator's LLM calls this when the user asks "what should I push
 * next?" or "show me my top recommendations."
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Chat\Tools;

defined( 'ABSPATH' ) || exit;

final class TopOpportunitiesTool implements ChatToolInterface {

	public function __construct( private readonly \wpdb $wpdb ) {}

	public function name(): string {
		return 'top_opportunities';
	}

	public function description(): string {
		return 'List the highest-scoring proposed opportunities the merchant has not yet pushed.';
	}

	public function input_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'limit' => array(
					'type'        => 'integer',
					'description' => 'Maximum number of opportunities to return (default 5, max 20).',
					'minimum'     => 1,
					'maximum'     => 20,
				),
			),
			'required'   => array(),
		);
	}

	public function execute( array $input ): array {
		$limit = isset( $input['limit'] ) ? (int) $input['limit'] : 5;
		$limit = max( 1, min( 20, $limit ) );

		$opps  = $this->wpdb->prefix . 'mbawoo_opportunities';
		$rules = $this->wpdb->prefix . 'mbawoo_rules';

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT o.opportunity_id, o.score, o.action, o.estimated_profit,
				        r.confidence, r.lift, r.antecedent_json, r.consequent_id
				 FROM {$opps} o
				 INNER JOIN {$rules} r ON r.rule_id = o.rule_id
				 WHERE o.status = 'proposed'
				 ORDER BY o.score DESC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array(
				'ok'     => true,
				'result' => array(),
			);
		}
		$out = array();
		foreach ( $rows as $r ) {
			$antecedent = json_decode( (string) $r['antecedent_json'], true );
			$out[]      = array(
				'opportunity_id'   => (int) $r['opportunity_id'],
				'action'           => (string) $r['action'],
				'score'            => (float) $r['score'],
				'estimated_profit' => (float) $r['estimated_profit'],
				'confidence'       => (float) $r['confidence'],
				'lift'             => (float) $r['lift'],
				'antecedent'       => is_array( $antecedent ) ? $antecedent : array(),
				'consequent_id'    => (int) $r['consequent_id'],
			);
		}
		return array(
			'ok'     => true,
			'result' => $out,
		);
	}
}
