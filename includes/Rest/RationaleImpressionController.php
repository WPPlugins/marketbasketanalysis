<?php
/**
 * REST controller: POST /marketbasketanalysis/v1/rationale/impression.
 *
 * Storefront widget calls this once per PDP render that actually
 * displayed a rationale (#12 Phase 2B multi-platform parity). Auth
 * shares the Bearer-token model in MarketBasketAnalysis\WooCommerce\Rest\RestApi::check_auth.
 *
 * Body:
 *   {
 *     session_id:     string,        // storefront session id
 *     product_a_id:   int,           // anchor product
 *     product_b_id:   int,           // recommended product
 *     sentence:       string,        // what the shopper saw
 *     locale:         string|null,   // BCP 47 primary tag
 *   }
 *
 * The arm assignment is computed server-side from session_id; we
 * never trust the client to send it because that would let any
 * merchant fake conversion lift by flipping arms in the browser.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Rest;

use MarketBasketAnalysis\WooCommerce\Service\Rationale\Experiment;
use MarketBasketAnalysis\WooCommerce\Service\Rationale\PromptBuilder;

defined( 'ABSPATH' ) || exit;

final class RationaleImpressionController {

	public const ROUTE = '/rationale/impression';

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$auth = new RestApi();
		register_rest_route(
			RestApi::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $auth, 'check_auth' ),
			)
		);
	}

	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return new \WP_REST_Response(
				array(
					'error'   => 'invalid_body',
					'message' => 'Body must be JSON object',
				),
				400
			);
		}

		$session_id   = isset( $body['session_id'] ) ? trim( (string) $body['session_id'] ) : '';
		$product_a_id = isset( $body['product_a_id'] ) ? (int) $body['product_a_id'] : 0;
		$product_b_id = isset( $body['product_b_id'] ) ? (int) $body['product_b_id'] : 0;
		$sentence     = isset( $body['sentence'] ) ? trim( (string) $body['sentence'] ) : '';
		$locale_in    = isset( $body['locale'] ) ? (string) $body['locale'] : '';

		if ( '' === $session_id ) {
			return new \WP_REST_Response( array( 'error' => 'missing_session_id' ), 400 );
		}
		if ( $product_a_id <= 0 || $product_b_id <= 0 ) {
			return new \WP_REST_Response( array( 'error' => 'invalid_product_id' ), 400 );
		}
		if ( '' === $sentence ) {
			return new \WP_REST_Response( array( 'error' => 'missing_sentence' ), 400 );
		}

		$arm    = Experiment::assign_arm( $session_id );
		$locale = PromptBuilder::resolve_locale( $locale_in );

		global $wpdb;
		$ok = $wpdb->insert(
			$wpdb->prefix . 'mbawoo_rationale_impression',
			array(
				'session_id'   => $session_id,
				'product_a_id' => $product_a_id,
				'product_b_id' => $product_b_id,
				'arm_id'       => $arm,
				'locale'       => $locale,
				'sentence'     => $sentence,
				'impressed_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
		);

		if ( false === $ok ) {
			return new \WP_REST_Response(
				array(
					'error'   => 'insert_failed',
					'message' => (string) $wpdb->last_error,
				),
				500
			);
		}

		return new \WP_REST_Response(
			array(
				'ok'     => true,
				'arm'    => $arm,
				'locale' => $locale,
			),
			201
		);
	}
}
