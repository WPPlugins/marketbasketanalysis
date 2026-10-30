<?php
/**
 * Theme template tags. Loaded at boot so themes can call them from
 * any template file. Kept procedural (rather than methods on a
 * class) because that's the canonical WordPress theme contract —
 * theme authors expect `the_title()`, `the_content()`, etc.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'mbawoo_render_fbt' ) ) {
	/**
	 * Render the Frequently Bought Together widget for a product.
	 * Useful inside custom theme templates (e.g. single-product.php).
	 *
	 * @param int    $product_id  Source product id. 0 = current.
	 * @param int    $limit       Max items to render (1–6).
	 * @param string $heading     Heading text.
	 *
	 * @return string Rendered HTML, or '' when no recommendations exist.
	 */
	function mbawoo_render_fbt( int $product_id = 0, int $limit = 3, string $heading = '' ): string {
		if ( $heading === '' ) {
			$heading = __( 'Frequently bought together', 'marketbasketanalysis' );
		}
		$shortcode = new MarketBasketAnalysis\WooCommerce\Frontend\FbtShortcode();
		return $shortcode->render(
			array(
				'product_id' => (string) $product_id,
				'limit'      => (string) $limit,
				'heading'    => $heading,
			)
		);
	}
}

if ( ! function_exists( 'mbawoo_the_fbt' ) ) {
	/**
	 * Echo helper for theme authors. Mirrors WP's `the_X` /
	 * `get_the_X` naming convention.
	 *
	 * NOTE FOR THEME AUTHORS: this function runs the HTML produced by
	 * mbawoo_render_fbt() / the FBT widget template through wp_kses() as
	 * it prints it. If you override the underlying template in your theme,
	 * the override still needs to escape its own values: product names,
	 * URLs, prices, etc. all need esc_html / esc_url / wp_kses_post applied
	 * in the template, exactly the way templates/fbt-widget.php does it.
	 */
	function mbawoo_the_fbt( int $product_id = 0, int $limit = 3, string $heading = '' ): void {
		echo wp_kses(
			mbawoo_render_fbt( $product_id, $limit, $heading ),
			MarketBasketAnalysis\WooCommerce\Admin\Kses::allowed()
		);
	}
}
