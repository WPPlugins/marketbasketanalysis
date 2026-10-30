<?php
/**
 * REST endpoints for the Wave 3 connector trio (Notion, Salesforce,
 * HubSpot).
 *
 * Ported from the Shopify routes under
 * packages/shopify/app/routes/oauth.{notion,salesforce,hubspot}.tsx and
 * api.{salesforce,hubspot}.webhook.tsx. Notion ships in every build;
 * the Salesforce and HubSpot routes are full build only and are removed
 * from the WordPress.org build by tools/wporg-transform.php.
 *
 * Routes (namespace `marketbasketanalysis/v1`):
 *   GET  /oauth/notion/callback?code=&state=
 *   GET  /oauth/salesforce/callback?code=&state=
 *   GET  /oauth/hubspot/callback?code=&state=
 *   POST /webhook/salesforce
 *   POST /webhook/hubspot
 *
 * Auth lives in each route's permission_callback: an outstanding OAuth
 * state token (non-consuming check; the handler consumes it) for the
 * OAuth callbacks, the X-HubSpot-Signature-v3 HMAC for the HubSpot
 * webhook, and the per-install nonce match for the Salesforce webhook.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Rest;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Observability\Sentry;
use MarketBasketAnalysis\WooCommerce\Service\Integrations\ConnectionRepository;
use MarketBasketAnalysis\WooCommerce\Service\Integrations\Notion\NotionDelivery;
use MarketBasketAnalysis\WooCommerce\Service\Integrations\Notion\NotionOAuth;
use MarketBasketAnalysis\WooCommerce\Service\Integrations\OAuthState;

final class ConnectorIntegrationController {

	public const NAMESPACE = 'marketbasketanalysis/v1';

	public const OPT_NOTION_CLIENT_ID         = 'mbawoo_reports_notion_client_id';
	public const OPT_NOTION_CLIENT_SECRET     = 'mbawoo_reports_notion_client_secret';

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$oauth_args = array(
			'code'  => array(
				'type'     => 'string',
				'required' => true,
			),
			'state' => array(
				'type'     => 'string',
				'required' => true,
			),
		);
		register_rest_route(
			self::NAMESPACE,
			'/oauth/notion/callback',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_notion' ),
				// The OAuth provider redirects the merchant's browser here, so no REST
				// nonce can be attached. The permission callback admits the request
				// only when `state` names an outstanding one-time token minted when the
				// merchant clicked Connect (OAuthState::exists); the handler then
				// consumes it (OAuthState::consume) so it works exactly once.
				'permission_callback' => array( $this, 'check_notion_state' ),
				'args'                => $oauth_args,
			)
		);
	}

	/** Permission callback: outstanding Notion OAuth state (non-consuming). */
	public function check_notion_state( \WP_REST_Request $request ): bool|\WP_Error {
		return OAuthState::check_callback_state( ConnectionRepository::PROVIDER_NOTION, (string) $request->get_param( 'state' ) );
	}


	public static function notion_redirect_uri(): string {
		return rest_url( self::NAMESPACE . '/oauth/notion/callback' );
	}

	/**
	 * Wrap a handler in a Sentry-capturing try/catch. Used by every
	 * OAuth callback + webhook so a single uncaught Throwable bubbles
	 * to Sentry (no-op when DSN unset) instead of leaking the stack
	 * trace through WP's default REST error renderer.
	 *
	 * @param string   $tags_provider Tag value identifying the provider
	 *                                ("notion" / "salesforce" / "hubspot").
	 * @param string   $tags_kind     "oauth" or "webhook".
	 * @param callable $inner         Handler returning WP_REST_Response.
	 */
	private function with_sentry( string $tags_provider, string $tags_kind, callable $inner ): \WP_REST_Response {
		try {
			return $inner();
		} catch ( \Throwable $e ) {
			Sentry::capture_exception(
				$e,
				array(
					'tags' => array(
						'subsystem' => $tags_kind,
						'provider'  => $tags_provider,
					),
				)
			);
			return new \WP_REST_Response( array( 'error' => 'internal_error' ), 500 );
		}
	}

	public function handle_notion( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->with_sentry(
			'notion',
			'oauth',
			function () use ( $request ) {
				return $this->handle_notion_inner( $request );
			}
		);
	}

	private function handle_notion_inner( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$repo  = new ConnectionRepository( $wpdb );
		$oauth = new NotionOAuth( $repo );
		$cid   = (string) get_option( self::OPT_NOTION_CLIENT_ID, '' );
		$sec   = (string) get_option( self::OPT_NOTION_CLIENT_SECRET, '' );
		if ( $cid === '' || $sec === '' ) {
			return new \WP_REST_Response( array( 'error' => 'notion_not_configured' ), 503 );
		}
		$result = $oauth->complete_install(
			(string) $request->get_param( 'code' ),
			(string) $request->get_param( 'state' ),
			$cid,
			$sec,
			self::notion_redirect_uri()
		);
		if ( is_wp_error( $result ) ) {
			return new \WP_REST_Response(
				array(
					'error'   => $result->get_error_code(),
					'message' => $result->get_error_message(),
				),
				400
			);
		}
		// If a parent_page_id was supplied at install time, kick off the
		// four-page bootstrap synchronously so the merchant lands on the
		// admin page with the page links already populated.
		if ( ! empty( $result['parent_page_id'] ) ) {
			( new NotionDelivery( $wpdb, $repo ) )->create_initial_pages(
				$result['store_id'],
				(string) $result['parent_page_id']
			);
		}
		$resp = new \WP_REST_Response( null, 302 );
		$resp->header( 'Location', admin_url( 'admin.php?page=mbawoo-integrations-notion&connected=1' ) );
		return $resp;
	}

}
