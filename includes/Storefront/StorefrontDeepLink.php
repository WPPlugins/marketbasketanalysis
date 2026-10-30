<?php
/**
 * Storefront deep-link resolver for the onboarding value loop.
 *
 * The value loop ends with two "see it live" moments:
 *
 *   1. After a bundle is approved, "View this bundle on your storefront ->"
 *      points the merchant at the anchor product's real product page, so
 *      they watch their freshly-approved bundle on the page a shopper sees.
 *   2. After the merchant wires the Frequently Bought Together block, "Open
 *      a product page to see it ->" points at a real product page so they
 *      can confirm the recommendation block renders.
 *
 * WooCommerce port of
 * packages/bigcommerce/app/services/storefront/storefrontPreview.server.ts.
 * Where the BC build issues bounded REST reads against the BigCommerce
 * Management API (custom_url + /v2/store), WooCommerce resolves the URL
 * in-process with the native catalog functions get_permalink() /
 * wc_get_product(): a WooCommerce install owns its own storefront, so
 * there is no remote read and nothing to fail over a network.
 *
 * Read-only and degrades gracefully: an invalid id, a trashed / hidden
 * product, or a product with no permalink resolves to null, and the caller
 * simply omits the link rather than rendering a dead one.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Storefront;

defined( 'ABSPATH' ) || exit;

final class StorefrontDeepLink {

	/**
	 * Resolve the storefront product-page URL for a specific WC product id.
	 * Used for the "View this bundle on your storefront ->" link after a
	 * bundle is approved: the anchor product is the first product in the
	 * bundle, and its product page is where the FBT / bundle block renders.
	 *
	 * Returns null when the id is not a positive int, the product cannot be
	 * loaded, the product is not publicly visible, or it has no permalink
	 * (for example a draft or a product the theme has no single template for).
	 */
	public static function product_url( int $product_id ): ?string {
		if ( $product_id <= 0 ) {
			return null;
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! ( $product instanceof \WC_Product ) ) {
			return null;
		}
		if ( ! self::is_viewable( $product ) ) {
			return null;
		}
		return self::permalink_for( $product );
	}

	/**
	 * Resolve a sample storefront product-page URL (the first publicly
	 * visible, purchasable-page product). Used for the "Open a product page
	 * to see it ->" link after the merchant turns on the FBT block, so they
	 * can confirm the recommendation block renders on a real page. Returns
	 * null when the store has no visible product or none resolves a
	 * permalink.
	 */
	public static function sample_product_url(): ?string {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return null;
		}

		// One bounded query for the first visible, published product. The
		// catalog-visibility filter mirrors what a shopper would browse, so
		// the sampled page is one the FBT block actually renders on.
		$products = wc_get_products(
			array(
				'status'     => 'publish',
				'visibility' => 'visible',
				'limit'      => 1,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'return'     => 'objects',
			)
		);
		if ( ! is_array( $products ) || $products === array() ) {
			return null;
		}
		$product = $products[0];
		if ( ! ( $product instanceof \WC_Product ) ) {
			return null;
		}
		return self::permalink_for( $product );
	}

	/**
	 * True when the product is publicly viewable on the storefront, so we
	 * never deep-link a hidden or catalog-excluded product. Uses the native
	 * WC_Product::is_visible() when present, falling back to a published +
	 * not-hidden check for older WC.
	 */
	private static function is_viewable( \WC_Product $product ): bool {
		if ( method_exists( $product, 'is_visible' ) ) {
			return (bool) $product->is_visible();
		}
		$status = $product->get_status();
		return $status === 'publish' && $product->get_catalog_visibility() !== 'hidden';
	}

	/**
	 * Resolve the canonical permalink for a product, returning null when
	 * get_permalink() yields nothing usable (a product with no single
	 * template, or a transient lookup miss).
	 */
	private static function permalink_for( \WC_Product $product ): ?string {
		$url = get_permalink( $product->get_id() );
		if ( ! is_string( $url ) || trim( $url ) === '' ) {
			return null;
		}
		return $url;
	}
}
