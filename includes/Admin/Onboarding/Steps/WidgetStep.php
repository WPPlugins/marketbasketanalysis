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
 * retired, mirroring BC #79: the last step finishes onboarding), so the
 * optional "Explore more features" discovery list that used to live on the
 * done step renders here instead of being dropped; none of it gates the
 * Finish control the hub's footer shows on this step.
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
		echo '<p style="font-weight:600;color:#1d2327;margin-top:0;">' . esc_html__( 'Last step: put your recommendations in front of shoppers.', 'marketbasketanalysis' ) . '</p>';
		echo '<p>' . esc_html__( 'Your bundles and pairings only lift sales once shoppers see them. Add the Frequently Bought Together block to your single-product template so your product pages show recommendations drawn from your own data. Drop the Gutenberg block on the template, or wire the shortcode in classic themes. Recommendations render server-side, no JS bloat.', 'marketbasketanalysis' ) . '</p>';

		printf(
			'<p><a class="button button-primary" href="%s" target="_blank" rel="noopener">%s</a></p>',
			esc_url( self::DOCS_URL ),
			esc_html__( 'Open the setup guide', 'marketbasketanalysis' )
		);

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

		// Feature-discovery list (moved from the retired done step):
		// optional, non-blocking.
		$context->helpers->explore_more_features();

		echo '<p>' . esc_html__( 'This is the last step. Click Finish setup to head to your dashboard.', 'marketbasketanalysis' ) . '</p>';
	}
}
