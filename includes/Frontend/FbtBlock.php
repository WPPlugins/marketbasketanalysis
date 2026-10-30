<?php
/**
 * Gutenberg block registration for [marketbasketanalysis/fbt]. Server-rendered — the
 * block.json points `render_callback` at the same shortcode the
 * Classic theme path uses, so there's exactly one render path.
 *
 * Because the block defers to FbtShortcode::render(), it inherits that
 * one render path's recommendation resolution wholesale, including the
 * multi-item kit completions (a + b → c) the shortcode now merges in
 * alongside the single-antecedent recs. The block does not duplicate
 * any selection logic; it only normalizes its editor attributes into the
 * shortcode's attribute contract.
 *
 * No JS build step. Editor preview uses the static `example` from
 * block.json. Wave 5 may add a thin React controls panel for the
 * limit / heading attributes; for v0.1 the InspectorControls render
 * inline via WP's standard attribute editor.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Frontend;

defined( 'ABSPATH' ) || exit;

final class FbtBlock {

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_block' ) );
	}

	public function register_block(): void {
		// register_block_type loads the metadata from block.json and
		// wires our render callback. WP handles editor / save logic.
		register_block_type(
			MBAWOO_PLUGIN_DIR . 'blocks/fbt',
			array(
				'render_callback' => array( $this, 'render' ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	public function render( array $attributes ): string {
		$shortcode = new FbtShortcode();
		return $shortcode->render(
			array(
				'product_id' => (string) (int) ( $attributes['productId'] ?? 0 ),
				'limit'      => (string) (int) ( $attributes['limit'] ?? 3 ),
				'heading'    => (string) ( $attributes['heading'] ?? __( 'Frequently bought together', 'marketbasketanalysis' ) ),
			)
		);
	}
}
