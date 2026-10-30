<?php
/**
 * Gutenberg block registration for [marketbasketanalysis/bundle-builder]. Server-rendered,
 * the block.json points `render_callback` at the same shortcode the
 * Classic theme path uses, so there's exactly one render path.
 *
 * Mirrors Frontend\FbtBlock for consistency: no JS build step, no
 * editor-side React controls, attributes editable from the block
 * inspector via WP's built-in attribute editor.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Frontend;

defined( 'ABSPATH' ) || exit;

final class BundleBuilderBlock {

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_block' ) );
	}

	public function register_block(): void {
		register_block_type(
			MBAWOO_PLUGIN_DIR . 'blocks/bundle-builder',
			array(
				'render_callback' => array( $this, 'render' ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	public function render( array $attributes ): string {
		$shortcode = new BundleBuilderShortcode();
		return $shortcode->render(
			array(
				'product_id'   => (string) (int) ( $attributes['productId'] ?? 0 ),
				'max_items'    => (string) (int) ( $attributes['maxItems'] ?? 4 ),
				'type'         => (string) ( $attributes['type'] ?? '' ),
				'heading'      => (string) ( $attributes['heading'] ?? __( 'Build your bundle', 'marketbasketanalysis' ) ),
				'cta_label'    => (string) ( $attributes['ctaLabel'] ?? __( 'Add bundle to cart', 'marketbasketanalysis' ) ),
				'source_label' => (string) ( $attributes['sourceLabel'] ?? __( 'This item', 'marketbasketanalysis' ) ),
			)
		);
	}
}
