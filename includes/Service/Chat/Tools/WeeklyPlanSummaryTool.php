<?php
/**
 * "weekly_plan_summary" chat tool.
 *
 * Returns the cached weekly plan structure for prompting. Used when
 * the user asks "what's on my plan this week?"
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Chat\Tools;

defined( 'ABSPATH' ) || exit;

final class WeeklyPlanSummaryTool implements ChatToolInterface {

	public function __construct( private readonly \wpdb $wpdb ) {}

	public function name(): string {
		return 'weekly_plan_summary';
	}

	public function description(): string {
		return 'Return the merchant\'s current cached weekly action plan (week_of + actions).';
	}

	public function input_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => new \stdClass(),
			'required'   => array(),
		);
	}

	public function execute( array $input ): array {
		unset( $input );
		$table = $this->wpdb->prefix . 'mbawoo_reports_weekly_plan';
		$row   = $this->wpdb->get_row(
			"SELECT plan_json, generated_at, is_fallback FROM {$table} LIMIT 1",
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return array(
				'ok'     => true,
				'result' => null,
			);
		}
		$plan = json_decode( (string) $row['plan_json'], true );
		if ( ! is_array( $plan ) ) {
			return array(
				'ok'    => false,
				'error' => 'corrupt plan JSON',
			);
		}
		return array(
			'ok'     => true,
			'result' => array(
				'generated_at' => (string) $row['generated_at'],
				'is_fallback'  => (int) $row['is_fallback'] === 1,
				'plan'         => $plan,
			),
		);
	}
}
