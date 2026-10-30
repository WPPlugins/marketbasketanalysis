<?php
/**
 * Notion OAuth install flow.
 *
 * Notion does not require PKCE; we still pass a `state` param for
 * CSRF defense, identical to the Linear/HubSpot pattern. The optional
 * `parent_page_id` is captured up front (via the admin Connect form)
 * so the four initial MBA pages can be created at install time.
 *
 * Ported from packages/shopify/app/services/notion/oauth.server.ts.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Integrations\Notion;

use MarketBasketAnalysis\WooCommerce\Service\Integrations\ConnectionRepository;
use MarketBasketAnalysis\WooCommerce\Service\Integrations\OAuthState;

defined( 'ABSPATH' ) || exit;

final class NotionOAuth {

	public const AUTHORIZE_URL = 'https://api.notion.com/v1/oauth/authorize';

	private ConnectionRepository $repo;
	private NotionClient $client;

	public function __construct( ConnectionRepository $repo, ?NotionClient $client = null ) {
		$this->repo   = $repo;
		$this->client = $client ?? new NotionClient();
	}

	/**
	 * @return array{url:string,state:string}
	 */
	public function build_auth_url( string $client_id, string $redirect_uri, int $store_id, ?string $parent_page_id = null ): array {
		$state  = OAuthState::mint(
			ConnectionRepository::PROVIDER_NOTION,
			array(
				'store_id'       => $store_id,
				'redirect_uri'   => $redirect_uri,
				'parent_page_id' => $parent_page_id,
			)
		);
		$params = array(
			'client_id'     => $client_id,
			'redirect_uri'  => $redirect_uri,
			'response_type' => 'code',
			'owner'         => 'user',
			'state'         => $state,
		);
		return array(
			'url'   => self::AUTHORIZE_URL . '?' . http_build_query( $params ),
			'state' => $state,
		);
	}

	/**
	 * Complete the OAuth flow. Returns a WP_Error on any failure so the
	 * REST callback can convert to a 4xx + admin redirect.
	 *
	 * @return array{connection_id:int,workspace_id:string,store_id:int,parent_page_id:?string}|\WP_Error
	 */
	public function complete_install(
		string $code,
		string $state,
		string $client_id,
		string $client_secret,
		string $redirect_uri
	) {
		$payload = OAuthState::consume( ConnectionRepository::PROVIDER_NOTION, $state );
		if ( $payload === null ) {
			return new \WP_Error( 'notion_state_invalid', 'Invalid or expired Notion OAuth state' );
		}
		if ( ( $payload['redirect_uri'] ?? '' ) !== $redirect_uri ) {
			return new \WP_Error( 'notion_redirect_mismatch', 'Notion redirect URI mismatch' );
		}
		$token_resp = $this->client->oauth_token( $client_id, $client_secret, $code, $redirect_uri );
		if ( is_wp_error( $token_resp ) ) {
			return $token_resp;
		}
		$access       = isset( $token_resp['access_token'] ) ? (string) $token_resp['access_token'] : '';
		$workspace_id = isset( $token_resp['workspace_id'] ) ? (string) $token_resp['workspace_id'] : '';
		if ( $access === '' || $workspace_id === '' ) {
			return new \WP_Error( 'notion_oauth_incomplete', 'Notion OAuth response missing access_token or workspace_id' );
		}
		$store_id       = isset( $payload['store_id'] ) ? (int) $payload['store_id'] : 0;
		$parent_page_id = isset( $payload['parent_page_id'] ) && $payload['parent_page_id'] !== ''
			? (string) $payload['parent_page_id']
			: null;
		$workspace_name = isset( $token_resp['workspace_name'] ) ? (string) $token_resp['workspace_name'] : '';
		$bot_id         = isset( $token_resp['bot_id'] ) ? (string) $token_resp['bot_id'] : '';

		$metadata = array(
			'workspace_id'   => $workspace_id,
			'workspace_name' => $workspace_name,
			'bot_id'         => $bot_id,
			'parent_page_id' => $parent_page_id,
			'page_links'     => array(),
		);

		$cid = $this->repo->upsert(
			ConnectionRepository::PROVIDER_NOTION,
			$store_id,
			$workspace_id,
			$access,
			null,
			'',
			null,
			$metadata
		);
		if ( $cid === 0 ) {
			return new \WP_Error( 'notion_persist_failed', 'Notion OAuth persist failed' );
		}
		return array(
			'connection_id'  => $cid,
			'workspace_id'   => $workspace_id,
			'store_id'       => $store_id,
			'parent_page_id' => $parent_page_id,
		);
	}
}
