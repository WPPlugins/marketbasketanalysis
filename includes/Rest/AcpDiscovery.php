<?php
/**
 * ACP (Agentic Commerce Protocol) discovery document.
 *
 * Serves GET /.well-known/agentic-commerce — the machine-readable
 * manifest an ACP-speaking agent reads to learn which endpoints this
 * store exposes, which spec version it conforms to, how to authenticate,
 * and which ACP capabilities are intentionally NOT implemented.
 *
 * Mirrors the Shopify backend's
 * app/routes/[.]well-known.agentic-commerce.tsx so the same agent
 * discovery flow works against a WooCommerce store. The document shape
 * (protocol, spec_version, provider, auth, capabilities.implemented /
 * not_implemented, extensions.mba_signals, rate_limits, contact) is
 * kept field-for-field compatible.
 *
 * Why not a REST route under /wp-json? The /.well-known/ path is a
 * site-root convention (RFC 8615); the WordPress REST router only owns
 * /wp-json. So we intercept the request at `parse_request` — before the
 * main query runs — match the exact path, stream the JSON, and exit.
 * This is the same approach core well-known consumers (e.g. the
 * Indieweb / WebFinger plugins) use, and it touches no file outside the
 * plugin (no .htaccess / rewrite rule edits, which WP.org review
 * rejects).
 *
 * Public (no auth): a discovery manifest is meant to be read by any
 * agent before it holds a key, exactly like the Shopify well-known
 * loader. It advertises only endpoint shapes + the key-provisioning
 * URL; it exposes no store data and makes no remote request.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Rest;

defined( 'ABSPATH' ) || exit;

final class AcpDiscovery {

	/**
	 * The well-known path we answer. Compared against the cleaned
	 * request path (no query string, no leading/trailing slashes).
	 */
	private const WELL_KNOWN_PATH = '.well-known/agentic-commerce';

	public function register_hooks(): void {
		// `parse_request` fires after WP has parsed the URL into query
		// vars but before the main query runs, giving us the raw request
		// path to match against. We hook there (not `init`) so we can
		// read $wp->request, the path WP resolved from the URL.
		add_action( 'parse_request', array( $this, 'maybe_serve' ) );
	}

	/**
	 * If the current request targets /.well-known/agentic-commerce,
	 * stream the discovery document and exit. Otherwise return so the
	 * normal WordPress request lifecycle continues untouched.
	 *
	 * @param \WP $wp The WordPress environment object (carries ->request).
	 */
	public function maybe_serve( \WP $wp ): void {
		// $wp->request is the path WP resolved from the URL, already
		// stripped of the site's home path and the query string. Trim
		// slashes so "/.well-known/agentic-commerce/" matches too.
		$request_path = trim( (string) $wp->request, '/' );
		if ( $request_path !== self::WELL_KNOWN_PATH ) {
			return;
		}

		$this->stream_document();
	}

	/**
	 * Build the discovery document and stream it as JSON, then exit.
	 *
	 * Exposed for tests: returns the document array so a unit test can
	 * assert on its shape without a live HTTP request / exit.
	 *
	 * @return array<string, mixed>
	 */
	public function build_document(): array {
		$origin    = untrailingslashit( home_url() );
		$rest_base = untrailingslashit( rest_url( AcpController::NAMESPACE ) );

		return array(
			'protocol'     => 'agentic-commerce',
			'spec_version' => AcpSupport::SPEC_VERSION,
			'spec_url'     => 'https://github.com/agentic-commerce-protocol/agentic-commerce-protocol',
			'provider'     => array(
				'name'        => 'MarketBasketAnalysis (MBA) for WooCommerce',
				'description' => 'Co-purchase analytics for WooCommerce: frequently-bought-together recommendations and substitution candidates derived from order history.',
				'homepage'    => 'https://www.marketbasketanalysis.com',
			),
			'auth'         => array(
				'type'             => 'bearer',
				'scheme'           => 'API Key',
				'header'           => 'Authorization',
				'example'          => 'Authorization: Bearer mba_live_...',
				'provisioning_url' => $origin . '/wp-admin/admin.php?page=mbawoo-api-keys',
			),
			'capabilities' => array(
				// What we serve as ACP-shaped responses.
				'implemented'     => array(
					array(
						'name'           => 'recommendations',
						'method'         => 'GET',
						'url'            => $rest_base . '/recommendations',
						'response_shape' => 'AcpProductsResponse',
						'query_params'   => array( 'product_id', 'limit' ),
						'description'    => 'Frequently-bought-together products for a given product id.',
					),
					array(
						'name'           => 'substitutions',
						'method'         => 'GET',
						'url'            => $rest_base . '/substitutions',
						'response_shape' => 'AcpProductsResponse',
						'query_params'   => array( 'product_id', 'limit' ),
						'description'    => 'Substitute products (out-of-stock fallbacks / alternatives) for a given product id.',
					),
				),
				// What we don't implement and why — so agents can skip us.
				'not_implemented' => array(
					array(
						'name'   => 'checkout_sessions',
						'reason' => 'MBA is a recommendation engine, not a payment processor. Agents should transact via the merchant storefront (WooCommerce checkout) using our recommendations as the cart source.',
					),
					array(
						'name'   => 'delegate_payment',
						'reason' => 'Out of scope: no payment vault.',
					),
					array(
						'name'   => 'feeds_post_patch',
						'reason' => 'Our product catalog is derived server-side from the merchant WooCommerce store; merchant-managed feed upload is not supported.',
					),
				),
			),
			'extensions'   => array(
				// Non-standard `mba_signals` block on each ACP Product
				// describing how we ranked it (confidence for
				// recommendations, score+reason for substitutions).
				// Vanilla ACP clients ignore unknown fields.
				'mba_signals' => array(
					'description'            => 'Per-product ranking signals attached to recommendation and substitution responses.',
					'recommendations_fields' => array( 'confidence', 'vendor', 'product_type' ),
					'substitutions_fields'   => array( 'score', 'reason', 'vendor', 'product_type' ),
				),
			),
			'rate_limits'  => array(
				'requests_per_minute' => 600,
				'burst'               => 60,
			),
			'contact'      => array(
				'support_email'  => 'support@marketbasketanalysis.com',
				'security_email' => 'security@marketbasketanalysis.com',
			),
		);
	}

	/**
	 * Send the discovery document as JSON and exit, bypassing the normal
	 * template lifecycle. wp_send_json() sets the application/json
	 * Content-Type, encodes the document, and exits.
	 */
	private function stream_document(): void {
		if ( ! headers_sent() ) {
			// A discovery manifest is safe to cache briefly at the edge
			// for agents that re-request it, matching the Shopify
			// loader's public/max-age=3600.
			header( 'Cache-Control: public, max-age=3600' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'API-Version: ' . AcpSupport::SPEC_VERSION );
		}
		wp_send_json( $this->build_document(), 200, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	}
}
