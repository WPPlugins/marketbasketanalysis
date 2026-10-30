<?php
/**
 * Bundle type catalog for the Bundle Builder.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for the bundle "type" discriminator plus the
 * per-type configuration. The shortcode, the storefront template, the
 * admin Settings page, and the tests all read the same constants +
 * resolver here so they can never drift.
 *
 * The Bundle Builder is option-driven (discrete mbawoo_* options, never a
 * serialized blob, matching the rest of the Settings model), so adding
 * bundle types is purely additive: a new `mbawoo_bundle_builder_type`
 * discriminator plus a handful of per-type config options. No DB table
 * and no dbDelta migration are required, which keeps the change fully
 * reversible (drop the new options and the legacy recommendations
 * behavior is byte-for-byte what it was).
 *
 * Supported types:
 *
 *   recommendations  Legacy default. Source product is locked in, mined
 *                    recommendations are togglable, a copy-only discount
 *                    appears once `min_items` are selected.
 *
 *   byob             Mix and match / build a box. Shopper picks N items
 *                    from an eligible set (category-scoped recs) for a
 *                    fixed bundle price. Maps to no native Woo primitive,
 *                    implemented in our layer.
 *
 *   volume_breaks    Quantity / tiered price on the SOURCE product. Each
 *                    tier is { min_qty, discount_pct }. WooCommerce core
 *                    has no native quantity-break primitive (that lives in
 *                    paid extensions), so the tier table is copy at the
 *                    block layer and the shopper adds the chosen quantity
 *                    of the source SKU. Pair with a coupon for the price
 *                    to drop at checkout, same contract as the legacy
 *                    discount copy.
 *
 *   bogo             Buy X get Y. Buying `buy_qty` of the source product
 *                    grants `get_qty` of a gift product at `get_discount`
 *                    percent off. The gift line is auto-added alongside
 *                    the source. Native Woo has no BOGO primitive in core;
 *                    implemented in our layer (copy + auto-add), pair with
 *                    a coupon for the discount to apply at checkout.
 *
 *   virtual          Virtual bundle / grouped render. Groups existing
 *                    products as one bundle card and adds them all in a
 *                    single click WITHOUT creating a duplicate bundle SKU.
 *                    This is the same shape as a Woo "grouped product"
 *                    but rendered from our config so no parent product
 *                    has to be created in the catalog.
 */
final class BundleTypes {

	public const TYPE_RECOMMENDATIONS = 'recommendations';
	public const TYPE_BYOB            = 'byob';
	public const TYPE_VOLUME_BREAKS   = 'volume_breaks';
	public const TYPE_BOGO            = 'bogo';
	public const TYPE_VIRTUAL         = 'virtual';

	public const OPT_TYPE                = 'mbawoo_bundle_builder_type';
	public const OPT_BYOB_PICK_COUNT     = 'mbawoo_bundle_builder_byob_pick_count';
	public const OPT_BYOB_PRICE          = 'mbawoo_bundle_builder_byob_price';
	public const OPT_VOLUME_BREAKS       = 'mbawoo_bundle_builder_volume_breaks';
	public const OPT_BOGO_BUY_QTY        = 'mbawoo_bundle_builder_bogo_buy_qty';
	public const OPT_BOGO_GET_QTY        = 'mbawoo_bundle_builder_bogo_get_qty';
	public const OPT_BOGO_GET_PRODUCT    = 'mbawoo_bundle_builder_bogo_get_product';
	public const OPT_BOGO_GET_DISCOUNT   = 'mbawoo_bundle_builder_bogo_get_discount';
	public const OPT_VIRTUAL_PRODUCT_IDS = 'mbawoo_bundle_builder_virtual_product_ids';

	/**
	 * The full set of valid discriminator values.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array(
			self::TYPE_RECOMMENDATIONS,
			self::TYPE_BYOB,
			self::TYPE_VOLUME_BREAKS,
			self::TYPE_BOGO,
			self::TYPE_VIRTUAL,
		);
	}

	/**
	 * Human labels for the admin dropdown. Kept here (not inline in the
	 * Settings page) so the shortcode atts help and the admin UI agree.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			self::TYPE_RECOMMENDATIONS => __( 'Recommendations (pick from mined add-ons)', 'marketbasketanalysis' ),
			self::TYPE_BYOB            => __( 'Mix and match / build a box (pick N for a price)', 'marketbasketanalysis' ),
			self::TYPE_VOLUME_BREAKS   => __( 'Quantity / volume breaks (tiered price by quantity)', 'marketbasketanalysis' ),
			self::TYPE_BOGO            => __( 'BOGO / Buy X Get Y', 'marketbasketanalysis' ),
			self::TYPE_VIRTUAL         => __( 'Virtual bundle (group existing products, no new SKU)', 'marketbasketanalysis' ),
		);
	}

	/**
	 * Normalize an arbitrary value to a valid type, defaulting to the
	 * legacy recommendations behavior so existing sites keep rendering
	 * exactly as before when the new option is absent.
	 */
	public static function normalize_type( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, self::all(), true ) ? $value : self::TYPE_RECOMMENDATIONS;
	}

	/**
	 * The active bundle type from the saved option.
	 */
	public static function current_type(): string {
		return self::normalize_type( get_option( self::OPT_TYPE, self::TYPE_RECOMMENDATIONS ) );
	}

	/**
	 * Sanitize the volume-breaks tier list. Accepts the admin textarea
	 * format (one "min_qty:discount_pct" pair per line) OR an already
	 * structured array, and returns a clean, ascending, de-duplicated
	 * list of { min_qty, discount_pct } rows. min_qty >= 2 (a single
	 * unit is not a "break"); discount clamps to 0..90.
	 *
	 * @param mixed $value
	 * @return array<int, array{min_qty:int, discount_pct:int}>
	 */
	public static function sanitize_volume_breaks( $value ): array {
		$rows = array();

		if ( is_string( $value ) ) {
			$lines = preg_split( '/\r\n|\r|\n/', $value );
			foreach ( (array) $lines as $line ) {
				$line = trim( (string) $line );
				if ( $line === '' ) {
					continue;
				}
				$parts = array_map( 'trim', explode( ':', $line ) );
				if ( count( $parts ) < 2 ) {
					continue;
				}
				$rows[] = array(
					'min_qty'      => $parts[0],
					'discount_pct' => $parts[1],
				);
			}
		} elseif ( is_array( $value ) ) {
			$rows = $value;
		}

		$clean = array();
		$seen  = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$min_qty      = isset( $row['min_qty'] ) ? (int) $row['min_qty'] : 0;
			$discount_pct = isset( $row['discount_pct'] ) ? (int) $row['discount_pct'] : 0;
			if ( $min_qty < 2 ) {
				continue;
			}
			if ( in_array( $min_qty, $seen, true ) ) {
				continue;
			}
			$seen[]  = $min_qty;
			$clean[] = array(
				'min_qty'      => $min_qty,
				'discount_pct' => max( 0, min( 90, $discount_pct ) ),
			);
		}

		usort(
			$clean,
			static function ( array $a, array $b ): int {
				return $a['min_qty'] <=> $b['min_qty'];
			}
		);

		return $clean;
	}

	/**
	 * Render the saved volume-break rows back into the textarea format
	 * the admin field uses (one "min_qty:discount_pct" pair per line).
	 *
	 * @param array<int, array{min_qty:int, discount_pct:int}> $rows
	 */
	public static function volume_breaks_to_text( array $rows ): string {
		$lines = array();
		foreach ( $rows as $row ) {
			$lines[] = (int) $row['min_qty'] . ':' . (int) $row['discount_pct'];
		}
		return implode( "\n", $lines );
	}

	/**
	 * Sanitize a comma / whitespace separated list of product IDs into a
	 * de-duplicated array of positive ints. Used for the virtual-bundle
	 * component list.
	 *
	 * @param mixed $value
	 * @return int[]
	 */
	public static function sanitize_product_ids( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$ids = array();
		foreach ( $value as $raw ) {
			$id = (int) $raw;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}
}
