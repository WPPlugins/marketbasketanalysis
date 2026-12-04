<?php
/**
 * How the plugin's bundle discounts combine with a shopper's coupons.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * One rule, shared by both bundle discounts (the auto-applied bundle coupon
 * in BundleCouponAutoApply and the bundle builder fee in
 * BundleBuilderDiscount), and it is WooCommerce's own:
 *
 *   - A coupon the merchant marked "Individual use only" is not combined
 *     with anything else. While one is on the cart, no bundle discount is
 *     given. The shopper keeps the coupon they chose; the bundle discount
 *     comes back by itself when that coupon leaves the cart.
 *   - Any other coupon combines with a bundle discount, the way two ordinary
 *     WooCommerce coupons combine. Each discount is its own line in the cart
 *     totals (the coupon line, the bundle coupon line, the "Bundle discount"
 *     fee line), so nothing is taken off without the shopper and the
 *     merchant seeing it.
 *
 * The bundle builder discount is a cart fee, which WooCommerce's coupon
 * rules know nothing about: without this check it would be given on top of
 * an individual-use coupon. The bundle coupon is a real coupon, so
 * WooCommerce already refuses it next to an individual-use coupon, but it
 * refuses with an error notice on every cart calculation; checking first
 * keeps the cart quiet.
 */
final class DiscountStacking {

	/**
	 * True when the cart holds a coupon marked "Individual use only".
	 *
	 * @param mixed $cart The cart being calculated.
	 */
	public static function individual_use_coupon_applied( $cart ): bool {
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_coupons' ) ) {
			return false;
		}
		try {
			$coupons = $cart->get_coupons();
		} catch ( \Throwable $e ) {
			return false;
		}
		return self::any_individual_use( is_array( $coupons ) ? $coupons : array() );
	}

	/**
	 * True when any coupon in the list is marked "Individual use only".
	 *
	 * @param array<int|string, mixed> $coupons Applied coupons (WC_Coupon objects).
	 */
	public static function any_individual_use( array $coupons ): bool {
		foreach ( $coupons as $coupon ) {
			if ( is_object( $coupon ) && method_exists( $coupon, 'get_individual_use' ) && $coupon->get_individual_use() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What the auto-apply does with one bundle coupon. Pure.
	 *
	 * @param bool $has_all        Every product of the bundle is in the cart.
	 * @param bool $is_applied     The bundle coupon is on the cart now.
	 * @param bool $individual_use An "Individual use only" coupon is on the cart.
	 * @return string 'apply', 'remove' or 'none'.
	 */
	public static function bundle_coupon_action( bool $has_all, bool $is_applied, bool $individual_use ): string {
		$should_apply = $has_all && ! $individual_use;
		if ( $should_apply && ! $is_applied ) {
			return 'apply';
		}
		if ( ! $should_apply && $is_applied ) {
			return 'remove';
		}
		return 'none';
	}
}
