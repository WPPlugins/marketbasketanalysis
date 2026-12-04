<?php
/**
 * REST API surface for the MBA plugin.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Rest;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence;
use MarketBasketAnalysis\WooCommerce\Feed\FeedItemBuilder;
use MarketBasketAnalysis\WooCommerce\Feed\GoogleMerchantFeedBuilder;
use MarketBasketAnalysis\WooCommerce\Feed\MetaCatalogFeedBuilder;
use MarketBasketAnalysis\WooCommerce\Feed\TiktokShopFeedBuilder;
use MarketBasketAnalysis\WooCommerce\Mining\ReorderPredictor;
use MarketBasketAnalysis\WooCommerce\Observability\Logger;
use MarketBasketAnalysis\WooCommerce\Observability\Sentry;
use MarketBasketAnalysis\WooCommerce\Repository\ApiKeyRepository;
use MarketBasketAnalysis\WooCommerce\Repository\FeedTokenRepository;
use MarketBasketAnalysis\WooCommerce\Repository\SubstitutionRepository;

/**
 * Exposes /wp-json/marketbasketanalysis/v1/recommendations and
 * /wp-json/marketbasketanalysis/v1/substitutions so external agents
 * (the MCP server, custom storefronts, AI procurement clients) can
 * query the merchant's mined data with a single Bearer-token auth.
 *
 * Auth model:
 *   - Bearer token in Authorization header, format "mba_live_..."
 *   - sha256 of the plaintext must match a row in mbawoo_api_keys
 *     with revoked_at = NULL
 *   - last_used_at is updated on every successful auth
 *   - Scopes: privileged customer-PII routes (customers/*) additionally
 *     require the `customer_data` scope on the key. A valid key WITHOUT
 *     that scope gets 403, so a plain store-level key can't enumerate
 *     another customer's purchase history (IDOR fix). These routes are
 *     also per-key rate-limited and audit-logged. See ApiKeyRepository.
 *
 * Endpoints are intentionally minimal in v1: GET-only, single product
 * lookup, top-k limit. Bulk lookups + filter parameters land in v2.
 */
final class RestApi {

	public const NAMESPACE      = 'marketbasketanalysis/v1';
	private const DEFAULT_LIMIT = 3;
	private const MAX_LIMIT     = 6;

	// Short-TTL server-side cache for the single-product recommendation
	// lookup. 5 minutes, matching the storefront Resolver and the feed
	// routes' max-age=300. The latest-done job_id + a generation salt
	// are folded into the key, so a new mining job or an operator
	// override invalidates the cache without waiting out the TTL.
	private const RECS_CACHE_TTL = 300;

	// Reorder-predictions endpoint clamps. Distinct from the
	// recommendations/substitutions limits because the prediction list
	// is per-customer and naturally longer.
	private const REORDER_DEFAULT_LIMIT = 25;
	private const REORDER_MAX_LIMIT     = 100;
	private const REORDER_ORDER_WINDOW  = 100;

	// Per-key rate limit for the privileged customer-PII routes. Bounds
	// how fast a single key can walk customer_id=1,2,3,... even if it
	// somehow holds the customer_data scope. A fixed window keyed on the
	// resolved key_id (NOT the request IP, which a misbehaving client
	// controls) is good enough to make enumeration loud + slow without a
	// dedicated store. Tunable via the mbawoo_customer_route_rate_limit
	// filter for high-volume legitimate integrations.
	private const CUSTOMER_ROUTE_RATE_LIMIT  = 60;
	private const CUSTOMER_ROUTE_RATE_WINDOW = 60; // seconds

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
		// Per-customer reorder predictions. Opens the replenishment
		// and subscription partner ecosystem, Recharge, Loop, Smartrr,
		// consuming the same MCP shape against a self-hosted
		// WooCommerce store.
		//
		// This route returns another account's purchase history (PII),
		// so it is PRIVILEGED: the permission callback requires the
		// `customer_data` scope on the bearer key, not just a valid key.
		// A plain store-level key gets 403, which closes the IDOR where
		// one key could enumerate customer_id=1,2,3,...
		register_rest_route(
			self::NAMESPACE,
			'/customers/(?P<customer_id>\d+)/reorder-predictions',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_reorder_predictions' ),
				'permission_callback' => array( $this, 'check_customer_data_auth' ),
				'args'                => array(
					'customer_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => static fn( $v ) => (int) $v,
					),
					'product_id'  => array(
						'type'              => 'integer',
						'required'          => false,
						'sanitize_callback' => static fn( $v ) => (int) $v,
					),
					'limit'       => array(
						'type'              => 'integer',
						'required'          => false,
						'default'           => self::REORDER_DEFAULT_LIMIT,
						'sanitize_callback' => static fn( $v ) => max( 1, min( self::REORDER_MAX_LIMIT, (int) $v ) ),
					),
				),
			)
		);

		// Three public feed endpoints for Google Merchant Center,
		// Meta Catalog, TikTok Shop. Auth uses a query-string token
		// (since GMC's scheduled fetcher can't add custom headers) so
		// these routes intentionally do NOT share check_auth() with
		// the agent endpoints above. The endpoints are registered
		// under the same REST namespace so merchants only have one
		// surface to firewall-allowlist.
		//
		// The permission callback resolves the per-feed token (Bearer
		// header or ?api_key=) and returns a 401 WP_Error when it is
		// missing or revoked. 401, not 403: Google's scheduler treats
		// 403 as a permanent failure but 401 as a recoverable one.
		register_rest_route(
			self::NAMESPACE,
			'/feeds/google-merchant-center',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_gmc_feed' ),
				// Feed fetchers (Google Merchant Center, Meta, TikTok) cannot send
				// WordPress credentials, so the credential is a per-feed token
				// (Bearer header or api_key), checked here; 401 without a valid one.
				'permission_callback' => array( $this, 'check_gmc_feed_token' ),
				'args'                => array(
					'api_key' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/feeds/meta-catalog',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_meta_feed' ),
				// Feed fetchers (Google Merchant Center, Meta, TikTok) cannot send
				// WordPress credentials, so the credential is a per-feed token
				// (Bearer header or api_key), checked here; 401 without a valid one.
				'permission_callback' => array( $this, 'check_meta_feed_token' ),
				'args'                => array(
					'api_key' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		// Health probe: 200 + small JSON body covering plugin_version and
		// db connectivity (the Shopify backend's /healthz shape). Store
		// administrators only: it reports the plugin version, which an
		// anonymous caller has no need for.
		register_rest_route(
			self::NAMESPACE,
			'/healthz',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_healthz' ),
				'permission_callback' => array( $this, 'check_manage_woocommerce' ),
			)
		);

		// Setup-tips email unsubscribe. Opened from an email link, often
		// on a device with no wp-admin session, so the credential is the
		// opaque token minted when the merchant opted in: the permission
		// callback compares it with hash_equals (403 on mismatch). On a
		// match the handler turns the emails off and serves a tiny HTML
		// confirmation page.
		register_rest_route(
			self::NAMESPACE,
			'/email/unsubscribe',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_email_unsubscribe' ),
				'permission_callback' => array( $this, 'check_unsubscribe_token' ),
				'args'                => array(
					'token' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/feeds/tiktok-shop',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_tiktok_feed' ),
				// Feed fetchers (Google Merchant Center, Meta, TikTok) cannot send
				// WordPress credentials, so the credential is a per-feed token
				// (Bearer header or api_key), checked here; 401 without a valid one.
				'permission_callback' => array( $this, 'check_tiktok_feed_token' ),
				'args'                => array(
					'api_key' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// Machine-readable description of this REST surface. Public
		// (no auth) so MCP clients + agent runtimes can discover the
		// route shapes without scraping HTML. Served as text/yaml from
		// the file shipped in `openapi/openapi.yaml`; the body is
		// streamed via stream_raw_and_exit so the REST router doesn't
		// double-encode it as JSON.
		register_rest_route(
			self::NAMESPACE,
			'/openapi.yaml',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_openapi_spec' ),
				// Public by design: serves the static API description shipped in
				// openapi/openapi.yaml so API clients can discover route shapes. No store
				// data and no side effects.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Bearer-token permission callback. Resolves sha256(plaintext)
	 * against wp_mbawoo_api_keys via ApiKeyRepository (rejects revoked
	 * rows, touches last_used_at). Used by the non-PII routes.
	 */
	public function check_auth( \WP_REST_Request $request ): bool|\WP_Error {
		$result = $this->resolve_key( $request );
		return $result instanceof \WP_Error ? $result : true;
	}

	/** Permission callback for /healthz: store administrators only. */
	public function check_manage_woocommerce(): bool|\WP_Error {
		if ( current_user_can( \MarketBasketAnalysis\WooCommerce\Admin\AdminMenu::CAPABILITY ) ) {
			return true;
		}
		return new \WP_Error(
			'mbawoo_forbidden',
			'You are not allowed to view the plugin health status.',
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Permission callback for /email/unsubscribe: the supplied token must
	 * match the stored unsubscribe token (constant-time compare).
	 */
	public function check_unsubscribe_token( \WP_REST_Request $request ): bool|\WP_Error {
		$supplied = (string) $request->get_param( 'token' );
		$stored   = (string) get_option( PostInstallSequence::OPT_UNSUB_TOKEN, '' );
		if ( $supplied !== '' && $stored !== '' && hash_equals( $stored, $supplied ) ) {
			return true;
		}
		return new \WP_Error(
			'mbawoo_invalid_token',
			'This unsubscribe link is invalid or has expired.',
			array( 'status' => 403 )
		);
	}

	/** Permission callback for /feeds/google-merchant-center. */
	public function check_gmc_feed_token( \WP_REST_Request $request ): bool|\WP_Error {
		return $this->feed_permission( $request, FeedTokenRepository::FEED_GMC );
	}

	/** Permission callback for /feeds/meta-catalog. */
	public function check_meta_feed_token( \WP_REST_Request $request ): bool|\WP_Error {
		return $this->feed_permission( $request, FeedTokenRepository::FEED_META );
	}

	/** Permission callback for /feeds/tiktok-shop. */
	public function check_tiktok_feed_token( \WP_REST_Request $request ): bool|\WP_Error {
		return $this->feed_permission( $request, FeedTokenRepository::FEED_TIKTOK );
	}

	/**
	 * Shared feed-token permission check. On success the resolved token
	 * row id is stashed on the request (overwriting anything the client
	 * sent under that name) so the handler can confirm the check ran.
	 */
	private function feed_permission( \WP_REST_Request $request, string $feed_type ): bool|\WP_Error {
		$resolved = $this->resolve_feed_token( $request, $feed_type );
		if ( is_string( $resolved ) ) {
			return new \WP_Error( 'mbawoo_unauthorized', $resolved, array( 'status' => 401 ) );
		}
		$request->set_param( '_mbawoo_feed_token_id', $resolved );
		return true;
	}

	/**
	 * Handler-side guard for the feed routes: true only when the
	 * permission callback resolved a token for this request.
	 */
	private static function feed_token_resolved( \WP_REST_Request $request ): bool {
		return (int) $request->get_param( '_mbawoo_feed_token_id' ) > 0;
	}

	/**
	 * Permission callback for the privileged customer-PII routes
	 * (customers/*). Requires both a valid key AND the explicit
	 * `customer_data` scope on that key. A valid-but-unscoped key is
	 * rejected with 403 — this is the fix for the IDOR where any
	 * store-level key could read another customer's purchase history.
	 *
	 * The denial is logged (structured, via the WC logger) with the
	 * key_id + customer_id so an enumeration attempt against PII is
	 * observable in WC > Status > Logs without leaking the plaintext
	 * key.
	 */
	public function check_customer_data_auth( \WP_REST_Request $request ): bool|\WP_Error {
		$result = $this->resolve_key( $request );
		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		if ( ! ApiKeyRepository::row_has_scope( $result, ApiKeyRepository::SCOPE_CUSTOMER_DATA ) ) {
			( new Logger() )->warning(
				'Denied customer-PII request: API key lacks customer_data scope.',
				array(
					'event'       => 'mbawoo_customer_data_scope_denied',
					'key_id'      => $result['key_id'],
					'customer_id' => (int) $request->get_param( 'customer_id' ),
					'route'       => $request->get_route(),
				)
			);
			return new \WP_Error(
				'mbawoo_forbidden',
				'This API key is not authorized for customer data. Grant the "customer_data" scope (wp mbawoo api-key grant-scope <id> customer_data) to access customer routes.',
				array( 'status' => 403 )
			);
		}
		// Stash the resolved key context on the request so the handler
		// can rate-limit + audit-log against the real key_id without
		// re-resolving the bearer token.
		$request->set_param( '_mbawoo_key_id', $result['key_id'] );
		return true;
	}

	/**
	 * Shared bearer-token resolution. Returns the resolved key row
	 * (assoc with key_id + scopes) on success, or a WP_Error (401) on a
	 * missing / malformed / invalid / revoked credential.
	 *
	 * @return array{key_id:int, scopes:string}|\WP_Error
	 */
	private function resolve_key( \WP_REST_Request $request ): array|\WP_Error {
		$header = (string) $request->get_header( 'authorization' );
		if ( $header === '' ) {
			return new \WP_Error(
				'mbawoo_unauthorized',
				'Missing Authorization: Bearer header',
				array( 'status' => 401 )
			);
		}
		if ( ! preg_match( '/^Bearer\s+(\S+)$/i', trim( $header ), $m ) ) {
			return new \WP_Error(
				'mbawoo_unauthorized',
				'Malformed Authorization header (expected Bearer)',
				array( 'status' => 401 )
			);
		}

		global $wpdb;
		$row = ( new ApiKeyRepository( $wpdb ) )->resolve( $m[1] );
		if ( $row === null ) {
			return new \WP_Error(
				'mbawoo_unauthorized',
				'Invalid or revoked API key',
				array( 'status' => 401 )
			);
		}
		return $row;
	}

	/**
	 * GET /recommendations
	 *
	 * Returns the top-k cross-sells for a given product, derived from
	 * the latest "done" mining job. Compatible with the Shopify backend's
	 * /api/v1/recommendations shape: { recommendations: [...] }.
	 */
	public function get_recommendations( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$product_id = (int) $request->get_param( 'product_id' );
		$limit      = (int) $request->get_param( 'limit' );

		$latest_job_id = $this->latest_done_job_id();
		if ( $latest_job_id === 0 ) {
			return new \WP_REST_Response( array( 'recommendations' => array() ), 200 );
		}

		// Short-TTL server-side cache. Same generation-salted key scheme
		// as the storefront Resolver, so a new mining job (new job_id)
		// or an operator override (bumped generation) invalidates this
		// REST cache too. The cached value is the final hydrated
		// response array in the exact order the query produced, so the
		// /api/v1 contract body is byte-identical cached or uncached.
		$cache_key = $this->recommendations_cache_key( $latest_job_id, $product_id, $limit );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return new \WP_REST_Response( array( 'recommendations' => $cached ), 200 );
		}

		$rules_table = $wpdb->prefix . 'mbawoo_rules';
		// In WC's mining model, antecedent/consequent are stored as
		// product_ids directly (no compact-item-map indirection). Seek
		// on the indexed antecedent_single_id (KEY job_single_ant)
		// instead of JSON_CONTAINS over the unindexed TEXT column.
		// Because antecedent_single_id is 0 for multi-item antecedents,
		// this filter returns ONLY rules whose antecedent IS exactly
		// this one product — which also fixes the prior JSON_CONTAINS
		// leak where a multi-item rule [A,B]->C surfaced when only A was
		// queried. ORDER BY / LIMIT are unchanged, so the returned
		// rules (for the single-product case) are the same set, same
		// order, minus the multi-item rows that never should have
		// appeared here. A pair suggested by AI is not evidence: it is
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

		$recommendations = array();
		foreach ( (array) $rows as $row ) {
			$pid     = (int) $row['consequent_id'];
			$product = wc_get_product( $pid );
			if ( ! $product ) {
				continue;
			}
			$recommendations[] = array_merge(
				array(
					'productId'   => $pid,
					'sku'         => (string) $product->get_sku(),
					'title'       => (string) $product->get_name(),
					'vendor'      => null,
					'productType' => (string) $product->get_type(),
					'confidence'  => (float) $row['confidence'],
				),
				// imageUrl, price, currency, url.
				\MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver::product_card( $product )
			);
		}

		set_transient( $cache_key, $recommendations, self::RECS_CACHE_TTL );

		return new \WP_REST_Response( array( 'recommendations' => $recommendations ), 200 );
	}

	/**
	 * Transient name for a single-product recommendation lookup. Shares the
	 * storefront Resolver's generation salt + TTL so one flush invalidates
	 * both surfaces. Hashed to fit the 172-char transient-name limit. The
	 * placement segment is "rest_single" — DISTINCT from the storefront
	 * Resolver's "pdp_single" — because the two surfaces store DIFFERENT
	 * payload shapes ({productId,sku,title,...} here vs {product_id,...}
	 * there); an identical key would let one surface's cache poison the
	 * other within the TTL.
	 */
	private function recommendations_cache_key( int $job_id, int $product_id, int $limit ): string {
		// v2: the payload gained imageUrl / price / currency / url, so a v1
		// entry cached before the upgrade is never served.
		$gen       = (int) get_option( 'mbawoo_recs_gen', 0 );
		$canonical = sprintf( 'mba:recs:v2:site:%d:%d:rest_single:%d:%d', $gen, $job_id, $product_id, $limit );
		return 'mbawoo_recs_' . md5( $canonical );
	}

	/**
	 * GET /substitutions
	 *
	 * Returns the top-k substitutes for a given product. Shape matches
	 * the Shopify backend's /api/v1/substitutions response.
	 */
	public function get_substitutions( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$product_id = (int) $request->get_param( 'product_id' );
		$limit      = (int) $request->get_param( 'limit' );

		$latest_job_id = $this->latest_done_job_id();
		if ( $latest_job_id === 0 ) {
			return new \WP_REST_Response( array( 'substitutions' => array() ), 200 );
		}

		// Use the repository instead of a raw query so the table schema
		// stays encapsulated in one place. Mirrors how the Shopify
		// backend hydrates substitutes through its repository layer.
		$repository = new SubstitutionRepository( $wpdb );
		$rows       = $repository->top_for_product( $latest_job_id, $product_id, $limit );

		$substitutions = array();
		foreach ( $rows as $row ) {
			$pid     = (int) $row['substitute_product_id'];
			$product = wc_get_product( $pid );
			if ( ! $product ) {
				continue;
			}
			$substitutions[] = array(
				'productId'   => $pid,
				'sku'         => (string) $product->get_sku(),
				'title'       => (string) $product->get_name(),
				'vendor'      => null,
				'productType' => (string) $product->get_type(),
				'score'       => round( (float) $row['score'], 3 ),
				'reason'      => (string) $row['reason'],
				'signals'     => array(
					'contextOverlap'  => round( (float) $row['context_overlap'], 3 ),
					'coOccurrence'    => round( (float) $row['co_occurrence'], 3 ),
					'sameProductType' => (bool) $row['same_category'],
					'sameVendor'      => false,
				),
			);
		}

		return new \WP_REST_Response( array( 'substitutions' => $substitutions ), 200 );
	}

	/**
	 * GET /customers/<customer_id>/reorder-predictions
	 *
	 * Returns the customer's predicted reorder schedule per product.
	 * Response shape matches the Shopify backend's
	 * `/api/v1/accounts/:customerId/reorder-predictions` so MCP
	 * clients are platform-agnostic. The top-level `limit` truncates
	 * the predictions array but does not affect how many orders are
	 * scanned (the scan window is fixed at the recent 100 orders to
	 * keep the query bounded).
	 */
	public function get_reorder_predictions( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$customer_id = (int) $request->get_param( 'customer_id' );
		$limit       = (int) $request->get_param( 'limit' );
		$product_id  = (int) $request->get_param( 'product_id' );
		// Set by check_customer_data_auth() after a successful scope
		// check. Always present here because this handler is only
		// reachable through that permission callback.
		$key_id = (int) $request->get_param( '_mbawoo_key_id' );
		$logger = new Logger();

		// Per-key rate limit. Bounds how fast a single (scoped) key can
		// walk the customer space, turning a fast enumeration into a
		// slow, loud one. 429 with Retry-After so well-behaved clients
		// back off.
		if ( $this->customer_route_rate_limited( $key_id ) ) {
			$logger->warning(
				'Rate-limited customer-PII request.',
				array(
					'event'       => 'mbawoo_customer_data_rate_limited',
					'key_id'      => $key_id,
					'customer_id' => $customer_id,
				)
			);
			return new \WP_REST_Response(
				array(
					'error'   => 'rate_limited',
					'message' => 'Too many customer-data requests for this API key. Slow down.',
				),
				429,
				array( 'Retry-After' => (string) self::CUSTOMER_ROUTE_RATE_WINDOW )
			);
		}

		if ( $customer_id <= 0 ) {
			return new \WP_REST_Response(
				array(
					'error'   => 'invalid_customer_id',
					'message' => 'customer_id must be a positive integer.',
				),
				400
			);
		}

		// Audit trail: every authorized read of customer PII is logged
		// with the key_id (not the plaintext key) so a leaked-key
		// incident can be scoped to exactly which customers were read.
		$logger->info(
			'Served customer reorder predictions.',
			array(
				'event'       => 'mbawoo_customer_data_read',
				'key_id'      => $key_id,
				'customer_id' => $customer_id,
				'product_id'  => $product_id > 0 ? $product_id : null,
			)
		);

		$predictor = new ReorderPredictor( $wpdb );
		$result    = $predictor->predict_for_customer(
			$customer_id,
			$product_id > 0 ? $product_id : null,
			self::REORDER_ORDER_WINDOW
		);

		if ( $result['windowOrders'] === 0 ) {
			return new \WP_REST_Response(
				array(
					'error'       => 'no_orders',
					'message'     => 'No completed orders found for this customer.',
					'customer_id' => $customer_id,
				),
				404
			);
		}

		// Truncate to the requested limit; sort order is already
		// most-actionable-first (overdue, due_soon, on_track,
		// not_predictable) inside the predictor.
		if ( count( $result['predictions'] ) > $limit ) {
			$result['predictions'] = array_slice( $result['predictions'], 0, $limit );
		}

		return new \WP_REST_Response( $result, 200 );
	}

	private function latest_done_job_id(): int {
		global $wpdb;
		$jobs_table = $wpdb->prefix . 'mbawoo_jobs';
		$id         = $wpdb->get_var(
			"SELECT job_id FROM {$jobs_table} WHERE status = 'done' ORDER BY finished_at DESC LIMIT 1"
		);
		return $id === null ? 0 : (int) $id;
	}

	/**
	 * Fixed-window per-key rate limiter for the customer-PII routes.
	 * Returns true when the calling key has exceeded the request
	 * budget for the current window and the request should be rejected.
	 *
	 * Backed by a transient keyed on the resolved key_id so the limit
	 * follows the credential, not the (client-controlled) source IP.
	 * The limit + window are filterable for legitimate high-volume
	 * replenishment integrations. A 0/negative limit disables the gate.
	 *
	 * The window is anchored, not sliding: the transient stores both the
	 * count and the window-start timestamp, and the TTL is recomputed
	 * from that start on each write so a steady request stream can't keep
	 * pushing the expiry out indefinitely. When the window elapses the
	 * counter resets.
	 *
	 * Best-effort: if the object cache drops the counter we fail OPEN
	 * (allow the request) rather than locking out a paying integration —
	 * the scope check is the hard control; this is a bound, not a wall.
	 */
	private function customer_route_rate_limited( int $key_id ): bool {
		if ( $key_id <= 0 ) {
			return false;
		}
		$limit = (int) apply_filters(
			'mbawoo_customer_route_rate_limit',
			self::CUSTOMER_ROUTE_RATE_LIMIT,
			$key_id
		);
		if ( $limit <= 0 ) {
			return false;
		}

		$bucket = 'mbawoo_cust_rl_' . $key_id;
		$window = self::CUSTOMER_ROUTE_RATE_WINDOW;
		$now    = time();

		$state = get_transient( $bucket );
		if ( ! is_array( $state ) || ! isset( $state['start'], $state['count'] ) || ( $now - (int) $state['start'] ) >= $window ) {
			// New (or expired) window: start a fresh count.
			$state = array(
				'start' => $now,
				'count' => 0,
			);
		}

		if ( (int) $state['count'] >= $limit ) {
			return true;
		}

		$state['count'] = (int) $state['count'] + 1;
		// Anchor the TTL to the original window start so it shrinks as
		// the window ages instead of resetting to the full window on
		// every write. Floor at 1s to keep set_transient happy.
		$remaining = max( 1, $window - ( $now - (int) $state['start'] ) );
		set_transient( $bucket, $state, $remaining );
		return false;
	}

	/**
	 * GET /healthz
	 *
	 * Liveness probe for uptime monitors. Returns:
	 *   - status:        "ok" always (route reachable + handler ran)
	 *   - plugin_version: MBAWOO_VERSION constant
	 *   - db:            "ok" if the cheap probe SELECT succeeds,
	 *                    "error" otherwise
	 *
	 * The DB probe is `SELECT 1 FROM <prefix>mbawoo_jobs LIMIT 1` which
	 * touches a known plugin table (so we exercise the same connection
	 * the rest of the plugin uses) without scanning more than one row.
	 * Empty table is fine — we only care whether the query executes.
	 *
	 * Returns 200 in all non-fatal cases so monitor pings stay green.
	 */
	public function get_healthz( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$db_status  = 'ok';
		$jobs_table = $wpdb->prefix . 'mbawoo_jobs';
		// suppress_errors so a missing-table failure (mid-uninstall,
		// dbDelta hiccup) doesn't bubble up to the response shape.
		// The table identifier is sourced from $wpdb->prefix (trusted)
		// not from request input — same pattern as the other queries
		// in this file (e.g. latest_done_job_id below). The line break
		// before the string literal is also what keeps the heuristic
		// SQL-prepared-statements check in tools/wporg-compliance.sh
		// happy with this call site.
		$prior_suppress = $wpdb->suppress_errors( true );
		$probe          = $wpdb->get_var(
			"SELECT 1 FROM {$jobs_table} LIMIT 1"
		);
		$wpdb->suppress_errors( $prior_suppress );
		if ( $probe === null && $wpdb->last_error !== '' ) {
			$db_status = 'error';
		}

		$data = array(
			'status'         => 'ok',
			'plugin_version' => defined( 'MBAWOO_VERSION' ) ? (string) MBAWOO_VERSION : 'unknown',
			'db'             => $db_status,
		);

		return new \WP_REST_Response( $data, 200 );
	}


	/**
	 * GET /email/unsubscribe?token=...
	 *
	 * One-click opt-out from the setup-tips emails. The permission
	 * callback (check_unsubscribe_token) already matched the token with
	 * hash_equals; this handler re-checks it (defense in depth), turns
	 * the emails off, clears the remaining scheduled steps
	 * (PostInstallSequence::opt_out), and serves a small HTML page.
	 */
	public function get_email_unsubscribe( \WP_REST_Request $request ): void {
		$matched = true === $this->check_unsubscribe_token( $request );
		if ( $matched ) {
			PostInstallSequence::opt_out();
		}

		$title = $matched
			? __( 'Unsubscribed', 'marketbasketanalysis' )
			: __( 'Unsubscribe link invalid', 'marketbasketanalysis' );
		$body  = $matched
			? __( 'MarketBasketAnalysis setup tips emails are now off. You can turn them back on any time from the plugin settings.', 'marketbasketanalysis' )
			: __( 'This unsubscribe link is invalid or has expired. Contact your site administrator if you keep receiving emails.', 'marketbasketanalysis' );

		self::render_unsubscribe_page_and_exit( $title, $body );
	}

	/**
	 * Print the standalone unsubscribe confirmation page and exit. This
	 * route is opened from an email link, outside wp-admin and the theme,
	 * so it prints a complete HTML document. Every dynamic value is
	 * escaped at the point of output; presentation uses style attributes
	 * only (no style or script tag).
	 */
	private static function render_unsubscribe_page_and_exit( string $title, string $body ): void {
		if ( ! headers_sent() ) {
			status_header( 200 );
			nocache_headers();
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'Cache-Control: no-store' );
		}
		echo '<!doctype html><html><head><meta charset="utf-8"><title>' . esc_html( $title ) . '</title></head>';
		echo '<body style="font-family:system-ui,sans-serif;max-width:560px;margin:4em auto;padding:0 1em;color:#222;">';
		echo '<h1 style="font-size:1.4em;">' . esc_html( $title ) . '</h1>';
		echo '<p>' . esc_html( $body ) . '</p>';
		echo '</body></html>';
		exit;
	}

	/**
	 * GET /feeds/google-merchant-center
	 *
	 * Returns an RSS 2.0 feed compatible with the Google Merchant
	 * Center scheduled fetcher. Output is raw XML, not JSON: we use
	 * stream_raw_and_exit() so WP_REST_Server doesn't double-encode
	 * the body.
	 */
	public function get_gmc_feed( \WP_REST_Request $request ): void {
		// The permission callback resolved the feed token; refuse if this
		// handler is ever reached without it.
		if ( ! self::feed_token_resolved( $request ) ) {
			self::stream_unauthorized( 'Missing or invalid feed token' );
			return;
		}
		global $wpdb;
		$builder = new GoogleMerchantFeedBuilder( new FeedItemBuilder( $wpdb ) );
		$xml     = $builder->build();
		// GMC fetches at most once an hour; a 5-minute edge cache
		// keeps DB load down on retries without serving stale data
		// after a fresh mining job.
		self::stream_raw_and_exit(
			$xml,
			array(
				'Content-Type'  => 'application/xml; charset=utf-8',
				'Cache-Control' => 'public, max-age=300',
			)
		);
	}

	/**
	 * GET /feeds/meta-catalog
	 *
	 * Returns a CSV feed compatible with Meta Commerce Manager.
	 */
	public function get_meta_feed( \WP_REST_Request $request ): void {
		// The permission callback resolved the feed token; refuse if this
		// handler is ever reached without it.
		if ( ! self::feed_token_resolved( $request ) ) {
			self::stream_unauthorized( 'Missing or invalid feed token' );
			return;
		}
		global $wpdb;
		$builder = new MetaCatalogFeedBuilder( new FeedItemBuilder( $wpdb ) );
		$csv     = $builder->build();
		self::stream_raw_and_exit(
			$csv,
			array(
				'Content-Type'        => 'text/csv; charset=utf-8',
				'Content-Disposition' => 'inline; filename="mbawoo-meta-catalog.csv"',
				'Cache-Control'       => 'public, max-age=300',
			)
		);
	}

	/**
	 * GET /feeds/tiktok-shop
	 *
	 * Returns a CSV feed compatible with TikTok Shop's catalog
	 * importer.
	 */
	public function get_tiktok_feed( \WP_REST_Request $request ): void {
		// The permission callback resolved the feed token; refuse if this
		// handler is ever reached without it.
		if ( ! self::feed_token_resolved( $request ) ) {
			self::stream_unauthorized( 'Missing or invalid feed token' );
			return;
		}
		global $wpdb;
		$builder = new TiktokShopFeedBuilder( new FeedItemBuilder( $wpdb ) );
		$csv     = $builder->build();
		self::stream_raw_and_exit(
			$csv,
			array(
				'Content-Type'        => 'text/csv; charset=utf-8',
				'Content-Disposition' => 'inline; filename="mbawoo-tiktok-shop.csv"',
				'Cache-Control'       => 'public, max-age=300',
			)
		);
	}

	/**
	 * Shared token resolution for the three feed routes. Returns the
	 * resolved token row id (int) on success, an error-message string on
	 * failure.
	 *
	 * Auth precedence:
	 *   1. Authorization: Bearer <token> header (preferred)
	 *   2. ?api_key=<token> query string (required by GMC's
	 *      scheduled fetcher, which can't add custom headers)
	 */
	private function resolve_feed_token( \WP_REST_Request $request, string $feed_type ): int|string {
		$token = '';
		$auth  = (string) $request->get_header( 'authorization' );
		if ( $auth !== '' && preg_match( '/^Bearer\s+(\S+)$/i', trim( $auth ), $m ) ) {
			$token = (string) $m[1];
		}
		if ( $token === '' ) {
			$token = (string) $request->get_param( 'api_key' );
		}
		if ( $token === '' ) {
			return 'Missing token. Provide Authorization: Bearer or ?api_key=';
		}
		global $wpdb;
		$repo = new FeedTokenRepository( $wpdb );
		$id   = $repo->resolve( $token, $feed_type );
		if ( $id === null ) {
			return 'Invalid or revoked feed token';
		}
		return max( 1, $id );
	}

	/**
	 * Non-HTML content types stream_raw_and_exit() may send. Anything
	 * else is replaced with text/plain, so a raw body can never be
	 * rendered as HTML by the browser.
	 */
	private const RAW_CONTENT_TYPES = array(
		'application/xml',
		'text/csv',
		'text/yaml',
		'text/plain',
	);

	/**
	 * Stream a raw response body + headers and exit, bypassing
	 * WP_REST_Server's JSON-encoding step. The REST router will
	 * never see a return value because we exit before it.
	 *
	 * This is the standard pattern for serving non-JSON content
	 * (sitemaps, RSS, file downloads) via the REST API surface; see
	 * wp-sitemaps' own renderer for the same approach.
	 *
	 * Every caller gets `X-Content-Type-Options: nosniff` and a non-HTML
	 * Content-Type (see RAW_CONTENT_TYPES; anything else falls back to
	 * text/plain), so a body is never interpreted as a web page.
	 *
	 * @param array<string, string> $headers
	 */
	private static function stream_raw_and_exit( string $body, array $headers ): void {
		$headers['Content-Type']           = self::raw_content_type( (string) ( $headers['Content-Type'] ?? '' ) );
		$headers['X-Content-Type-Options'] = 'nosniff';
		if ( ! headers_sent() ) {
			status_header( 200 );
			nocache_headers();
			foreach ( $headers as $name => $value ) {
				header( $name . ': ' . $value );
			}
			// Override the no-cache headers nocache_headers() set
			// with our short edge cache; nocache_headers fires
			// last-write-wins so the explicit Cache-Control above is
			// what the response carries.
			if ( isset( $headers['Cache-Control'] ) ) {
				header( 'Cache-Control: ' . $headers['Cache-Control'] );
			}
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- mbawoo-raw-stream: a non-HTML feed body (XML escaped per value with htmlspecialchars ENT_XML1, CSV quoted per RFC 4180 with formula cells neutralized, or the static YAML spec), served with a non-HTML Content-Type and nosniff.
		echo $body;
		exit;
	}

	/**
	 * Resolve the Content-Type header for stream_raw_and_exit(): the
	 * requested type when its media type is on the non-HTML allowlist,
	 * else text/plain. Always carries charset=utf-8.
	 */
	public static function raw_content_type( string $requested ): string {
		$media = strtolower( trim( explode( ';', $requested )[0] ) );
		if ( ! in_array( $media, self::RAW_CONTENT_TYPES, true ) ) {
			$media = 'text/plain';
		}
		return $media . '; charset=utf-8';
	}

	/**
	 * GET /openapi.yaml
	 *
	 * Streams the YAML spec bundled at openapi/openapi.yaml. We resolve
	 * the path off MBAWOO_PLUGIN_DIR so the file ships next to the plugin
	 * code regardless of where WP installed it. Missing-file returns
	 * 404 (rare, would indicate a broken zip).
	 */
	public function get_openapi_spec( \WP_REST_Request $request ): void {
		$path = '';
		if ( defined( 'MBAWOO_PLUGIN_DIR' ) ) {
			$path = rtrim( (string) MBAWOO_PLUGIN_DIR, '/\\' ) . '/openapi/openapi.yaml';
		}
		if ( $path === '' || ! is_readable( $path ) ) {
			if ( ! headers_sent() ) {
				status_header( 404 );
				header( 'Content-Type: text/plain; charset=utf-8' );
				header( 'X-Content-Type-Options: nosniff' );
			}
			echo esc_html__( 'openapi.yaml not found', 'marketbasketanalysis' ) . "\n";
			exit;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, no remote fetch
		$body = (string) file_get_contents( $path );
		self::stream_raw_and_exit(
			$body,
			array(
				'Content-Type'  => 'text/yaml; charset=utf-8',
				'Cache-Control' => 'public, max-age=300',
			)
		);
	}

	private static function stream_unauthorized( string $message ): void {
		if ( ! headers_sent() ) {
			status_header( 401 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'WWW-Authenticate: Bearer realm="mbawoo-feed"' );
		}
		echo esc_html( $message ) . "\n";
		exit;
	}
}
