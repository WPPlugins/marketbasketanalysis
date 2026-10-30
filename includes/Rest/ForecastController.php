<?php
/**
 * REST controller for GET /marketbasketanalysis/v1/forecast/bundle-inventory.
 *
 * Ported from packages/shopify/app/routes/api.v1.forecast.bundle-inventory.tsx.
 * Auth shares the Bearer-token model in MarketBasketAnalysis\WooCommerce\Rest\RestApi::check_auth.
 *
 * Query params:
 *   bundleId  (required) opaque bundle identifier.
 *   horizon   (optional, default 30, 1..365) forecast horizon days.
 *   force     (optional, "1" to bypass the 24h cache).
 *
 * Response 200:
 *   {
 *     bundleId:     string,
 *     forecast:     ForecastResult,
 *     cached:       bool,
 *     forecastedAt: ISO-8601 string
 *   }
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Rest;

use MarketBasketAnalysis\WooCommerce\Observability\Sentry;
use MarketBasketAnalysis\WooCommerce\Service\Forecast\Forecaster;

defined( 'ABSPATH' ) || exit;

final class ForecastController {

	public const ROUTE = '/forecast/bundle-inventory';

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$auth = new RestApi();
		register_rest_route(
			RestApi::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $auth, 'check_auth' ),
				'args'                => array(
					'bundleId' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'horizon'  => array(
						'type'              => 'integer',
						'required'          => false,
						'sanitize_callback' => static fn ( $v ) => (int) $v,
					),
					'force'    => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$bundle_id = (string) $request->get_param( 'bundleId' );
		if ( '' === $bundle_id ) {
			return new \WP_REST_Response(
				array( 'error' => 'bundleId query param is required' ),
				400
			);
		}
		$horizon = (int) ( $request->get_param( 'horizon' ) ?? 30 );
		if ( $horizon < 1 || $horizon > 365 ) {
			return new \WP_REST_Response(
				array( 'error' => 'horizon must be between 1 and 365' ),
				400
			);
		}
		$force = '1' === (string) $request->get_param( 'force' );

		global $wpdb;
		try {
			$forecaster = new Forecaster( $wpdb );
			$result     = $forecaster->forecast_bundle(
				array(
					'store_id'     => 0,
					'bundle_id'    => $bundle_id,
					'horizon_days' => $horizon,
					'force'        => $force,
				)
			);
		} catch ( \Throwable $e ) {
			Sentry::capture_exception(
				$e,
				array(
					'tags' => array(
						'subsystem' => 'rest',
						'endpoint'  => 'forecast',
					),
				)
			);
			return new \WP_REST_Response(
				array( 'error' => $e->getMessage() ),
				400
			);
		}

		return new \WP_REST_Response(
			array(
				'bundleId'     => $bundle_id,
				'forecast'     => $result['forecast'],
				'cached'       => (bool) $result['cached'],
				'forecastedAt' => gmdate( 'c', strtotime( (string) $result['forecasted_at'] . ' UTC' ) ?: time() ),
			),
			200
		);
	}
}
