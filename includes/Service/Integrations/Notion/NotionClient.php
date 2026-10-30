<?php
/**
 * Thin REST wrapper around the Notion API (v1).
 *
 * Endpoints used:
 *   - oauth/token            (token exchange)
 *   - pages                  (create new page)
 *   - blocks/{id}/children   (list + replace page content)
 *
 * Notion's API requires a Notion-Version header; we pin to a known
 * supported version so server-side rolling updates don't surprise us.
 * Every outbound call passes a 10s timeout to match the Shopify TS
 * port's connector quality bar.
 *
 * Ported from packages/shopify/app/services/notion/NotionClient.ts.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Integrations\Notion;

defined( 'ABSPATH' ) || exit;

final class NotionClient {

	private const BASE           = 'https://api.notion.com/v1';
	private const NOTION_VERSION = '2022-06-28';
	private const TIMEOUT_S      = 10;

	/**
	 * Exchange an OAuth authorization code for an access token.
	 * Notion uses Basic auth (client_id:client_secret) on the token call.
	 *
	 * @return array{access_token:string,workspace_id:string,workspace_name?:string,bot_id?:string}|\WP_Error
	 */
	public function oauth_token( string $client_id, string $client_secret, string $code, string $redirect_uri ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth header (RFC 7617) required by the Notion OAuth token endpoint, not obfuscation.
		$basic    = base64_encode( $client_id . ':' . $client_secret );
		$response = wp_remote_post(
			self::BASE . '/oauth/token',
			array(
				'timeout' => self::TIMEOUT_S,
				'headers' => array(
					'Authorization'  => 'Basic ' . $basic,
					'Content-Type'   => 'application/json',
					'Notion-Version' => self::NOTION_VERSION,
					'Accept'         => 'application/json',
				),
				'body'    => (string) wp_json_encode(
					array(
						'grant_type'   => 'authorization_code',
						'code'         => $code,
						'redirect_uri' => $redirect_uri,
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			return new \WP_Error( 'notion_oauth_http', 'Notion OAuth token exchange returned HTTP ' . $status );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['access_token'] ) || empty( $body['workspace_id'] ) ) {
			return new \WP_Error( 'notion_oauth_decode', 'Notion OAuth response missing access_token or workspace_id' );
		}
		return $body;
	}

	/**
	 * Create a child page under `parent_page_id`. The page is initialised
	 * with the given title plus any starter blocks the caller passes in.
	 *
	 * @param array<int,array<string,mixed>> $children
	 * @return array{page_id:string,url:?string}|\WP_Error
	 */
	public function create_page( string $access_token, string $parent_page_id, string $title, array $children = array() ) {
		$body     = array(
			'parent'     => array(
				'type'    => 'page_id',
				'page_id' => $parent_page_id,
			),
			'properties' => array(
				'title' => array(
					'title' => array(
						array(
							'type' => 'text',
							'text' => array( 'content' => $title ),
						),
					),
				),
			),
			'children'   => $children,
		);
		$response = wp_remote_post(
			self::BASE . '/pages',
			array(
				'timeout' => self::TIMEOUT_S,
				'headers' => $this->headers( $access_token ),
				'body'    => (string) wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 || ! is_array( $decoded ) || empty( $decoded['id'] ) ) {
			return new \WP_Error( 'notion_pages_create', 'Notion pages.create failed: HTTP ' . $status );
		}
		return array(
			'page_id' => (string) $decoded['id'],
			'url'     => isset( $decoded['url'] ) ? (string) $decoded['url'] : null,
		);
	}

	/**
	 * Replace a page's content. Notion does not offer a single "replace"
	 * primitive, so we (a) read the existing top-level blocks, (b) delete
	 * them, (c) append the new ones. This is rate-limit heavy on large
	 * pages; the MBA pages we manage stay under 50 blocks so it's
	 * acceptable.
	 *
	 * @param array<int,array<string,mixed>> $children
	 */
	public function replace_page_content( string $access_token, string $page_id, array $children ) {
		$list = wp_remote_get(
			self::BASE . '/blocks/' . rawurlencode( $page_id ) . '/children?page_size=100',
			array(
				'timeout' => self::TIMEOUT_S,
				'headers' => $this->headers( $access_token ),
			)
		);
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$list_status = (int) wp_remote_retrieve_response_code( $list );
		if ( $list_status < 200 || $list_status >= 300 ) {
			return new \WP_Error( 'notion_blocks_list', 'Notion blocks.list failed: HTTP ' . $list_status );
		}
		$list_body = json_decode( (string) wp_remote_retrieve_body( $list ), true );
		$results   = ( is_array( $list_body ) && isset( $list_body['results'] ) && is_array( $list_body['results'] ) )
			? $list_body['results']
			: array();
		foreach ( $results as $block ) {
			if ( ! is_array( $block ) || empty( $block['id'] ) ) {
				continue;
			}
			// Don't fail the whole sync over one block delete; Notion
			// sometimes 404s a block mid-traversal under concurrent edits.
			wp_remote_request(
				self::BASE . '/blocks/' . rawurlencode( (string) $block['id'] ),
				array(
					'method'  => 'DELETE',
					'timeout' => self::TIMEOUT_S,
					'headers' => $this->headers( $access_token ),
				)
			);
		}
		if ( $children === array() ) {
			return true;
		}
		$append = wp_remote_request(
			self::BASE . '/blocks/' . rawurlencode( $page_id ) . '/children',
			array(
				'method'  => 'PATCH',
				'timeout' => self::TIMEOUT_S,
				'headers' => $this->headers( $access_token ),
				'body'    => (string) wp_json_encode( array( 'children' => $children ) ),
			)
		);
		if ( is_wp_error( $append ) ) {
			return $append;
		}
		$append_status = (int) wp_remote_retrieve_response_code( $append );
		if ( $append_status < 200 || $append_status >= 300 ) {
			return new \WP_Error( 'notion_blocks_append', 'Notion blocks.append failed: HTTP ' . $append_status );
		}
		return true;
	}

	/**
	 * @return array<string,string>
	 */
	private function headers( string $access_token ): array {
		return array(
			'Authorization'  => 'Bearer ' . $access_token,
			'Content-Type'   => 'application/json',
			'Notion-Version' => self::NOTION_VERSION,
			'Accept'         => 'application/json',
		);
	}

	/**
	 * Convenience: a paragraph block.
	 *
	 * @return array<string,mixed>
	 */
	public static function paragraph_block( string $text ): array {
		return array(
			'object'    => 'block',
			'type'      => 'paragraph',
			'paragraph' => array(
				'rich_text' => array(
					array(
						'type' => 'text',
						'text' => array( 'content' => $text ),
					),
				),
			),
		);
	}

	/**
	 * Convenience: a heading_2 block.
	 *
	 * @return array<string,mixed>
	 */
	public static function heading_block( string $text ): array {
		return array(
			'object'    => 'block',
			'type'      => 'heading_2',
			'heading_2' => array(
				'rich_text' => array(
					array(
						'type' => 'text',
						'text' => array( 'content' => $text ),
					),
				),
			),
		);
	}
}
