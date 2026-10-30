<?php
/**
 * Bundle discount coupon manager (WooCommerce).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Mining;

defined( 'ABSPATH' ) || exit;

/**
 * Turns an ENABLED bundle proposal into a real WooCommerce discount, closing
 * the "discount parity" gap: before this, approving a proposal only advanced
 * the BundleProposal state machine and rendered the Frequently-Bought-Together
 * widget, and the merchant had to hand-create a coupon for the price to drop.
 * Now enabling a proposal auto-creates (or updates) a WC_Coupon restricted to
 * the bundle's component products, and Storefront\BundleCouponAutoApply applies
 * it to the cart when every component is present, so the shopper sees the price
 * drop without typing a code.
 *
 * Responsibilities:
 *   1. COUPON CRUD: create / update a WC_Coupon from a proposal's discount type
 *      (percent -> 'percent', fixed -> 'fixed_cart') and value, restricted to
 *      the bundle's component product ids. Idempotent: the coupon code is
 *      deterministic per proposal, and WC_Coupon loads an existing coupon by
 *      code, so re-enabling updates the same coupon rather than duplicating it.
 *   2. REGISTRY: a small wp_option map (mbawoo_bundle_coupons, keyed by proposal
 *      id) records each coupon's id + code + component ids + active flag. The
 *      storefront auto-apply reads the active entries cheaply, without scanning
 *      every coupon on the store.
 *   3. LIFECYCLE: disabling / un-enabling a proposal deletes its coupon and
 *      marks the registry entry inactive, so the auto-apply stops applying it.
 *
 * The coupon code carries the "mba-bundle" marker Service\Reporting\
 * AttributionCapture already keys on, with the originating rule id as its
 * trailing segment when resolvable, so an order that redeems the coupon is
 * credited to the right opportunity in the Reports surface.
 *
 * The pure surface (code derivation, discount-type mapping, the "cart contains
 * every component" predicate, the registry bookkeeping over options) is
 * WooCommerce-free so it unit-tests without a live store; the WC_Coupon glue is
 * guarded on class_exists / function_exists and swallows every failure so a
 * coupon-write problem can never break the merchant's enable action.
 *
 * WooCommerce realization of Strategy A ("discount parity") from
 * docs/bundle-publishing-by-platform.md. The BigCommerce analog is a live cart
 * discount promotion; WooCommerce has no store-scoped promotion API, so a
 * product-restricted coupon plus a cart-hook gate is the equivalent.
 */
final class BundleCouponManager {

	/**
	 * wp_option holding the proposal-id -> coupon entry map. Each entry is
	 * { coupon_id:int, code:string, product_ids:int[], active:bool }. The
	 * storefront auto-apply reads the active entries from here.
	 */
	public const OPTION = 'mbawoo_bundle_coupons';

	/**
	 * Coupon-code marker. Matches Service\Reporting\AttributionCapture's
	 * BUNDLE_COUPON_PREFIX so a redeemed bundle coupon is attributed. The
	 * trailing segment is the originating rule id when resolvable.
	 */
	public const CODE_PREFIX = 'mba-bundle';

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Map a proposal discount type onto a WooCommerce coupon discount type.
	 * A percent bundle discounts only its component products ('percent' with a
	 * product restriction); a fixed bundle takes the amount off the cart once
	 * the components are present ('fixed_cart').
	 */
	public static function map_discount_type( string $discount_type ): string {
		return $discount_type === BundleProposalService::DISCOUNT_FIXED
			? 'fixed_cart'
			: 'percent';
	}

	/**
	 * Deterministic coupon code for a proposal. Carries the "mba-bundle"
	 * marker plus the originating rule id when known (so attribution can
	 * resolve the opportunity), falling back to a proposal-scoped suffix for a
	 * proposal that outlived its source opportunity.
	 */
	public static function coupon_code( int $rule_id, int $proposal_id ): string {
		$suffix = $rule_id > 0 ? (string) $rule_id : ( 'p' . $proposal_id );
		return self::CODE_PREFIX . '-' . $suffix;
	}

	/**
	 * Pure predicate: does the cart contain EVERY bundle component? WooCommerce
	 * product restrictions only require ONE listed product to be present, so
	 * the "buy all N to get the discount" condition is enforced here in the
	 * cart hook rather than by the coupon itself.
	 *
	 * @param int[] $component_ids
	 * @param int[] $cart_product_ids
	 */
	public static function cart_has_all( array $component_ids, array $cart_product_ids ): bool {
		$components = array();
		foreach ( $component_ids as $id ) {
			$int = (int) $id;
			if ( $int > 0 ) {
				$components[ $int ] = true;
			}
		}
		if ( $components === array() ) {
			return false;
		}
		$cart = array();
		foreach ( $cart_product_ids as $id ) {
			$int = (int) $id;
			if ( $int > 0 ) {
				$cart[ $int ] = true;
			}
		}
		foreach ( array_keys( $components ) as $id ) {
			if ( ! isset( $cart[ $id ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Decode a proposal's stored JSON int[] of component product ids into a
	 * clean, de-duplicated positive-int list.
	 *
	 * @param array<string, mixed> $proposal
	 * @return int[]
	 */
	public static function component_ids( array $proposal ): array {
		$decoded = json_decode( (string) ( $proposal['product_ids'] ?? '[]' ), true );
		$ids     = is_array( $decoded ) ? $decoded : array();
		$clean   = array();
		foreach ( $ids as $id ) {
			$int = (int) $id;
			if ( $int > 0 ) {
				$clean[ $int ] = $int;
			}
		}
		return array_values( $clean );
	}

	/**
	 * The store's ACTIVE bundle coupons, each as { code, product_ids }, read
	 * from the registry option. The storefront auto-apply calls this on the
	 * cart-calculate hook, so it stays a single autoloaded option read.
	 *
	 * @return array<int, array{code:string, product_ids:int[]}>
	 */
	public static function active_coupons(): array {
		$map = get_option( self::OPTION, array() );
		if ( ! is_array( $map ) ) {
			return array();
		}
		$out = array();
		foreach ( $map as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['active'] ) ) {
				continue;
			}
			$code = (string) ( $entry['code'] ?? '' );
			$ids  = array();
			foreach ( (array) ( $entry['product_ids'] ?? array() ) as $id ) {
				$int = (int) $id;
				if ( $int > 0 ) {
					$ids[] = $int;
				}
			}
			if ( $code === '' || $ids === array() ) {
				continue;
			}
			$out[] = array(
				'code'        => $code,
				'product_ids' => $ids,
			);
		}
		return $out;
	}

	/**
	 * Build the registry entry for a proposal (deterministic, no WC I/O). The
	 * rule-id lookup is best-effort: it makes the coupon code attributable when
	 * the source opportunity is still live, and falls back to a proposal-scoped
	 * code otherwise.
	 *
	 * @param array<string, mixed> $proposal
	 * @return array{proposal_id:int, code:string, product_ids:int[], discount_type:string, discount_value:float}
	 */
	public function build_entry( array $proposal ): array {
		$proposal_id = (int) ( $proposal['id'] ?? 0 );
		$rule_id     = $this->rule_id_for_proposal( $proposal );
		return array(
			'proposal_id'    => $proposal_id,
			'code'           => self::coupon_code( $rule_id, $proposal_id ),
			'product_ids'    => self::component_ids( $proposal ),
			'discount_type'  => BundleProposalService::resolve_discount_type( (string) ( $proposal['discount_type'] ?? '' ) ),
			'discount_value' => (float) ( $proposal['discount_value'] ?? 0.0 ),
		);
	}

	/**
	 * Create or update the WooCommerce coupon for a now-enabled proposal and
	 * record it active in the registry. Idempotent: the deterministic code +
	 * WC_Coupon's load-by-code means a re-enable updates the same coupon. A
	 * proposal with no components or a non-positive discount value records no
	 * coupon (there is nothing to discount).
	 *
	 * Best-effort: any WC failure resolves to ok=false without throwing, so the
	 * merchant's enable action is never broken by a coupon-write problem.
	 *
	 * @param array<string, mixed> $proposal
	 * @return array{ok:bool, coupon_id?:int, code?:string, reason?:string}
	 */
	public function sync_enabled( array $proposal ): array {
		$entry = $this->build_entry( $proposal );
		if ( $entry['product_ids'] === array() || $entry['discount_value'] <= 0.0 ) {
			return array(
				'ok'     => false,
				'reason' => 'no_discount',
			);
		}
		$coupon_id          = $this->write_coupon( $entry );
		$entry['coupon_id'] = $coupon_id;
		$entry['active']    = $coupon_id > 0;
		$this->remember( $entry['proposal_id'], $entry );
		return array(
			'ok'        => $coupon_id > 0,
			'coupon_id' => $coupon_id,
			'code'      => $entry['code'],
		);
	}

	/**
	 * Delete the coupon for an un-enabled / disabled / rejected proposal and
	 * mark its registry entry inactive so the auto-apply stops applying it. A
	 * no-op when the proposal never had a coupon.
	 *
	 * @param array<string, mixed> $proposal
	 */
	public function disable( array $proposal ): void {
		$proposal_id = (int) ( $proposal['id'] ?? 0 );
		if ( $proposal_id <= 0 ) {
			return;
		}
		$code = $this->registered_code( $proposal_id );
		if ( $code === '' ) {
			$code = $this->build_entry( $proposal )['code'];
		}
		$this->delete_coupon( $code );
		$this->set_inactive( $proposal_id );
	}

	/**
	 * Resolve a proposal's originating rule id from its source opportunity, or
	 * 0 when the opportunity is gone. The coupon code carries this so a
	 * redeemed coupon attributes to the right opportunity.
	 *
	 * @param array<string, mixed> $proposal
	 */
	private function rule_id_for_proposal( array $proposal ): int {
		$opportunity_id = (int) ( $proposal['opportunity_id'] ?? 0 );
		if ( $opportunity_id <= 0 ) {
			return 0;
		}
		$table = $this->wpdb->prefix . 'mbawoo_opportunities';
		$rule  = $this->wpdb->get_var(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; value bound below.
				"SELECT rule_id FROM {$table} WHERE opportunity_id = %d LIMIT 1",
				$opportunity_id
			)
		);
		return $rule === null ? 0 : (int) $rule;
	}

	/** The coupon code recorded for a proposal in the registry, or '' if none. */
	private function registered_code( int $proposal_id ): string {
		$map = get_option( self::OPTION, array() );
		if ( is_array( $map ) && isset( $map[ $proposal_id ]['code'] ) ) {
			return (string) $map[ $proposal_id ]['code'];
		}
		return '';
	}

	/**
	 * Upsert a proposal's registry entry.
	 *
	 * @param array<string, mixed> $entry
	 */
	private function remember( int $proposal_id, array $entry ): void {
		$map = get_option( self::OPTION, array() );
		if ( ! is_array( $map ) ) {
			$map = array();
		}
		$map[ $proposal_id ] = $entry;
		update_option( self::OPTION, $map, false );
	}

	/** Flag a proposal's registry entry inactive (leaves the record for audit). */
	private function set_inactive( int $proposal_id ): void {
		$map = get_option( self::OPTION, array() );
		if ( ! is_array( $map ) || ! isset( $map[ $proposal_id ] ) ) {
			return;
		}
		$map[ $proposal_id ]['active'] = false;
		update_option( self::OPTION, $map, false );
	}

	/**
	 * Write (create or update) the WooCommerce coupon for an entry, returning
	 * the coupon id or 0. Guarded on WC_Coupon; swallows every failure.
	 *
	 * @param array{proposal_id:int, code:string, product_ids:int[], discount_type:string, discount_value:float} $entry
	 */
	private function write_coupon( array $entry ): int {
		if ( ! class_exists( '\WC_Coupon' ) ) {
			return 0;
		}
		try {
			// WC_Coupon( $code ) loads an existing coupon with that code, so a
			// re-enable updates in place rather than minting a duplicate.
			$coupon = new \WC_Coupon( $entry['code'] );
			$coupon->set_code( $entry['code'] );
			$coupon->set_discount_type( self::map_discount_type( $entry['discount_type'] ) );
			$coupon->set_amount( (float) $entry['discount_value'] );
			$coupon->set_product_ids( $entry['product_ids'] );
			// Not individual-use, so a bundle discount stacks with a store-wide
			// coupon the shopper may also hold.
			$coupon->set_individual_use( false );
			$coupon->set_exclude_sale_items( false );
			$coupon->set_description(
				__( 'Auto-managed MarketBasketAnalysis bundle discount. Applies when every bundle item is in the cart.', 'marketbasketanalysis' )
			);
			if ( method_exists( $coupon, 'update_meta_data' ) ) {
				$coupon->update_meta_data( '_mbawoo_bundle_proposal_id', (string) (int) $entry['proposal_id'] );
			}
			return (int) $coupon->save();
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/** Delete a coupon by code. Guarded + best-effort. */
	private function delete_coupon( string $code ): void {
		if ( $code === '' || ! function_exists( 'wc_get_coupon_id_by_code' ) || ! class_exists( '\WC_Coupon' ) ) {
			return;
		}
		try {
			$coupon_id = (int) wc_get_coupon_id_by_code( $code );
			if ( $coupon_id > 0 ) {
				$coupon = new \WC_Coupon( $coupon_id );
				$coupon->delete( true );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}
}
