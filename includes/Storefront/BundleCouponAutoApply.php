<?php
/**
 * Storefront auto-apply for enabled bundle discount coupons.
 *
 * The shopper-facing half of Strategy A ("discount parity"). When a merchant
 * enables a bundle proposal, Service\Mining\BundleCouponManager creates a
 * product-restricted WooCommerce coupon and records it active in the
 * mbawoo_bundle_coupons registry. This class watches the cart and, for each active
 * bundle coupon, applies it the moment EVERY component product is in the cart
 * and removes it again if the shopper drops one, so the price drops without the
 * shopper ever typing a code.
 *
 * Other coupons: the bundle coupon combines with an ordinary coupon (each is
 * its own line in the cart totals) and gives way to one the merchant marked
 * "Individual use only". The rule lives in Storefront\DiscountStacking.
 *
 * Why the cart hook does the gating: a WooCommerce coupon product restriction
 * only requires ONE of its listed products to be present, so the coupon alone
 * cannot express "buy all N to get the discount." The manager stores every
 * component id per coupon; BundleCouponManager::cart_has_all enforces the
 * all-components condition here before applying.
 *
 * Hooked on woocommerce_before_calculate_totals so the applied / removed coupon
 * is reflected in the same totals pass the shopper sees. apply_coupon /
 * remove_coupon re-enter calculation, so a re-entrancy guard keeps the sync
 * from recursing. Every path is guarded on the cart being present and
 * best-effort: a failure here never blocks cart calculation.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Storefront;

use MarketBasketAnalysis\WooCommerce\Service\Mining\BundleCouponManager;

defined( 'ABSPATH' ) || exit;

final class BundleCouponAutoApply {

	/** Re-entrancy guard: apply/remove re-triggers total calculation. */
	private bool $syncing = false;

	public function register_hooks(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'sync_cart_coupons' ), 20, 1 );
	}

	/**
	 * Apply or remove each active bundle coupon to match the live cart: applied
	 * when every one of its component products is present, removed otherwise.
	 *
	 * @param mixed $cart The WC_Cart passed by the hook (falls back to WC()->cart).
	 */
	public function sync_cart_coupons( $cart = null ): void {
		if ( $this->syncing ) {
			return;
		}
		$cart = $this->resolve_cart( $cart );
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		$active = BundleCouponManager::active_coupons();
		if ( $active === array() ) {
			return;
		}

		$cart_product_ids = $this->cart_product_ids( $cart );

		// A coupon the merchant marked "Individual use only" is not combined
		// with a bundle coupon (see DiscountStacking). Bundle coupons are
		// never individual use themselves, so one on the cart is always the
		// shopper's own.
		$individual_use = DiscountStacking::individual_use_coupon_applied( $cart );

		$this->syncing = true;
		try {
			foreach ( $active as $entry ) {
				$code          = (string) $entry['code'];
				$component_ids = $entry['product_ids'];
				if ( $code === '' || $component_ids === array() ) {
					continue;
				}
				$action = DiscountStacking::bundle_coupon_action(
					BundleCouponManager::cart_has_all( $component_ids, $cart_product_ids ),
					$cart->has_discount( $code ),
					$individual_use
				);
				if ( 'apply' === $action ) {
					$cart->apply_coupon( $code );
				} elseif ( 'remove' === $action ) {
					$cart->remove_coupon( $code );
				}
			}
		} catch ( \Throwable $e ) {
			// Best-effort: never break cart calculation over a coupon sync.
			$this->syncing = false;
			return;
		}
		$this->syncing = false;
	}

	/**
	 * Resolve the cart to sync: the one the hook passed when it is a WC_Cart,
	 * else the request cart, else null.
	 *
	 * @param mixed $cart
	 */
	private function resolve_cart( $cart ): ?\WC_Cart {
		if ( $cart instanceof \WC_Cart ) {
			return $cart;
		}
		if ( function_exists( 'WC' ) && WC() instanceof \WooCommerce && WC()->cart instanceof \WC_Cart ) {
			return WC()->cart;
		}
		return null;
	}

	/**
	 * Distinct product ids in the cart (parent product id, matching how the
	 * coupon's component product_ids are stored).
	 *
	 * @return int[]
	 */
	private function cart_product_ids( \WC_Cart $cart ): array {
		$ids = array();
		foreach ( $cart->get_cart() as $item ) {
			$pid = (int) ( $item['product_id'] ?? 0 );
			if ( $pid > 0 ) {
				$ids[ $pid ] = $pid;
			}
		}
		return array_values( $ids );
	}
}
