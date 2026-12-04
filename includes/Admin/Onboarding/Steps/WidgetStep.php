<?php
/**
 * WIDGET step body: add the Frequently Bought Together block to the storefront.
 * WooCommerce renders recommendations server-side via a Gutenberg block (or the
 * shortcode in classic themes), so this step links to the setup guide rather
 * than flipping a remote script flag (no BC Scripts API equivalent). After the
 * merchant wires the block, a sample product-page deep-link lets them confirm
 * it renders (the value loop's "see it live").
 *
 * WooCommerce port of packages/bigcommerce/app/components/onboarding/steps/
 * WidgetStep.tsx.
 *
 * Onboarding v2 makes this the LAST step (the terminal "done" summary step is
 * retired, mirroring BC #79: the last step finishes onboarding). The old
 * "Explore more features" list is gone: it promoted surfaces that are off
 * or developer-only now.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding\Steps;

use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\StepRenderContext;
use MarketBasketAnalysis\WooCommerce\Storefront\StorefrontDeepLink;

defined( 'ABSPATH' ) || exit;

final class WidgetStep implements StepRenderer {

	private const DOCS_URL = 'https://www.marketbasketanalysis.com/docs/woocommerce#frequently-bought-together-block';

	public function render( StepRenderContext $context ): void {
		$live = \MarketBasketAnalysis\WooCommerce\Frontend\FbtAutoPlacement::is_enabled();

		echo '<p style="font-weight:600;color:#1d2327;margin-top:0;">' . esc_html__( 'Last step: put your recommendations in front of shoppers.', 'marketbasketanalysis' ) . '</p>';

		if ( $live ) {
			echo '<p style="display:inline-block;padding:0.35em 0.6em;background:#e3f0e6;color:#0a6c2c;border-radius:4px;">&#10003; ' . esc_html__( 'Frequently bought together shows on your product pages, below the product details.', 'marketbasketanalysis' ) . '</p>';
			echo '<p style="color:#646970;font-size:13px;">' . esc_html__( 'A product page shows it once that product has a pair. You can switch it off in Settings, under widget placement.', 'marketbasketanalysis' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'One click shows "Frequently bought together" on every product page, below the product details. It appears on a product once that product has a pair, and you can switch it off in Settings at any time.', 'marketbasketanalysis' ) . '</p>';
			$context->helpers->button_form(
				\MarketBasketAnalysis\WooCommerce\Admin\OnboardingHub::ACTION_PLACE_WIDGET,
				\MarketBasketAnalysis\WooCommerce\Admin\OnboardingHub::NONCE_PLACE_WIDGET,
				esc_html__( 'Show on product pages', 'marketbasketanalysis' ),
				'primary'
			);
			// The by-hand route stays for stores that want the widget in a
			// particular spot of their template.
			printf(
				'<p style="margin-top:0.75em;color:#646970;font-size:13px;">%s <a href="%s" target="_blank" rel="noopener">%s</a></p>',
				esc_html__( 'Prefer to choose the spot yourself? Add the Frequently Bought Together block or shortcode to your product template.', 'marketbasketanalysis' ),
				esc_url( self::DOCS_URL ),
				esc_html__( 'Open the setup guide', 'marketbasketanalysis' )
			);
		}

		// VALUE LOOP: a sample storefront product page so the merchant can
		// confirm the block renders. Null when the store has no visible product.
		$sample_url = StorefrontDeepLink::sample_product_url();
		if ( $sample_url !== null && $sample_url !== '' ) {
			printf(
				'<p style="margin:0.25em 0 0;"><a href="%s" target="_blank" rel="noopener">%s</a></p>',
				esc_url( $sample_url ),
				esc_html__( 'Open a product page to see it', 'marketbasketanalysis' )
			);
		}

		echo '<p>' . esc_html__( 'This is the last step. Finish setup takes you to Home.', 'marketbasketanalysis' ) . '</p>';
	}
}
