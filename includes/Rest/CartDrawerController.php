<?php
/**
 * REST controller for the slide-out cart drawer's in-cart upsells:
 * /marketbasketanalysis/v1/cart/recommendations
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Rest;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer;

/**
 * GET (or POST) with the current cart's product ids; returns 1..3
 * scored recommendation cards (id, title, price html, image, permalink,
 * add-to-cart url), excluding anything already in the cart. The
 * storefront JS calls this every time the cart changes so the upsells
 * recompute against the live cart contents.
 *
 * The drawer JS reads + updates the cart itself through the WooCommerce
 * Store API (/wp-json/wc/store/v1/cart); this endpoint owns ONLY the
 * recommendation selection, so the platform-native cart stays the
 * single source of truth and checkout is never routed through MBA.
 *
 * Selection reuses Storefront\CartDrawerRenderer::recommendations_for_cart,
 * which in turn reuses Frontend\RecommendationsResolver, so the ranking
 * matches the PDP "Frequently bought together" widget and the
 * post-purchase upsell exactly. No new recommendation engine.
 *
 * Auth: WP-REST nonce (the same `wp_rest` nonce the drawer localizes).
 * Public-facing by design: any shopper with a cart session can call it,
 * the same trust model as the checkout-bundle endpoint. It is read-only
 * (it reads mined opportunities + product data); it never mutates the
 * cart.
 *
 * Graceful: on no completed mining jobs, no candidates, or any internal
 * failure it returns an empty list with HTTP 200 so the drawer simply
 * shows no upsell strip rather than surfacing an error to the shopper.
 */
final class CartDrawerController {

	public const ROUTE = '/cart/recommendations';

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			RestApi::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'check_permissions' ),
				'args'                => array(
					'product_ids' => array(
						'required' => false,
					),
				),
			)
		);
	}

	/**
	 * WP-REST nonce check. The drawer localizes the nonce; the JS
	 * forwards it via the standard X-WP-Nonce header.
	 *
	 * Why a plain `wp_rest` nonce (and no user capability) is the right
	 * gate here: this is a storefront route every shopper, including
	 * logged-out guests, legitimately calls, and it is strictly
	 * read-only. It returns the same public product cards (title, price,
	 * image, permalink) the product pages already show, never writes
	 * anything, and never touches the cart. The nonce only keeps the
	 * route from being called cross-site without first loading a page
	 * of this store; there is no per-shopper data to protect, so it is
	 * not bound to a session.
	 */
	public function check_permissions( \WP_REST_Request $request ): bool {
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( $nonce === '' ) {
			return false;
		}
		return (bool) wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/**
	 * Return up to max-items scored upsell cards for the supplied cart
	 * product ids, excluding the cart items themselves. Always HTTP 200
	 * with a (possibly empty) recommendations array, so the drawer
	 * degrades to "no upsells" rather than an error state.
	 */
	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$raw = $request->get_param( 'product_ids' );
		if ( is_string( $raw ) ) {
			// Allow a comma-separated string for GET convenience.
			$raw = preg_split( '/[\s,]+/', $raw ) ?: array();
		}
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$cart_ids = array();
		foreach ( $raw as $pid ) {
			$pid_int = (int) $pid;
			if ( $pid_int > 0 ) {
				$cart_ids[] = $pid_int;
			}
		}
		if ( $cart_ids === array() ) {
			return new \WP_REST_Response( array( 'recommendations' => array() ) );
		}

		try {
			$max_items = CartDrawerRenderer::max_items();
			$recs      = ( new CartDrawerRenderer() )->recommendations_for_cart( $cart_ids, $max_items );
		} catch ( \Throwable $e ) {
			unset( $e );
			return new \WP_REST_Response( array( 'recommendations' => array() ) );
		}

		$cards = array();
		foreach ( $recs as $rec ) {
			$card = $this->to_card( (int) $rec['product_id'] );
			if ( $card !== null ) {
				$cards[] = $card;
			}
		}

		return new \WP_REST_Response( array( 'recommendations' => $cards ) );
	}

	/**
	 * Build a render-ready upsell card from a product id, or null when
	 * the product is not buyable right now (hidden, out of stock, not
	 * purchasable, deleted). Filtering here means the drawer never shows
	 * a card whose add-to-cart would dead-end.
	 *
	 * @return array{id:int, title:string, priceHtml:string, image:string, permalink:string, addUrl:string}|null
	 */
	private function to_card( int $product_id ): ?array {
		if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = wc_get_product( $product_id );
		if (
			! $product instanceof \WC_Product
			|| ! $product->is_visible()
			|| ! $product->is_purchasable()
			|| ! $product->is_in_stock()
		) {
			return null;
		}

		$image_id  = (int) $product->get_image_id();
		$image_url = '';
		if ( $image_id > 0 ) {
			$src       = wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' );
			$image_url = is_string( $src ) ? $src : '';
		}

		return array(
			'id'        => $product_id,
			'title'     => $product->get_name(),
			'priceHtml' => wp_kses_post( $product->get_price_html() ),
			'image'     => $image_url,
			'permalink' => (string) get_permalink( $product_id ),
			'addUrl'    => $product->add_to_cart_url(),
		);
	}
}
