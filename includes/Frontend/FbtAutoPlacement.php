<?php
/**
 * One-click placement of "Frequently bought together" on product pages.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Without this, getting the widget live means opening the theme editor,
 * finding the single-product template and inserting a block (or adding a
 * shortcode to a classic theme by hand). With it, one click in the setup
 * hub or in Settings prints the widget on every product page, below the
 * product summary and above related products.
 *
 * OPT-IN: off until the merchant switches it on (OPT_ENABLED). It changes
 * the storefront, so it never switches itself on.
 *
 * It prints the same widget as the block and the [mbawoo_fbt] shortcode,
 * through the same renderer, from the same recommendations. A store that
 * already placed the block or the shortcode on the product page does not
 * get a second widget: whichever renders first for a product wins.
 *
 * Renders nothing when there is nothing to recommend for the product.
 */
final class FbtAutoPlacement {

	/** 'yes' prints the widget on product pages; anything else does not. */
	public const OPT_ENABLED = 'mbawoo_fbt_auto_placement';

	/**
	 * Product ids the widget has been printed for on this request, by
	 * this class or by the block / shortcode.
	 *
	 * @var array<int, true>
	 */
	private static array $rendered = array();

	public static function is_enabled(): bool {
		return get_option( self::OPT_ENABLED, 'no' ) === 'yes';
	}

	/** Note that the widget was printed for a product on this request. */
	public static function mark_rendered( int $product_id ): void {
		if ( $product_id > 0 ) {
			self::$rendered[ $product_id ] = true;
		}
	}

	/** True when the widget was already printed for a product on this request. */
	public static function was_rendered( int $product_id ): bool {
		return isset( self::$rendered[ $product_id ] );
	}

	public function register_hooks(): void {
		// After the product summary and tabs (10), before upsells (15) and
		// related products (20).
		add_action( 'woocommerce_after_single_product_summary', array( $this, 'render' ), 12 );
	}

	/** Print the widget for the product being viewed. */
	public function render(): void {
		if ( ! self::is_enabled() || ! function_exists( 'is_singular' ) || ! is_singular( 'product' ) ) {
			return;
		}
		$product_id = (int) get_queried_object_id();
		if ( $product_id <= 0 || self::was_rendered( $product_id ) ) {
			return;
		}
		$markup = ( new FbtShortcode() )->render( array( 'product_id' => (string) $product_id ) );
		if ( $markup === '' ) {
			return;
		}
		echo wp_kses( $markup, \MarketBasketAnalysis\WooCommerce\Admin\Kses::allowed() );
	}
}
