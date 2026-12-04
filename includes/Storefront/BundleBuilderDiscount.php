<?php
/**
 * Charges the discount the bundle builder block shows.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Storefront;

use MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes;
use MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver;

defined( 'ABSPATH' ) || exit;

/**
 * The bundle builder block (assets/js/bundle-builder.js) shows the shopper a
 * discount: a percent off once enough items are picked, a fixed price for a
 * box, a volume tier, or a discounted gift. Before this class nothing charged
 * it: the block added the items at full price and the settings told the
 * merchant to hand-build a matching coupon. Now the amount shown is the
 * amount charged.
 *
 * How it works:
 *   1. CLAIM. Right before it adds the items, the block posts what the
 *      shopper picked (bundle type, source product, product id => quantity)
 *      to the `mbawoo_bundle_claim` wc-ajax endpoint. The claim is stored in
 *      the WooCommerce session. It carries no price and no discount.
 *   2. CHARGE. On every cart calculation, each claim whose items are all
 *      still in the cart is priced HERE, from the saved bundle settings and
 *      the live product prices, with the same formula the block uses
 *      (discount()). The total goes on the cart as one negative fee. A claim
 *      whose items left the cart is dropped, so the discount leaves with them.
 *
 * Trust: the server never takes an amount from the browser. A forged claim
 * can only earn the discount the merchant configured, for items that are
 * really in the cart, and (for the recommendation-driven types) only for
 * items the block offers next to that source product.
 *
 * Coupons: the discount combines with an ordinary coupon (it is its own
 * "Bundle discount" line in the cart totals) and is not given while a coupon
 * marked "Individual use only" is on the cart. See DiscountStacking.
 *
 * The endpoint takes no nonce, matching WooCommerce's own add-to-cart
 * wc-ajax endpoint, so it keeps working on cached product pages.
 */
final class BundleBuilderDiscount {

	/** wc-ajax action the block posts the shopper's picks to. */
	public const AJAX_ACTION = 'mbawoo_bundle_claim';

	/** WooCommerce session key holding the open claims. */
	public const SESSION_KEY = 'mbawoo_bundle_claims';

	/** Most claims kept per session (one per source product). */
	private const MAX_CLAIMS = 10;

	/** Most distinct products in one claim, and the most units of one. */
	private const MAX_ITEMS = 12;
	private const MAX_QTY   = 999;

	public function register_hooks(): void {
		add_action( 'wc_ajax_' . self::AJAX_ACTION, array( $this, 'handle_claim' ) );
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'apply_discounts' ), 20, 1 );
	}

	/**
	 * The discount the block shows for a set of picks. Pure: no WordPress or
	 * WooCommerce calls, so it is the single statement of the pricing rules
	 * and unit-tests against the numbers the block renders.
	 *
	 * @param string                                                  $type      One of the BundleTypes::TYPE_* values.
	 * @param array<string, mixed>                                    $config    Saved settings for that type; see config_for().
	 * @param array<int, array{product_id:int, price:float, qty:int}> $lines     The picked products.
	 * @param int                                                     $source_id The product page the block sits on.
	 */
	public static function discount( string $type, array $config, array $lines, int $source_id ): float {
		$subtotal = 0.0;
		$count    = 0;
		foreach ( $lines as $line ) {
			$subtotal += (float) $line['price'] * max( 1, (int) $line['qty'] );
			++$count;
		}
		if ( $subtotal <= 0.0 ) {
			return 0.0;
		}

		$discount = 0.0;
		switch ( $type ) {
			case BundleTypes::TYPE_RECOMMENDATIONS:
				// Percent off the picked items once the minimum is met.
				$pct = (int) ( $config['discount_percent'] ?? 0 );
				$min = (int) ( $config['min_items'] ?? 0 );
				if ( $pct > 0 && $min > 0 && $count >= $min ) {
					$discount = $subtotal * ( $pct / 100 );
				}
				break;

			case BundleTypes::TYPE_BYOB:
				// A fixed price for the box once enough items are picked.
				$price = (float) ( $config['bundle_price'] ?? 0 );
				$pick  = (int) ( $config['pick_count'] ?? 0 );
				if ( $price > 0.0 && ( $pick <= 0 || $count >= $pick ) ) {
					$discount = $subtotal - $price;
				}
				break;

			case BundleTypes::TYPE_VOLUME_BREAKS:
				// The best tier the source product's quantity reaches.
				$qty = 0;
				foreach ( $lines as $line ) {
					if ( (int) $line['product_id'] === $source_id ) {
						$qty += max( 1, (int) $line['qty'] );
					}
				}
				$pct = 0;
				foreach ( (array) ( $config['tiers'] ?? array() ) as $tier ) {
					if ( $qty >= (int) ( $tier['min_qty'] ?? 0 ) && (int) ( $tier['discount_pct'] ?? 0 ) > $pct ) {
						$pct = (int) $tier['discount_pct'];
					}
				}
				$discount = $subtotal * ( $pct / 100 );
				break;

			case BundleTypes::TYPE_BOGO:
				// The gift units, discounted by the configured percent.
				$gift_id = (int) ( $config['gift_id'] ?? 0 );
				$get_qty = max( 1, (int) ( $config['get_qty'] ?? 1 ) );
				$pct     = max( 0, min( 100, (int) ( $config['get_pct'] ?? 0 ) ) );
				foreach ( $lines as $line ) {
					if ( (int) $line['product_id'] === $gift_id && (int) $line['qty'] >= $get_qty ) {
						$discount = (float) $line['price'] * $get_qty * ( $pct / 100 );
						break;
					}
				}
				break;

			default:
				// Virtual bundles add their components at full price.
				break;
		}

		// Rounded past any currency's precision so float noise never
		// reaches the cart total.
		return round( max( 0.0, min( $discount, $subtotal ) ), 4 );
	}

	/**
	 * The saved settings discount() needs for a bundle type, read with the
	 * same defaults and clamps Frontend\BundleBuilderShortcode hands the block.
	 *
	 * @return array<string, mixed>
	 */
	public static function config_for( string $type, int $source_id ): array {
		switch ( $type ) {
			case BundleTypes::TYPE_RECOMMENDATIONS:
				return array(
					'discount_percent' => (int) get_option( 'mbawoo_bundle_builder_discount_percent', 0 ),
					'min_items'        => (int) get_option( 'mbawoo_bundle_builder_min_items', 3 ),
				);
			case BundleTypes::TYPE_BYOB:
				return array(
					'pick_count'   => max( 1, min( 12, (int) get_option( BundleTypes::OPT_BYOB_PICK_COUNT, 3 ) ) ),
					'bundle_price' => max( 0.0, (float) get_option( BundleTypes::OPT_BYOB_PRICE, 0 ) ),
				);
			case BundleTypes::TYPE_VOLUME_BREAKS:
				return array(
					'tiers' => BundleTypes::sanitize_volume_breaks( get_option( BundleTypes::OPT_VOLUME_BREAKS, array() ) ),
				);
			case BundleTypes::TYPE_BOGO:
				$gift_id = (int) get_option( BundleTypes::OPT_BOGO_GET_PRODUCT, 0 );
				return array(
					'gift_id' => $gift_id > 0 ? $gift_id : $source_id,
					'get_qty' => max( 1, (int) get_option( BundleTypes::OPT_BOGO_GET_QTY, 1 ) ),
					'get_pct' => max( 0, min( 100, (int) get_option( BundleTypes::OPT_BOGO_GET_DISCOUNT, 100 ) ) ),
				);
			default:
				return array();
		}
	}

	/**
	 * Clean a posted claim into { type, source_id, items: id => qty }, or
	 * null when it names no usable source or items. Pure.
	 *
	 * @param mixed $type      Posted bundle type.
	 * @param mixed $source_id Posted source product id.
	 * @param mixed $items     Posted product id => quantity map.
	 * @return array{type:string, source_id:int, items:array<int, int>}|null
	 */
	public static function sanitize_claim( $type, $source_id, $items ): ?array {
		$source = is_scalar( $source_id ) ? (int) $source_id : 0;
		if ( $source <= 0 || ! is_array( $items ) ) {
			return null;
		}
		$clean = array();
		foreach ( $items as $product_id => $qty ) {
			$id  = (int) $product_id;
			$num = is_scalar( $qty ) ? (int) $qty : 0;
			if ( $id <= 0 || $num <= 0 ) {
				continue;
			}
			$clean[ $id ] = min( self::MAX_QTY, $num );
			if ( count( $clean ) >= self::MAX_ITEMS ) {
				break;
			}
		}
		if ( $clean === array() ) {
			return null;
		}
		return array(
			'type'      => BundleTypes::normalize_type( is_scalar( $type ) ? (string) $type : '' ),
			'source_id' => $source,
			'items'     => $clean,
		);
	}

	/**
	 * wc-ajax handler: remember what the shopper picked in the block. One
	 * claim per source product; a new pick for the same product replaces it.
	 */
	public function handle_claim(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- public storefront cart endpoint, nonce-free like WooCommerce's own add_to_cart wc-ajax so cached pages work; it stores product ids only and the discount is recomputed server-side from saved settings.
		$type   = isset( $_POST['type'] ) ? sanitize_key( (string) wp_unslash( $_POST['type'] ) ) : '';
		$source = isset( $_POST['source_id'] ) ? absint( wp_unslash( $_POST['source_id'] ) ) : 0;
		$items  = isset( $_POST['items'] ) && is_array( $_POST['items'] )
			? array_map( 'absint', wp_unslash( $_POST['items'] ) )
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$claim   = self::sanitize_claim( $type, $source, $items );
		$session = function_exists( 'WC' ) ? WC()->session : null;
		if ( $claim === null || ! $session instanceof \WC_Session ) {
			wp_send_json( array( 'ok' => false ) );
		}

		$claims                        = $this->claims( $session );
		$claims[ $claim['source_id'] ] = $claim;
		if ( count( $claims ) > self::MAX_CLAIMS ) {
			$claims = array_slice( $claims, -self::MAX_CLAIMS, null, true );
		}
		$session->set( self::SESSION_KEY, $claims );
		wp_send_json( array( 'ok' => true ) );
	}

	/**
	 * Cart fee hook: charge every claim that is still fully in the cart and
	 * forget the ones that are not.
	 *
	 * @param mixed $cart The cart being calculated.
	 */
	public function apply_discounts( $cart ): void {
		$session = function_exists( 'WC' ) ? WC()->session : null;
		if ( ! $cart instanceof \WC_Cart || ! $session instanceof \WC_Session ) {
			return;
		}
		$claims = $this->claims( $session );
		if ( $claims === array() ) {
			return;
		}

		// A coupon the merchant marked "Individual use only" is not combined
		// with any other discount. This discount is a fee, which WooCommerce's
		// coupon rules do not see, so the check is made here: no fee while
		// such a coupon is on the cart. The claims stay in the session, so
		// the discount returns when the shopper removes that coupon.
		if ( DiscountStacking::individual_use_coupon_applied( $cart ) ) {
			return;
		}

		// Units of each product in the cart (a variation counts toward its
		// parent, which is the id the block and the mined rules use).
		$in_cart = array();
		foreach ( $cart->get_cart() as $item ) {
			$product_id             = (int) ( $item['product_id'] ?? 0 );
			$in_cart[ $product_id ] = ( $in_cart[ $product_id ] ?? 0 ) + (int) ( $item['quantity'] ?? 0 );
		}

		$total = 0.0;
		$kept  = array();
		foreach ( $claims as $claim ) {
			$lines = $this->lines_for( $claim, $in_cart );
			if ( $lines === null ) {
				continue;
			}
			$kept[ $claim['source_id'] ] = $claim;
			$total                      += self::discount(
				$claim['type'],
				self::config_for( $claim['type'], $claim['source_id'] ),
				$lines,
				$claim['source_id']
			);
		}

		if ( count( $kept ) !== count( $claims ) ) {
			$session->set( self::SESSION_KEY, $kept );
		}
		if ( $total > 0.0 ) {
			$cart->add_fee( __( 'Bundle discount', 'marketbasketanalysis' ), -1 * $total, false );
		}
	}

	/**
	 * Price a claim's items from the live catalog, or null when the claim no
	 * longer holds: an item left the cart, is no longer purchasable, or is
	 * not one the block offers for that source product.
	 *
	 * @param array{type:string, source_id:int, items:array<int, int>} $claim
	 * @param array<int, int>                                          $in_cart Product id => units in the cart.
	 * @return array<int, array{product_id:int, price:float, qty:int}>|null
	 */
	private function lines_for( array $claim, array $in_cart ): ?array {
		$allowed = $this->offered_ids( $claim['type'], $claim['source_id'] );
		$lines   = array();
		foreach ( $claim['items'] as $product_id => $qty ) {
			if ( ( $in_cart[ $product_id ] ?? 0 ) < $qty ) {
				return null;
			}
			if ( $allowed !== null && ! in_array( $product_id, $allowed, true ) ) {
				return null;
			}
			$product = wc_get_product( $product_id );
			if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() ) {
				return null;
			}
			$lines[] = array(
				'product_id' => $product_id,
				'price'      => (float) $product->get_price(),
				'qty'        => $qty,
			);
		}
		return $lines;
	}

	/**
	 * The product ids the block offers for a source product, or null when the
	 * type does not draw from the mined recommendations (its discount rule
	 * already names the only products that earn anything).
	 *
	 * @return int[]|null
	 */
	private function offered_ids( string $type, int $source_id ): ?array {
		if ( ! in_array( $type, array( BundleTypes::TYPE_RECOMMENDATIONS, BundleTypes::TYPE_BYOB ), true ) ) {
			return null;
		}
		global $wpdb;
		$ids = array( $source_id );
		// 6 is the most items one block placement can show.
		foreach ( ( new RecommendationsResolver( $wpdb ) )->for_product( $source_id, 6 ) as $rec ) {
			$ids[] = (int) $rec['product_id'];
		}
		return $ids;
	}

	/**
	 * The session's open claims, keyed by source product id.
	 *
	 * @return array<int, array{type:string, source_id:int, items:array<int, int>}>
	 */
	private function claims( \WC_Session $session ): array {
		$raw    = $session->get( self::SESSION_KEY, array() );
		$claims = array();
		foreach ( is_array( $raw ) ? $raw : array() as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$claim = self::sanitize_claim( $entry['type'] ?? '', $entry['source_id'] ?? 0, $entry['items'] ?? null );
			if ( $claim !== null ) {
				$claims[ $claim['source_id'] ] = $claim;
			}
		}
		return $claims;
	}
}
