<?php
/**
 * Default template for the Bundle Builder widget. Theme authors can
 * override by copying this file to:
 *   <theme>/marketbasketanalysis/bundle-builder.php
 *
 * Expects:
 *   $mbawoo_product            \WC_Product , the source product (PDP anchor)
 *   $mbawoo_product_id         int         , id of the same
 *   $mbawoo_max_items          int         , how many rec cards to show
 *   $mbawoo_heading            string      , block heading copy
 *   $mbawoo_cta_label          string      , CTA button label
 *   $mbawoo_source_label       string      , small label above source title
 *   $mbawoo_recommendations    array       , each row: { product, confidence, lift, score }
 *   $mbawoo_bundle_type        string      , one of MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::all()
 *   $mbawoo_type_config        array       , per-type config (see BundleTypes / shortcode)
 *   $mbawoo_discount_percent   int         , 0..90
 *   $mbawoo_min_items          int         , 2..6
 *   $mbawoo_currency_symbol    string      , decoded WC currency symbol
 *   $mbawoo_decimals           int         , WC price decimals
 *   $mbawoo_decimal_separator  string
 *   $mbawoo_thousand_separator string
 *   $mbawoo_currency_position  string      , left / right / left_space / right_space
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( ! ( $mbawoo_product ?? null ) instanceof \WC_Product ) {
	return;
}

$mbawoo_bundle_type = isset( $mbawoo_bundle_type ) && is_string( $mbawoo_bundle_type )
	? $mbawoo_bundle_type
	: \MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::TYPE_RECOMMENDATIONS;
$mbawoo_type_config = isset( $mbawoo_type_config ) && is_array( $mbawoo_type_config )
	? $mbawoo_type_config
	: [];

// Recommendations + BYOB cannot render without recommendation cards.
// The other types (volume breaks, BOGO, virtual) build their own
// cards from the source product + saved config, so an empty rec list
// is fine for them.
$mbawoo_rec_driven = in_array(
	$mbawoo_bundle_type,
	[ \MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::TYPE_RECOMMENDATIONS, \MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::TYPE_BYOB ],
	true
);
if ( $mbawoo_rec_driven && ( ! is_array( $mbawoo_recommendations ?? null ) || $mbawoo_recommendations === [] ) ) {
	return;
}
if ( ! is_array( $mbawoo_recommendations ?? null ) ) {
	$mbawoo_recommendations = [];
}

// Per-instance DOM id keeps multiple widget renders on the same page
// from colliding. wp_unique_id() is a v6.4+ helper.
$mbawoo_instance_id = function_exists( 'wp_unique_id' )
	? wp_unique_id( 'mbawoo-bb-' )
	: 'mbawoo-bb-' . wp_rand( 1000, 9999 );

// Pre-format the source product's price + image so the JS doesn't need
// a second round-trip. Prices stay as floats (PHP-side) and get cast to
// strings in data-attrs; the JS formats with the locale info below.
$mbawoo_source_price       = (float) $mbawoo_product->get_price();
$mbawoo_source_image_id    = (int) $mbawoo_product->get_image_id();
$mbawoo_source_image_url   = $mbawoo_source_image_id > 0
	? (string) wp_get_attachment_image_url( $mbawoo_source_image_id, 'woocommerce_thumbnail' )
	: '';

// Build the cards payload as PHP first so we hand the JS a typed array
// rather than asking it to walk the DOM. Card semantics vary by type:
//
//   recommendations / byob  source locked + selected, recs togglable
//   volume_breaks           single source card (qty stepper drives it)
//   bogo                    source card + gift card (auto-added)
//   virtual                 every component locked + selected (add all)
//
// The source product is the first card for every type.
$mbawoo_cards = [
	[
		'productId' => (int) $mbawoo_product->get_id(),
		'title'     => (string) $mbawoo_product->get_name(),
		'image'     => $mbawoo_source_image_url,
		'price'     => $mbawoo_source_price,
		'locked'    => true,
		'selected'  => true,
		'label'     => (string) $mbawoo_source_label,
	],
];

if ( $mbawoo_bundle_type === \MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::TYPE_VIRTUAL ) {
	// Replace the single source card with the full component list. Every
	// component is locked + selected: a virtual bundle adds them all.
	$mbawoo_cards = [];
	foreach ( (array) ( $mbawoo_type_config['components'] ?? [] ) as $mbawoo_component ) {
		$mbawoo_cards[] = [
			'productId' => (int) ( $mbawoo_component['productId'] ?? 0 ),
			'title'     => (string) ( $mbawoo_component['title'] ?? '' ),
			'image'     => (string) ( $mbawoo_component['image'] ?? '' ),
			'price'     => (float) ( $mbawoo_component['price'] ?? 0 ),
			'locked'    => true,
			'selected'  => true,
			'label'     => '',
		];
	}
} elseif ( $mbawoo_bundle_type === \MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::TYPE_BOGO ) {
	// Add the gift card after the locked source card. It is locked +
	// selected (it rides along with the source) and carries a badge.
	$mbawoo_cards[] = [
		'productId' => (int) ( $mbawoo_type_config['giftProductId'] ?? 0 ),
		'title'     => (string) ( $mbawoo_type_config['giftTitle'] ?? '' ),
		'image'     => (string) ( $mbawoo_type_config['giftImage'] ?? '' ),
		'price'     => (float) ( $mbawoo_type_config['giftPrice'] ?? 0 ),
		'locked'    => true,
		'selected'  => true,
		'label'     => __( 'Your free gift', 'marketbasketanalysis' ),
	];
} elseif ( $mbawoo_bundle_type === \MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::TYPE_VOLUME_BREAKS ) {
	// Single source card; the quantity stepper + tier table drive it.
	// No recommendation cards for this type.
	$mbawoo_cards[0]['label'] = (string) $mbawoo_source_label;
} else {
	// recommendations + byob: append togglable rec cards.
	foreach ( $mbawoo_recommendations as $mbawoo_rec ) {
		if ( ! ( $mbawoo_rec['product'] ?? null ) instanceof \WC_Product ) {
			continue;
		}
		$mbawoo_rec_product  = $mbawoo_rec['product'];
		$mbawoo_rec_image_id = (int) $mbawoo_rec_product->get_image_id();
		$mbawoo_cards[]  = [
			'productId' => (int) $mbawoo_rec_product->get_id(),
			'title'     => (string) $mbawoo_rec_product->get_name(),
			'image'     => $mbawoo_rec_image_id > 0
				? (string) wp_get_attachment_image_url( $mbawoo_rec_image_id, 'woocommerce_thumbnail' )
				: '',
			'price'     => (float) $mbawoo_rec_product->get_price(),
			'locked'    => false,
			'selected'  => false,
			'label'     => '',
		];
	}
}

// Locale + behavior payload the inline JS consumes. Single JSON blob
// keeps the data-* attribute count small and survives the WP esc layer
// without re-encoding edge cases.
$mbawoo_config = [
	'cards'             => $mbawoo_cards,
	'type'              => (string) $mbawoo_bundle_type,
	'typeConfig'        => $mbawoo_type_config,
	'discountPercent'   => (int) $mbawoo_discount_percent,
	'minItems'          => (int) $mbawoo_min_items,
	'ctaLabel'          => (string) $mbawoo_cta_label,
	'currency'          => [
		'symbol'             => (string) $mbawoo_currency_symbol,
		'decimals'           => (int) $mbawoo_decimals,
		'decimalSeparator'   => (string) $mbawoo_decimal_separator,
		'thousandSeparator'  => (string) $mbawoo_thousand_separator,
		'position'           => (string) $mbawoo_currency_position,
	],
	'i18n'              => [
		'subtotal'      => __( 'Subtotal', 'marketbasketanalysis' ),
		'youPay'        => __( 'You pay', 'marketbasketanalysis' ),
		'bundleSavings' => __( 'Bundle discount', 'marketbasketanalysis' ),
		'included'      => __( 'Included', 'marketbasketanalysis' ),
		'add'           => __( 'Add', 'marketbasketanalysis' ),
		'adding'        => __( 'Adding', 'marketbasketanalysis' ),
		'tryAgain'      => __( 'Try again', 'marketbasketanalysis' ),
		'one_item'      => __( '(1 item)', 'marketbasketanalysis' ),
		/* translators: %d: number of items selected. */
		'many_items'    => __( '(%d items)', 'marketbasketanalysis' ),
		/* translators: %1$d: min item count, %2$d: discount percent. */
		'pitch'         => __( 'Buy %1$d+ and save %2$d%%.', 'marketbasketanalysis' ),
		'pitchPlain'    => __( 'Pick what you want, add it all in one click.', 'marketbasketanalysis' ),
		'bundlePrice'   => __( 'Bundle price', 'marketbasketanalysis' ),
		/* translators: %d: number of items the shopper must pick. */
		'byobPitch'     => __( 'Pick %d items to build your box.', 'marketbasketanalysis' ),
		/* translators: %1$d: items picked, %2$d: items required. */
		'byobProgress'  => __( '%1$d of %2$d picked', 'marketbasketanalysis' ),
		'quantity'      => __( 'Quantity', 'marketbasketanalysis' ),
		'volumePitch'   => __( 'Buy more, pay less per unit.', 'marketbasketanalysis' ),
		/* translators: %1$d: quantity, %2$d: discount percent. */
		'volumeTier'    => __( 'Buy %1$d, save %2$d%%', 'marketbasketanalysis' ),
		'youSave'       => __( 'You save', 'marketbasketanalysis' ),
		'freeGift'      => __( 'Free', 'marketbasketanalysis' ),
		'gift'          => __( 'Gift', 'marketbasketanalysis' ),
		/* translators: %1$d: buy quantity, %2$d: get quantity. */
		'bogoPitch'     => __( 'Buy %1$d, get %2$d.', 'marketbasketanalysis' ),
		'virtualPitch'  => __( 'Everything in this bundle, added in one click.', 'marketbasketanalysis' ),
	],
	'addToCartUrl'      => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
	'nonce'             => wp_create_nonce( 'mbawoo_bundle_add_to_cart' ),
];

?>
<div
	class="mbawoo-bb"
	id="<?php echo esc_attr( $mbawoo_instance_id ); ?>"
	data-mbawoo-bb-config="<?php echo esc_attr( (string) wp_json_encode( $mbawoo_config ) ); ?>"
	data-mbawoo-bb-source-id="<?php echo esc_attr( (string) $mbawoo_product_id ); ?>"
>
	<div class="mbawoo-bb__header">
		<h3 class="mbawoo-bb__heading"><?php echo esc_html( $mbawoo_heading ); ?></h3>
		<p class="mbawoo-bb__sub" data-mbawoo-bb-sub></p>
	</div>

	<ul class="mbawoo-bb__items" data-mbawoo-bb-list></ul>

	<div class="mbawoo-bb__qty" data-mbawoo-bb-qty-row hidden>
		<label class="mbawoo-bb__qty-label" for="<?php echo esc_attr( $mbawoo_instance_id . '-qty' ); ?>">
			<?php echo esc_html__( 'Quantity', 'marketbasketanalysis' ); ?>
		</label>
		<input
			type="number"
			id="<?php echo esc_attr( $mbawoo_instance_id . '-qty' ); ?>"
			class="mbawoo-bb__qty-input"
			data-mbawoo-bb-qty-input
			min="1"
			step="1"
			value="1"
			inputmode="numeric"
		/>
		<table class="mbawoo-bb__tiers" data-mbawoo-bb-tiers hidden>
			<tbody data-mbawoo-bb-tiers-body></tbody>
		</table>
	</div>

	<div class="mbawoo-bb__footer">
		<div class="mbawoo-bb__totals">
			<div class="mbawoo-bb__total-line">
				<span><?php echo esc_html__( 'Subtotal', 'marketbasketanalysis' ); ?></span>
				<span data-mbawoo-bb-subtotal></span>
			</div>
			<div class="mbawoo-bb__total-line mbawoo-bb__total-line--discount" data-mbawoo-bb-discount-row hidden>
				<span data-mbawoo-bb-discount-label></span>
				<span data-mbawoo-bb-discount-amount></span>
			</div>
			<div class="mbawoo-bb__total-line mbawoo-bb__total-line--final">
				<span><?php echo esc_html__( 'You pay', 'marketbasketanalysis' ); ?></span>
				<span data-mbawoo-bb-final></span>
			</div>
		</div>
		<button type="button" class="mbawoo-bb__cta" data-mbawoo-bb-cta disabled>
			<span data-mbawoo-bb-cta-label><?php echo esc_html( $mbawoo_cta_label ); ?></span>
		</button>
		<p class="mbawoo-bb__status" data-mbawoo-bb-status role="status" aria-live="polite"></p>
	</div>
</div>
<?php
