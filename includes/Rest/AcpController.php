<?php
/**
 * ACP (Agentic Commerce Protocol) REST surface.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Rest;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Repository\ApiKeyRepository;
use MarketBasketAnalysis\WooCommerce\Repository\SubstitutionRepository;

/**
 * Exposes ACP-shaped recommendation + substitution endpoints under the
 * `marketbasketanalysis/acp/v1` REST namespace so AI shopping agents that speak ACP can
 * consume the merchant's mined data with the SAME contract the Shopify
 * app serves at /api/acp/v1/* (see
 * packages/shopify/app/routes/api.acp.v1.*). One agent contract works
 * across both platforms.
 *
 * Resolves at:
 *   GET /wp-json/marketbasketanalysis/acp/v1/recommendations
 *   GET /wp-json/marketbasketanalysis/acp/v1/substitutions
 *
 * The companion discovery document at /.well-known/agentic-commerce is
 * served by AcpDiscovery (it cannot live under /wp-json because the WP
 * REST router does not own the /.well-known path).
 *
 * Auth model (identical to the native Rest\RestApi agent routes, and to
 * the Shopify ACP routes' resolveApiKey()): a Bearer `mba_live_...`
 * token whose sha256 matches a non-revoked row in mbawoo_api_keys. This is
 * the SAME public-recommendations gating the existing
 * /marketbasketanalysis/v1/recommendations endpoint uses. The
 * recommendation/substitution data is the merchant's own store data
 * served back to them / their agents, so there is no remote phone-home
 * here, matching how the native recommendations endpoint behaves.
 *
 * Response contract (matches AcpProductsResponse in
 * packages/shopify/app/services/recommendations/acp.server.ts):
 *
 *   200 → {
 *     "products": [
 *       {
 *         "id": "123",
 *         "title": "Classic Tee",
 *         "variants": [{ "id": "SKU-RED-S", "title": "Classic Tee" }],
 *         "mba_signals": { "confidence": 0.42, "vendor": null, "product_type": "simple" }
 *       }
 *     ]
 *   }
 *   401 → { type, code, message }              (missing / bad key)
 *   400 → { type, code, message, param }       (missing / bad product_id)
 *
 * Every response carries an `API-Version: 2026-04-17` header so an agent
 * can confirm the spec version, exactly as the Shopify ACP routes do.
 */
final class AcpController {

	public const NAMESPACE = 'marketbasketanalysis/acp/v1';

	private const DEFAULT_LIMIT = 3;
	private const MAX_LIMIT     = 6;

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/recommendations',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_recommendations' ),
				'permission_callback' => array( $this, 'check_auth' ),
				'args'                => array(
					'product_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => static fn( $v ) => (int) $v,
					),
					'limit'      => array(
						'type'              => 'integer',
						'required'          => false,
						'default'           => self::DEFAULT_LIMIT,
						'sanitize_callback' => static fn( $v ) => max( 1, min( self::MAX_LIMIT, (int) $v ) ),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/substitutions',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_substitutions' ),
				'permission_callback' => array( $this, 'check_auth' ),
				'args'                => array(
					'product_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => static fn( $v ) => (int) $v,
					),
					'limit'      => array(
						'type'              => 'integer',
						'required'          => false,
						'default'           => self::DEFAULT_LIMIT,
						'sanitize_callback' => static fn( $v ) => max( 1, min( self::MAX_LIMIT, (int) $v ) ),
					),
				),
			)
		);
	}

	/**
	 * Bearer-token permission callback. Resolves sha256(plaintext)
	 * against mbawoo_api_keys via ApiKeyRepository (rejects revoked rows,
	 * touches last_used_at) — the same scheme Rest\RestApi::check_auth
	 * and the Shopify ACP routes use. On failure returns a WP_Error so
	 * the REST router emits a 401; the ACP error BODY shape is applied
	 * in build_auth_error so it matches acp.server.ts's acpJson401.
	 */
	public function check_auth( \WP_REST_Request $request ): bool|\WP_Error {
		$header = (string) $request->get_header( 'authorization' );
		if ( $header === '' || ! preg_match( '/^Bearer\s+(\S+)$/i', trim( $header ), $m ) ) {
			return $this->build_auth_error( 'Missing or malformed Authorization: Bearer <key> header' );
		}

		global $wpdb;
		$row = ( new ApiKeyRepository( $wpdb ) )->resolve( $m[1] );
		if ( $row === null ) {
			return $this->build_auth_error( 'Invalid or revoked API key' );
		}
		return true;
	}

	/**
	 * GET /wp-json/marketbasketanalysis/acp/v1/recommendations
	 *
	 * Frequently-bought-together products for a given product id, shaped
	 * as an ACP ProductsResponse. Reads the same mined-rules lookup the
	 * native /marketbasketanalysis/v1/recommendations endpoint uses
	 * (indexed antecedent_single_id seek over mbawoo_rules, ordered by
	 * confidence then lift), so the two surfaces return the same set in
	 * the same order — only the envelope shape differs.
	 */
	public function get_recommendations( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$product_id = (int) $request->get_param( 'product_id' );
		$limit      = (int) $request->get_param( 'limit' );

		if ( $product_id <= 0 ) {
			return $this->invalid_product_id();
		}

		$latest_job_id = $this->latest_done_job_id();
		if ( $latest_job_id === 0 ) {
			return $this->products_response( array() );
		}

		$rules_table = $wpdb->prefix . 'mbawoo_rules';
		// Indexed single-antecedent seek — identical query to
		// Rest\RestApi::get_recommendations so the ACP wrapper and the
		// native endpoint stay single-sourced on the same ranking. The
		// table name comes from $wpdb->prefix (trusted), not request
		// input; values are bound via prepare(). A pair suggested by AI is
		// served only once the merchant sets it live (pinned).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT consequent_id, confidence, lift
				 FROM {$rules_table}
				 WHERE job_id = %d
				   AND antecedent_single_id = %d
				   AND ( source <> %s OR rule_id IN ( SELECT rule_id FROM %i WHERE override_pinned = 1 AND override_dismissed = 0 ) )
				 ORDER BY confidence DESC, lift DESC
				 LIMIT %d",
				$latest_job_id,
				$product_id,
				\MarketBasketAnalysis\WooCommerce\Mining\PairSource::AI,
				$wpdb->prefix . 'mbawoo_opportunities',
				$limit
			),
			ARRAY_A
		);

		$products = array();
		foreach ( (array) $rows as $row ) {
			$pid     = (int) $row['consequent_id'];
			$product = wc_get_product( $pid );
			if ( ! $product ) {
				continue;
			}
			$products[] = AcpSupport::recommendation_to_product(
				array(
					'product_id'   => $pid,
					'sku'          => (string) $product->get_sku(),
					'title'        => (string) $product->get_name(),
					'vendor'       => null,
					'product_type' => (string) $product->get_type(),
					'confidence'   => (float) $row['confidence'],
				)
			);
		}

		return $this->products_response( $products );
	}

	/**
	 * GET /wp-json/marketbasketanalysis/acp/v1/substitutions
	 *
	 * Substitute products for a given product id, shaped as an ACP
	 * ProductsResponse. Reads through SubstitutionRepository (the same
	 * top_for_product lookup the native /marketbasketanalysis/v1/
	 * substitutions endpoint uses), which excludes operator-dismissed
	 * pairings. score + reason ride in the mba_signals extension.
	 */
	public function get_substitutions( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$product_id = (int) $request->get_param( 'product_id' );
		$limit      = (int) $request->get_param( 'limit' );

		if ( $product_id <= 0 ) {
			return $this->invalid_product_id();
		}

		$latest_job_id = $this->latest_done_job_id();
		if ( $latest_job_id === 0 ) {
			return $this->products_response( array() );
		}

		$repository = new SubstitutionRepository( $wpdb );
		$rows       = $repository->top_for_product( $latest_job_id, $product_id, $limit );

		$products = array();
		foreach ( $rows as $row ) {
			$pid     = (int) $row['substitute_product_id'];
			$product = wc_get_product( $pid );
			if ( ! $product ) {
				continue;
			}
			$products[] = AcpSupport::substitution_to_product(
				array(
					'product_id'   => $pid,
					'sku'          => (string) $product->get_sku(),
					'title'        => (string) $product->get_name(),
					'vendor'       => null,
					'product_type' => (string) $product->get_type(),
					'score'        => round( (float) $row['score'], 3 ),
					'reason'       => (string) $row['reason'],
				)
			);
		}

		return $this->products_response( $products );
	}

	/**
	 * Wrap a list of ACP products in the ProductsResponse envelope and
	 * attach the ACP API-Version header. Mirrors acpJsonOk in
	 * acp.server.ts (200 + API-Version + a short private cache window).
	 *
	 * @param array<int, array<string, mixed>> $products
	 */
	private function products_response( array $products ): \WP_REST_Response {
		$response = new \WP_REST_Response( array( 'products' => $products ), 200 );
		$response->header( 'API-Version', AcpSupport::SPEC_VERSION );
		$response->header( 'Cache-Control', 'private, max-age=30' );
		return $response;
	}

	/**
	 * 400 ACP error for a missing / malformed product_id. Body shape +
	 * code match acpJsonError({ type:"invalid_request",
	 * code:"invalid_product_id", ... }) in the Shopify ACP routes.
	 */
	private function invalid_product_id(): \WP_REST_Response {
		$response = new \WP_REST_Response(
			AcpSupport::error_body(
				'invalid_request',
				'invalid_product_id',
				'Missing or malformed product_id (expected a positive integer WooCommerce product id)',
				'product_id'
			),
			400
		);
		$response->header( 'API-Version', AcpSupport::SPEC_VERSION );
		return $response;
	}

	/**
	 * Build the WP_Error the permission callback returns on auth
	 * failure. The `data` carries the 401 status (so the REST router
	 * emits 401) plus the ACP error body fields under a key the router
	 * surfaces, matching acpJson401's { type:"invalid_request",
	 * code:"unauthorized", message }.
	 */
	private function build_auth_error( string $message ): \WP_Error {
		return new \WP_Error(
			'mbawoo_acp_unauthorized',
			$message,
			array(
				'status' => 401,
				'type'   => 'invalid_request',
				'code'   => 'unauthorized',
			)
		);
	}

	private function latest_done_job_id(): int {
		global $wpdb;
		$jobs_table = $wpdb->prefix . 'mbawoo_jobs';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from trusted $wpdb->prefix; no user input.
		$id = $wpdb->get_var(
			"SELECT job_id FROM {$jobs_table} WHERE status = 'done' ORDER BY finished_at DESC LIMIT 1"
		);
		return $id === null ? 0 : (int) $id;
	}
}
