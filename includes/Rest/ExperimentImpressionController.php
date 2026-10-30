<?php
/**
 * REST controller: POST /marketbasketanalysis/v1/experiment/impression.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Rest;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Service\Experiment\Catalog;
use MarketBasketAnalysis\WooCommerce\Service\Experiment\Conversion;
use MarketBasketAnalysis\WooCommerce\Service\Experiment\Experiment;
use MarketBasketAnalysis\WooCommerce\Service\Experiment\Tracking;

/**
 * The storefront FBT widget calls this once per exposure while an
 * fbt_recs experiment is running, to record an impression for the
 * shopper's arm.
 *
 * Auth is a nonce BOUND TO THE SHOPPER SESSION. The session id is read
 * server-side from the httpOnly mbawoo_fbt_session cookie (never from
 * the request body), and the nonce the page hands the beacon is minted
 * for the action "mbawoo_fbt_impression|<session id>". The permission
 * callback recomputes that action from the cookie and verifies the
 * nonce against it, so a nonce scraped from one storefront page is
 * useless without the matching session cookie, and a request can only
 * ever write impressions for the session that sent it.
 *
 * The session-bound nonce travels in the X-MBAWOO-Nonce header, NOT
 * X-WP-Nonce: core's rest_cookie_check_errors() verifies any X-WP-Nonce
 * against the generic `wp_rest` action and rejects the request (403)
 * before a route permission callback runs. The beacon still sends the
 * page's `wp_rest` nonce as X-WP-Nonce so core keeps a logged-in
 * shopper's identity for the request (without it, core resets the
 * current user to 0 and the session-bound nonce, minted for that
 * logged-in user, would never verify).
 *
 * The arm is computed server-side from (experiment_id, session_id); we
 * never trust the client to send it, because that would let a shopper
 * (or a bot) fake conversion lift by flipping arms in the browser.
 *
 * Body:
 *   {
 *     trigger_product_id: int,           // PDP anchor product
 *     recommended_ids:    int[]|null,    // products the widget showed
 *   }
 *
 * Mirrors the Shopify FBT app-proxy impression write and the WC
 * Rest\RationaleImpressionController. Returns the assigned arm so the
 * widget can decide whether to render (treatment) or suppress (control)
 * the recommendations on the very first exposure if it asks before
 * rendering; the server-side render also computes the same arm so the
 * two never disagree.
 */
final class ExperimentImpressionController {

	public const ROUTE = '/experiment/impression';

	/** Nonce action prefix; the full action appends "|<session id>". */
	public const NONCE_ACTION_PREFIX = 'mbawoo_fbt_impression|';

	/** Request header carrying the session-bound nonce. */
	public const NONCE_HEADER = 'X-MBAWOO-Nonce';

	/**
	 * The session-bound nonce action for $session_id. Used by the
	 * storefront (FbtShortcode::enqueue_beacon, to mint) and by
	 * check_permissions() (to verify).
	 */
	public static function nonce_action( string $session_id ): string {
		return self::NONCE_ACTION_PREFIX . $session_id;
	}

	/**
	 * Validate a raw FBT session id. The storefront mints it with
	 * wp_generate_uuid4(), so only the canonical 36-char UUID shape is
	 * accepted; anything else returns ''. Lowercased for a stable nonce
	 * action.
	 */
	public static function sanitize_session_id( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $raw ) ) {
			return '';
		}
		return $raw;
	}

	/**
	 * The shopper's FBT session id from the httpOnly session cookie, or
	 * '' when the cookie is absent or not in the expected format.
	 */
	public static function session_id_from_cookie(): string {
		if ( ! isset( $_COOKIE[ Conversion::SESSION_COOKIE ] ) || ! is_string( $_COOKIE[ Conversion::SESSION_COOKIE ] ) ) {
			return '';
		}
		return self::sanitize_session_id( sanitize_text_field( wp_unslash( $_COOKIE[ Conversion::SESSION_COOKIE ] ) ) );
	}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			RestApi::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'check_permissions' ),
			)
		);
	}

	/**
	 * Session-bound nonce auth: the session id comes from the httpOnly
	 * cookie, and the X-MBAWOO-Nonce header must verify against
	 * "mbawoo_fbt_impression|<that session id>". 403 otherwise.
	 */
	public function check_permissions( \WP_REST_Request $request ): bool|\WP_Error {
		$session_id = self::session_id_from_cookie();
		$nonce      = (string) $request->get_header( self::NONCE_HEADER );
		if ( '' === $session_id || '' === $nonce || ! wp_verify_nonce( $nonce, self::nonce_action( $session_id ) ) ) {
			return new \WP_Error(
				'mbawoo_forbidden',
				'Impression request is not bound to this shopper session.',
				array( 'status' => 403 )
			);
		}
		return true;
	}

	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return new \WP_REST_Response( array( 'error' => 'invalid_body' ), 400 );
		}

		// The session is the cookie's, verified in check_permissions();
		// any session_id in the body is ignored.
		$session_id         = self::session_id_from_cookie();
		$trigger_product_id = isset( $body['trigger_product_id'] ) ? (int) $body['trigger_product_id'] : 0;
		$recommended_ids    = array();
		if ( isset( $body['recommended_ids'] ) && is_array( $body['recommended_ids'] ) ) {
			foreach ( $body['recommended_ids'] as $rec_id ) {
				$rec_id = (int) $rec_id;
				if ( $rec_id > 0 ) {
					$recommended_ids[] = $rec_id;
				}
			}
		}

		if ( '' === $session_id ) {
			return new \WP_REST_Response( array( 'error' => 'missing_session_id' ), 400 );
		}
		if ( $trigger_product_id <= 0 ) {
			return new \WP_REST_Response( array( 'error' => 'invalid_product_id' ), 400 );
		}

		global $wpdb;
		$experiments = new Experiment( $wpdb );
		$running     = $experiments->get_running( Catalog::SURFACE_FBT_RECS );
		if ( null === $running ) {
			// No experiment is running, so there is nothing to record.
			// 200 with recorded=false keeps the widget happy.
			return new \WP_REST_Response(
				array(
					'ok'       => true,
					'recorded' => false,
					'arm'      => Experiment::ARM_TREATMENT,
				),
				200
			);
		}

		$arm = Experiment::assign_arm(
			(int) $running['experiment_id'],
			$session_id,
			(int) $running['traffic_split_pct']
		);

		$tracking = new Tracking( $wpdb );
		$recorded = $tracking->record_impression(
			array(
				'experiment_id'           => (int) $running['experiment_id'],
				'session_id'              => $session_id,
				'trigger_product_id'      => $trigger_product_id,
				'arm_id'                  => $arm,
				'recommended_product_ids' => $recommended_ids,
			)
		);

		return new \WP_REST_Response(
			array(
				'ok'       => true,
				'recorded' => $recorded,
				'arm'      => $arm,
			),
			201
		);
	}
}
