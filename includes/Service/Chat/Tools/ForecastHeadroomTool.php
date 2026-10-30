<?php
/**
 * "forecast_headroom" chat tool.
 *
 * Returns recent bundle forecast rows + active alerts so the LLM can
 * answer "do I have enough stock to push bundle X for another 14 days?"
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Chat\Tools;

defined( 'ABSPATH' ) || exit;

final class ForecastHeadroomTool implements ChatToolInterface {

	public function __construct( private readonly \wpdb $wpdb ) {}

	public function name(): string {
		return 'forecast_headroom';
	}

	public function description(): string {
		return 'Return the most recent bundle inventory forecasts and any active forecast alerts.';
	}

	public function input_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'limit' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 25,
				),
			),
			'required'   => array(),
		);
	}

	public function execute( array $input ): array {
		$limit = isset( $input['limit'] ) ? (int) $input['limit'] : 5;
		$limit = max( 1, min( 25, $limit ) );

		$forecasts = $this->wpdb->prefix . 'mbawoo_reports_bundle_forecast';
		$alerts    = $this->wpdb->prefix . 'mbawoo_reports_bundle_forecast_alert';

		$forecast_rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$forecasts}
				 ORDER BY generated_at DESC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		$alert_rows    = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$alerts}
				 ORDER BY alerted_at DESC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		return array(
			'ok'     => true,
			'result' => array(
				'forecasts' => is_array( $forecast_rows ) ? $forecast_rows : array(),
				'alerts'    => is_array( $alert_rows ) ? $alert_rows : array(),
			),
		);
	}
}
