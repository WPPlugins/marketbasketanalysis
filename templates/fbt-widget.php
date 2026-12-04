<?php
/**
 * Default template for the FBT widget. Theme authors can override
 * by copying this file to:
 *   <theme>/marketbasketanalysis/fbt-widget.php
 *
 * Expects:
 *   $mbawoo_product_id      int   , the source product
 *   $mbawoo_limit           int   , max items to render
 *   $mbawoo_heading         string, heading text
 *   $mbawoo_recommendations array , rows from RecommendationsResolver
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( ! is_array( $mbawoo_recommendations ?? null ) || $mbawoo_recommendations === [] ) {
	// No recommendations yet (fresh install, sparse data, dismissed
	// every rule). Hide entirely rather than ship an empty card.
	return;
}

// Resolve one rationale per recommendation. Server-side render path:
// we hit the Cache first and only fall through to Generator on miss.
// This keeps the per-render cost dominated by a single SELECT in the
// common case. The REST controller's 300ms budget is for external
// callers, the template render is allowed to spend a bit more time
// because it's a single page-build and the cached row wins after the
// first ever PDP view of a given pair.
$mbawoo_rationales = [];
if ( isset( $GLOBALS['wpdb'] ) ) {
	$mbawoo_cache = new \MarketBasketAnalysis\WooCommerce\Service\Rationale\Cache( $GLOBALS['wpdb'] );
	foreach ( $mbawoo_recommendations as $mbawoo_rec ) {
		$mbawoo_pair_b = (int) ( $mbawoo_rec['product_id'] ?? 0 );
		if ( $mbawoo_pair_b <= 0 ) {
			continue;
		}
		$mbawoo_hit = $mbawoo_cache->get( $mbawoo_product_id, $mbawoo_pair_b );
		if ( is_array( $mbawoo_hit ) ) {
			$mbawoo_rationales[ $mbawoo_pair_b ] = (string) $mbawoo_hit['sentence'];
		} else {
			$mbawoo_rationales[ $mbawoo_pair_b ] = \MarketBasketAnalysis\WooCommerce\Service\Rationale\PromptBuilder::FALLBACK_RATIONALE;
		}
	}
}

// Products the combined "Add all to cart" button adds: every shown item
// that goes into the cart with one click (FbtShortcode::is_one_click).
$mbawoo_add_all_ids   = [];
$mbawoo_add_all_total = 0.0;
?>
<aside class="mbawoo-fbt" data-mbawoo-product-id="<?php echo esc_attr( (string) $mbawoo_product_id ); ?>">
	<h3 class="mbawoo-fbt__heading"><?php echo esc_html( $mbawoo_heading ); ?></h3>
	<ul class="mbawoo-fbt__items">
		<?php foreach ( $mbawoo_recommendations as $mbawoo_rec ) :
			$mbawoo_item = wc_get_product( (int) $mbawoo_rec['product_id'] );
			if ( ! $mbawoo_item instanceof \WC_Product || ! $mbawoo_item->is_visible() || ! $mbawoo_item->is_purchasable() ) {
				continue;
			}
			$mbawoo_image_id = (int) $mbawoo_item->get_image_id();
			if ( \MarketBasketAnalysis\WooCommerce\Frontend\FbtShortcode::is_one_click( $mbawoo_item ) ) {
				$mbawoo_add_all_ids[]  = (int) $mbawoo_item->get_id();
				$mbawoo_add_all_total += (float) wc_get_price_to_display( $mbawoo_item );
			}
			$mbawoo_rationale = $mbawoo_rationales[ (int) $mbawoo_item->get_id() ]
				?? \MarketBasketAnalysis\WooCommerce\Service\Rationale\PromptBuilder::FALLBACK_RATIONALE;
			?>
			<li class="mbawoo-fbt__item">
				<a class="mbawoo-fbt__media" href="<?php echo esc_url( (string) get_permalink( $mbawoo_item->get_id() ) ); ?>">
					<?php if ( $mbawoo_image_id > 0 ) : ?>
						<?php echo wp_kses( wp_get_attachment_image( $mbawoo_image_id, 'woocommerce_thumbnail', false, [ 'class' => 'mbawoo-fbt__image' ] ), \MarketBasketAnalysis\WooCommerce\Admin\Kses::allowed() ); ?>
					<?php else : ?>
						<span class="mbawoo-fbt__image mbawoo-fbt__image--placeholder" aria-hidden="true"></span>
					<?php endif; ?>
				</a>
				<div class="mbawoo-fbt__body">
					<a class="mbawoo-fbt__title" href="<?php echo esc_url( (string) get_permalink( $mbawoo_item->get_id() ) ); ?>">
						<?php echo esc_html( $mbawoo_item->get_name() ); ?>
					</a>
					<p class="mbawoo-fbt__rationale"><?php echo esc_html( $mbawoo_rationale ); ?></p>
					<span class="mbawoo-fbt__price"><?php echo wp_kses_post( $mbawoo_item->get_price_html() ); ?></span>
					<a
						class="mbawoo-fbt__add button alt"
						href="<?php echo esc_url( $mbawoo_item->add_to_cart_url() ); ?>"
						data-product_id="<?php echo esc_attr( (string) $mbawoo_item->get_id() ); ?>"
						data-quantity="1"
						rel="nofollow"
					>
						<?php echo esc_html( $mbawoo_item->add_to_cart_text() ); ?>
					</a>
				</div>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php if ( count( $mbawoo_add_all_ids ) > 1 ) : ?>
		<form class="mbawoo-fbt__add-all" method="post">
			<?php foreach ( $mbawoo_add_all_ids as $mbawoo_add_all_id ) : ?>
				<input type="hidden" name="<?php echo esc_attr( \MarketBasketAnalysis\WooCommerce\Frontend\FbtShortcode::ADD_ALL_FIELD ); ?>[]" value="<?php echo esc_attr( (string) $mbawoo_add_all_id ); ?>" />
			<?php endforeach; ?>
			<span class="mbawoo-fbt__add-all-total">
				<?php
				echo wp_kses_post(
					sprintf(
						/* translators: 1: number of products, 2: their combined price */
						_n( 'Total for %1$s item: %2$s', 'Total for %1$s items: %2$s', count( $mbawoo_add_all_ids ), 'marketbasketanalysis' ),
						number_format_i18n( count( $mbawoo_add_all_ids ) ),
						wc_price( $mbawoo_add_all_total )
					)
				);
				?>
			</span>
			<button type="submit" class="mbawoo-fbt__add-all-button button alt">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of products */
						_n( 'Add %s item to cart', 'Add all %s to cart', count( $mbawoo_add_all_ids ), 'marketbasketanalysis' ),
						number_format_i18n( count( $mbawoo_add_all_ids ) )
					)
				);
				?>
			</button>
		</form>
	<?php endif; ?>
</aside>
<?php
