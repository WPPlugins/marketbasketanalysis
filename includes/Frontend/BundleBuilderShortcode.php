<?php
/**
 * [mbawoo_bundle_builder] shortcode, customer-customizable bundle widget
 * for product pages. Renders the source product as a locked card plus
 * N recommendation cards as toggleable items, with a running subtotal,
 * a discount preview when the configured minimum is met, and a single
 * Add to Cart that submits every selected product to WC.
 *
 * Port of the Shopify theme app block at
 * extensions/mbawoo-fbt-recommendations/blocks/bundle-builder.liquid.
 *
 * The Gutenberg block (Frontend\BundleBuilderBlock) wraps this same
 * template; the shortcode is the canonical render path. Theme builders
 * can also call this directly via the mbawoo_render_bundle_builder()
 * template tag once added to includes/template-functions.php.
 *
 * Conditional render rules (matches Shopify parity):
 *   1. Bundle Builder disabled in settings, return empty string.
 *   2. No recommendations for the current product, return empty string.
 *   3. Current product not in the allowed category scope (if any
 *      category IDs are configured), return empty string.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Frontend;

defined( 'ABSPATH' ) || exit;

final class BundleBuilderShortcode {

	public const TAG = 'mbawoo_bundle_builder';

	public function register_hooks(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
	}

	/**
	 * @param array<string, string>|string $atts
	 */
	public function render( $atts = array(), ?string $content = null ): string {
		// Master kill-switch: settings toggle gates every render path.
		// Returning the empty string is the safest no-op, the surrounding
		// page reflows without an empty card.
		if ( get_option( 'mbawoo_bundle_builder_enabled', 'no' ) !== 'yes' ) {
			return '';
		}

		$atts = shortcode_atts(
			array(
				'product_id'   => '',
				'max_items'    => '4',
				'type'         => '',
				'heading'      => __( 'Build your bundle', 'marketbasketanalysis' ),
				'cta_label'    => __( 'Add bundle to cart', 'marketbasketanalysis' ),
				'source_label' => __( 'This item', 'marketbasketanalysis' ),
			),
			is_array( $atts ) ? $atts : array(),
			self::TAG
		);

		$product_id = (int) $atts['product_id'];
		if ( $product_id <= 0 ) {
			// On a single-product page the queried object is authoritative.
			// The global $product can be flipped by a callback in the
			// woocommerce_single_product_summary hook stack (priority 60),
			// which would otherwise render another product's recommendations.
			// Prefer the queried object there; only trust the global off
			// single-product pages (for example a shortcode placed elsewhere).
			if ( is_singular( 'product' ) ) {
				$product_id = (int) get_queried_object_id();
			} else {
				global $product;
				if ( $product instanceof \WC_Product ) {
					$product_id = $product->get_id();
				}
			}
		}

		if ( $product_id <= 0 ) {
			return '';
		}

		$source_product = wc_get_product( $product_id );
		if ( ! $source_product instanceof \WC_Product
			|| ! $source_product->is_visible()
			|| ! $source_product->is_purchasable()
		) {
			return '';
		}

		// Category gating: when category IDs are configured, only render
		// if the current product is in one of them. Empty config = show
		// on every product page (legacy default, matches Shopify parity).
		$allowed_category_ids = $this->configured_category_ids();
		if ( $allowed_category_ids !== array() ) {
			$product_category_ids = wc_get_product_term_ids( $product_id, 'product_cat' );
			if ( ! is_array( $product_category_ids ) ) {
				$product_category_ids = array();
			}
			if ( array_intersect( $product_category_ids, $allowed_category_ids ) === array() ) {
				return '';
			}
		}

		$max_items = max( 2, min( 6, (int) $atts['max_items'] ) );

		// Bundle type discriminator. The shortcode att wins when present
		// (per-placement override), otherwise the saved global option,
		// otherwise the legacy recommendations behavior.
		$bundle_type = (string) $atts['type'] !== ''
			? BundleTypes::normalize_type( (string) $atts['type'] )
			: BundleTypes::current_type();

		// Recommendations + BYOB are recommendation-driven. The other
		// three (volume breaks, BOGO, virtual) derive their items from
		// the source product plus saved config, so they skip the rec
		// resolver entirely and never self-hide for "no recs".
		$rec_driven    = in_array( $bundle_type, array( BundleTypes::TYPE_RECOMMENDATIONS, BundleTypes::TYPE_BYOB ), true );
		$resolved_recs = array();
		if ( $rec_driven ) {
			// Reuse the same resolver the FBT widget uses, so any mining
			// improvements (substitutions, scoring, dismiss overrides) land
			// here for free.
			global $wpdb;
			$resolver = new RecommendationsResolver( $wpdb );
			$recs     = $resolver->for_product( $product_id, $max_items );
			if ( $recs === array() ) {
				return '';
			}

			// Filter out recs that aren't purchasable. The template re-checks
			// anyway, but pre-filtering saves a DB hit + means an empty
			// post-filter list silently hides the block instead of rendering
			// a card with only the source product (no upsell).
			foreach ( $recs as $rec ) {
				$product_obj = wc_get_product( (int) ( $rec['product_id'] ?? 0 ) );
				if ( ! $product_obj instanceof \WC_Product ) {
					continue;
				}
				if ( ! $product_obj->is_visible() || ! $product_obj->is_purchasable() ) {
					continue;
				}
				$resolved_recs[] = array(
					'product'    => $product_obj,
					'confidence' => (float) ( $rec['confidence'] ?? 0.0 ),
					'lift'       => (float) ( $rec['lift'] ?? 0.0 ),
					'score'      => (float) ( $rec['score'] ?? 0.0 ),
				);
			}
			if ( $resolved_recs === array() ) {
				return '';
			}
		}

		// Resolve per-type config. When a type's required config is
		// missing or empty, return '' so the placement degrades silently
		// rather than rendering a broken card.
		$type_config = $this->resolve_type_config( $bundle_type, $product_id );
		if ( $type_config === null ) {
			return '';
		}

		// Enqueue widget styles + behavior once per request. Loading
		// here (not on wp_enqueue_scripts) means the file cost only
		// applies to pages where the shortcode renders.
		if ( ! wp_style_is( 'mbawoo-bundle-builder', 'enqueued' ) ) {
			wp_enqueue_style(
				'mbawoo-bundle-builder',
				MBAWOO_PLUGIN_URL . 'assets/css/bundle-builder.css',
				array(),
				MBAWOO_VERSION
			);
		}
		if ( ! wp_script_is( 'mbawoo-bundle-builder', 'enqueued' ) ) {
			wp_enqueue_script(
				'mbawoo-bundle-builder',
				MBAWOO_PLUGIN_URL . 'assets/js/bundle-builder.js',
				array(),
				MBAWOO_VERSION,
				true
			);
		}

		ob_start();
		// Template-overridable: themes can ship their own template by
		// dropping `marketbasketanalysis/bundle-builder.php` in their
		// theme. Same convention as the FBT widget.
		$theme_override = locate_template( 'marketbasketanalysis/bundle-builder.php' );
		$template       = $theme_override !== ''
			? $theme_override
			: MBAWOO_PLUGIN_DIR . 'templates/bundle-builder.php';

		// Explicit variable surface so the template's contract is
		// obvious. extract() would be shorter but obscures the schema.
		$mbawoo_product            = $source_product;
		$mbawoo_product_id         = $product_id;
		$mbawoo_max_items          = $max_items;
		$mbawoo_heading            = (string) $atts['heading'];
		$mbawoo_cta_label          = (string) $atts['cta_label'];
		$mbawoo_source_label       = (string) $atts['source_label'];
		$mbawoo_recommendations    = $resolved_recs;
		$mbawoo_bundle_type        = $bundle_type;
		$mbawoo_type_config        = $type_config;
		$mbawoo_discount_percent   = (int) get_option( 'mbawoo_bundle_builder_discount_percent', 0 );
		$mbawoo_min_items          = (int) get_option( 'mbawoo_bundle_builder_min_items', 3 );
		$mbawoo_currency_symbol    = function_exists( 'get_woocommerce_currency_symbol' )
			? html_entity_decode( get_woocommerce_currency_symbol() )
			: '$';
		$mbawoo_decimals           = wc_get_price_decimals();
		$mbawoo_decimal_separator  = wc_get_price_decimal_separator();
		$mbawoo_thousand_separator = wc_get_price_thousand_separator();
		$mbawoo_currency_position  = (string) get_option( 'woocommerce_currency_pos', 'left' );

		include $template;

		return (string) ob_get_clean();
	}

	/**
	 * Decode the configured category-ID allow-list from the option.
	 * Stored as a serialized array; the settings sanitizer normalizes
	 * input so this should always be an array of ints, but we re-cast
	 * defensively in case an older site has a malformed value.
	 *
	 * @return int[]
	 */
	private function configured_category_ids(): array {
		$raw = get_option( 'mbawoo_bundle_builder_category_ids', array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$ids = array();
		foreach ( $raw as $id ) {
			$id_int = (int) $id;
			if ( $id_int > 0 ) {
				$ids[] = $id_int;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Resolve the per-type configuration the template + JS consume.
	 *
	 * Returns an associative array (which may be empty for types that
	 * need no extra config) or null when a type's required config is
	 * missing / invalid, in which case the caller returns the empty
	 * string so the placement degrades silently.
	 *
	 * @return array<string, mixed>|null
	 */
	private function resolve_type_config( string $bundle_type, int $source_product_id ): ?array {
		switch ( $bundle_type ) {
			case BundleTypes::TYPE_BYOB:
				// Mix and match: pick N from the eligible (recommended)
				// set for a fixed bundle price. pick_count clamps to a
				// sane range; price 0 means "no fixed price" (acts as a
				// straight multi-add, same graceful default as the
				// legacy discount-copy=0 case).
				$pick_count = (int) get_option( BundleTypes::OPT_BYOB_PICK_COUNT, 3 );
				$pick_count = max( 1, min( 12, $pick_count ) );
				$price      = (float) get_option( BundleTypes::OPT_BYOB_PRICE, 0 );
				return array(
					'pickCount'   => $pick_count,
					'bundlePrice' => max( 0.0, $price ),
				);

			case BundleTypes::TYPE_VOLUME_BREAKS:
				$rows = BundleTypes::sanitize_volume_breaks( get_option( BundleTypes::OPT_VOLUME_BREAKS, array() ) );
				if ( $rows === array() ) {
					// No tiers configured: nothing to render.
					return null;
				}
				return array( 'tiers' => $rows );

			case BundleTypes::TYPE_BOGO:
				$buy_qty = max( 1, (int) get_option( BundleTypes::OPT_BOGO_BUY_QTY, 1 ) );
				$get_qty = max( 1, (int) get_option( BundleTypes::OPT_BOGO_GET_QTY, 1 ) );
				$get_pct = max( 0, min( 100, (int) get_option( BundleTypes::OPT_BOGO_GET_DISCOUNT, 100 ) ) );
				$gift_id = (int) get_option( BundleTypes::OPT_BOGO_GET_PRODUCT, 0 );
				// Default the gift product to the source product (classic
				// "buy 2 get 1" on the same SKU) when none is configured.
				if ( $gift_id <= 0 ) {
					$gift_id = $source_product_id;
				}
				$gift_product = wc_get_product( $gift_id );
				if ( ! $gift_product instanceof \WC_Product
					|| ! $gift_product->is_visible()
					|| ! $gift_product->is_purchasable()
				) {
					return null;
				}
				$gift_image_id = (int) $gift_product->get_image_id();
				return array(
					'buyQty'         => $buy_qty,
					'getQty'         => $get_qty,
					'getDiscountPct' => $get_pct,
					'giftProductId'  => (int) $gift_product->get_id(),
					'giftTitle'      => (string) $gift_product->get_name(),
					'giftPrice'      => (float) $gift_product->get_price(),
					'giftImage'      => $gift_image_id > 0
						? (string) wp_get_attachment_image_url( $gift_image_id, 'woocommerce_thumbnail' )
						: '',
				);

			case BundleTypes::TYPE_VIRTUAL:
				// Group existing products as one bundle WITHOUT minting a
				// new parent SKU. The source product is always the first
				// component; configured component IDs follow.
				$component_ids = BundleTypes::sanitize_product_ids( get_option( BundleTypes::OPT_VIRTUAL_PRODUCT_IDS, array() ) );
				$components    = array();
				foreach ( array_merge( array( $source_product_id ), $component_ids ) as $cid ) {
					$cid = (int) $cid;
					if ( $cid <= 0 ) {
						continue;
					}
					$component = wc_get_product( $cid );
					if ( ! $component instanceof \WC_Product
						|| ! $component->is_visible()
						|| ! $component->is_purchasable()
					) {
						continue;
					}
					$image_id     = (int) $component->get_image_id();
					$components[] = array(
						'productId' => (int) $component->get_id(),
						'title'     => (string) $component->get_name(),
						'price'     => (float) $component->get_price(),
						'image'     => $image_id > 0
							? (string) wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' )
							: '',
					);
				}
				// A virtual bundle of one product is not a bundle.
				if ( count( $components ) < 2 ) {
					return null;
				}
				return array( 'components' => $components );

			case BundleTypes::TYPE_RECOMMENDATIONS:
			default:
				// Legacy behavior carries its config (discount/min-items)
				// through the existing template variables, no extra config.
				return array();
		}
	}
}
