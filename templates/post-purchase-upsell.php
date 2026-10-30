<?php
/**
 * Default template for the post-purchase upsell widget shown on the
 * WooCommerce Thank You / order-received page. Theme authors can
 * override by copying this file to:
 *   <theme>/marketbasketanalysis/post-purchase-upsell.php
 *
 * Expects:
 *   $mbawoo_order_id        int   , the just-placed order
 *   $mbawoo_heading         string, heading text
 *   $mbawoo_recommendations array , rows from PostPurchaseRenderer
 *                                (product_id / confidence / lift / score)
 *
 * Reuses the .mbawoo-fbt card styles (assets/css/fbt.css) under an
 * .mbawoo-post-purchase wrapper so the markup matches the PDP widget.
 *
 * Each item links to add-to-cart so the shopper can append it to a
 * follow-on order in one click. WooCommerce has no native
 * merge-into-paid-order flow for the classic Thank You page, so the
 * add-to-cart / reorder CTA is the correct platform mechanism here.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( ! is_array( $mbawoo_recommendations ?? null ) || $mbawoo_recommendations === array() ) {
	// Nothing to recommend (fresh install, sparse data, everything on
	// the order already). Render nothing rather than an empty card.
	return;
}

// Filter to products that are actually buyable right now. A rec can
// reference a product that has since been hidden or gone out of
// stock; we skip those so the CTA never 404s or dead-ends.
$mbawoo_renderable = array();
foreach ( $mbawoo_recommendations as $mbawoo_rec ) {
	$mbawoo_product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) ( $mbawoo_rec['product_id'] ?? 0 ) ) : null;
	if ( $mbawoo_product instanceof \WC_Product && $mbawoo_product->is_visible() && $mbawoo_product->is_purchasable() && $mbawoo_product->is_in_stock() ) {
		$mbawoo_renderable[] = $mbawoo_product;
	}
}

if ( $mbawoo_renderable === array() ) {
	return;
}
?>
<section class="mbawoo-post-purchase mbawoo-fbt" data-mbawoo-order-id="<?php echo esc_attr( (string) ( $mbawoo_order_id ?? 0 ) ); ?>">
	<h3 class="mbawoo-fbt__heading"><?php echo esc_html( $mbawoo_heading ); ?></h3>
	<ul class="mbawoo-fbt__items">
		<?php foreach ( $mbawoo_renderable as $mbawoo_product ) :
			$mbawoo_image_id = (int) $mbawoo_product->get_image_id();
			?>
			<li class="mbawoo-fbt__item">
				<a class="mbawoo-fbt__media" href="<?php echo esc_url( (string) get_permalink( $mbawoo_product->get_id() ) ); ?>">
					<?php if ( $mbawoo_image_id > 0 ) : ?>
						<?php echo wp_kses( wp_get_attachment_image( $mbawoo_image_id, 'woocommerce_thumbnail', false, array( 'class' => 'mbawoo-fbt__image' ) ), \MarketBasketAnalysis\WooCommerce\Admin\Kses::allowed() ); ?>
					<?php else : ?>
						<span class="mbawoo-fbt__image mbawoo-fbt__image--placeholder" aria-hidden="true"></span>
					<?php endif; ?>
				</a>
				<div class="mbawoo-fbt__body">
					<a class="mbawoo-fbt__title" href="<?php echo esc_url( (string) get_permalink( $mbawoo_product->get_id() ) ); ?>">
						<?php echo esc_html( $mbawoo_product->get_name() ); ?>
					</a>
					<span class="mbawoo-fbt__price"><?php echo wp_kses_post( $mbawoo_product->get_price_html() ); ?></span>
					<a
						class="mbawoo-fbt__add button alt"
						href="<?php echo esc_url( $mbawoo_product->add_to_cart_url() ); ?>"
						data-product_id="<?php echo esc_attr( (string) $mbawoo_product->get_id() ); ?>"
						data-quantity="1"
						rel="nofollow"
					>
						<?php echo esc_html( $mbawoo_product->add_to_cart_text() ); ?>
					</a>
				</div>
			</li>
		<?php endforeach; ?>
	</ul>
</section>
<?php
