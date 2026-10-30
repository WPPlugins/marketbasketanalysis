<?php
/**
 * Slide-out cart drawer renderer (WC port of the Shopify cart-drawer
 * theme app embed and the BigCommerce Scripts-API storefront script).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Storefront;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver;

/**
 * Renders an opt-in slide-out mini-cart on cart-bearing storefront
 * pages. The drawer carries two merchandising surfaces:
 *
 *   1. A free-shipping / AOV progress bar toward a merchant-set
 *      threshold (store currency). Under the threshold it shows the
 *      remaining-amount copy; at or above it, the threshold-met copy.
 *   2. One to three in-cart recommendation upsells with a one-click
 *      add-to-cart button. The upsells recompute every time the cart
 *      changes (add / remove / quantity) and always exclude items
 *      already in the cart.
 *
 * Cart read / update uses the platform-native mechanism: the
 * WooCommerce Store API (/wp-json/wc/store/v1/cart) plus the classic
 * cart-fragments refresh, driven from assets/js/cart-drawer.js. The
 * upsell recommendations reuse the SAME scored source as the PDP
 * "Frequently bought together" widget and the post-purchase upsell
 * (Frontend\RecommendationsResolver, reading the latest completed
 * mining job's opportunities). No new recommendation engine is
 * introduced.
 *
 * Graceful by construction: when the drawer is disabled the native
 * cart is untouched and nothing renders. When there are no completed
 * mining jobs, no recommendations for the cart, or the recommendations
 * endpoint is unreachable, the drawer still opens and the native cart
 * still works; only the upsell strip stays empty. The drawer never
 * intercepts the checkout button, so checkout is never broken.
 *
 * Availability: gated on a simple on/off option
 * (mbawoo_cart_drawer_enabled, default off so a merchant opts in). Off by
 * default because it injects a storefront UI affordance the theme didn't
 * ship; the merchant chooses to enable it.
 */
final class CartDrawerRenderer {

	/**
	 * Master toggle option. 'yes' renders the drawer on cart-bearing
	 * pages; anything else (default) suppresses it entirely and leaves
	 * the native cart untouched.
	 */
	public const OPT_ENABLED = 'mbawoo_cart_drawer_enabled';

	/**
	 * Free-shipping / AOV threshold in store currency (major units,
	 * e.g. 75 for 75.00). 0 hides the progress bar entirely. The bar is
	 * informational copy: it does NOT create a shipping method or a
	 * coupon. Pair it with a WooCommerce free-shipping zone whose
	 * minimum-order-amount matches for the discount to apply at
	 * checkout.
	 */
	public const OPT_THRESHOLD = 'mbawoo_cart_drawer_free_shipping_threshold';

	/**
	 * Copy shown while the cart subtotal is below the threshold. The
	 * literal token {remaining} is replaced client-side with the
	 * formatted remaining amount.
	 */
	public const OPT_PROGRESS_COPY = 'mbawoo_cart_drawer_progress_copy';

	/** Copy shown once the cart subtotal meets or exceeds the threshold. */
	public const OPT_SUCCESS_COPY = 'mbawoo_cart_drawer_success_copy';

	/**
	 * Maximum in-cart upsells shown. Clamped to 1..3 — more than three
	 * cross-sell cards in a mini-cart reads as clutter and depresses
	 * conversion.
	 */
	public const OPT_MAX_ITEMS = 'mbawoo_cart_drawer_max_items';

	private const MAX_ITEMS_DEFAULT = 3;
	private const MAX_ITEMS_CEILING = 3;

	/** Script + style handle for the storefront drawer assets. */
	public const ASSET_HANDLE = 'mbawoo-cart-drawer';

	public function register_hooks(): void {
		// Render the drawer markup in the footer so it sits at the end
		// of <body>, outside the theme's layout flow (the dialog is
		// position:fixed, so its DOM position does not shift content).
		add_action( 'wp_footer', array( $this, 'render' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_assets' ) );
	}

	/**
	 * Should the drawer load on this request? Only on cart-bearing
	 * storefront pages (anything where WooCommerce maintains a cart),
	 * and only when enabled. We intentionally load it site-wide on the
	 * front end EXCEPT the checkout + order-received pages, where a
	 * slide-out mini-cart would compete with the checkout flow.
	 */
	private function should_render(): bool {
		if ( get_option( self::OPT_ENABLED, 'no' ) !== 'yes' ) {
			return false;
		}
		if ( is_admin() ) {
			return false;
		}
		if ( ! function_exists( 'WC' ) || ! function_exists( 'is_checkout' ) ) {
			return false;
		}
		// Never on the checkout / order-received pages: the drawer must
		// not compete with the checkout flow there.
		if ( is_checkout() ) {
			return false;
		}
		return true;
	}

	/**
	 * Enqueue the drawer JS + CSS on cart-bearing pages. Loading them
	 * only where the drawer renders keeps us inside WP.org's "only
	 * enqueue what you use" guideline. The script is localized with the
	 * Store API base, the recommendation REST endpoint, the progress-bar
	 * config, and a wp_rest nonce so the cart read/update and upsell
	 * recompute can run client-side.
	 */
	public function maybe_enqueue_assets(): void {
		if ( ! $this->should_render() ) {
			return;
		}

		$base = defined( 'MBAWOO_PLUGIN_URL' ) ? MBAWOO_PLUGIN_URL : plugins_url( '/', dirname( __DIR__, 2 ) . '/marketbasketanalysis.php' );
		$ver  = defined( 'MBAWOO_VERSION' ) ? MBAWOO_VERSION : '0.0.0';

		wp_enqueue_style(
			self::ASSET_HANDLE,
			$base . 'assets/css/cart-drawer.css',
			array(),
			$ver
		);
		wp_register_script(
			self::ASSET_HANDLE,
			$base . 'assets/js/cart-drawer.js',
			array(),
			$ver,
			true
		);

		wp_localize_script(
			self::ASSET_HANDLE,
			'MbawooCartDrawer',
			array(
				// WooCommerce Store API: read + update the native cart.
				'storeApiBase'   => esc_url_raw( rest_url( 'wc/store/v1' ) ),
				// MBA recommendation endpoint: recompute upsells for the
				// current cart, excluding items already in the cart.
				'recsUrl'        => esc_url_raw( rest_url( 'marketbasketanalysis/v1/cart/recommendations' ) ),
				'nonce'          => wp_create_nonce( 'wp_rest' ),
				'currencyFormat' => $this->currency_format(),
				'threshold'      => self::threshold(),
				'maxItems'       => self::max_items(),
				'i18n'           => array(
					'progressCopy' => self::progress_copy(),
					'successCopy'  => self::success_copy(),
					'heading'      => __( 'Your cart', 'marketbasketanalysis' ),
					'recsHeading'  => __( 'Add to your order', 'marketbasketanalysis' ),
					'addToCart'    => __( 'Add', 'marketbasketanalysis' ),
					'checkout'     => __( 'Checkout', 'marketbasketanalysis' ),
					'viewCart'     => __( 'View cart', 'marketbasketanalysis' ),
					'close'        => __( 'Close cart', 'marketbasketanalysis' ),
					'empty'        => __( 'Your cart is empty.', 'marketbasketanalysis' ),
					'remove'       => __( 'Remove item', 'marketbasketanalysis' ),
				),
				'checkoutUrl'    => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '',
				'cartUrl'        => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '',
			)
		);
		wp_enqueue_script( self::ASSET_HANDLE );
	}

	/**
	 * Echo the drawer dialog skeleton into the footer. The JS hydrates
	 * the line items, progress bar, and upsell strip from the Store API
	 * + the recommendations endpoint; this server-side markup is the
	 * accessible shell (dialog semantics, focus targets, live region).
	 *
	 * Rendered hidden so there is no layout shift and no flash before
	 * the JS boots. When the drawer is disabled or this is the checkout
	 * page, render() returns early and nothing is emitted.
	 */
	public function render(): void {
		if ( ! $this->should_render() ) {
			return;
		}
		?>
		<div class="mbawoo-cart-drawer" data-mbawoo-cart-drawer hidden>
			<div class="mbawoo-cart-drawer__overlay" data-mbawoo-cart-overlay tabindex="-1"></div>
			<aside
				class="mbawoo-cart-drawer__panel"
				role="dialog"
				aria-modal="true"
				aria-label="<?php esc_attr_e( 'Your cart', 'marketbasketanalysis' ); ?>"
				data-mbawoo-cart-panel
			>
				<header class="mbawoo-cart-drawer__header">
					<h2 class="mbawoo-cart-drawer__title"><?php esc_html_e( 'Your cart', 'marketbasketanalysis' ); ?></h2>
					<button
						type="button"
						class="mbawoo-cart-drawer__close"
						data-mbawoo-cart-close
						aria-label="<?php esc_attr_e( 'Close cart', 'marketbasketanalysis' ); ?>"
					>&times;</button>
				</header>

				<div class="mbawoo-cart-drawer__progress" data-mbawoo-cart-progress hidden>
					<p class="mbawoo-cart-drawer__progress-copy" data-mbawoo-cart-progress-copy aria-live="polite"></p>
					<div class="mbawoo-cart-drawer__progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" data-mbawoo-cart-progress-bar>
						<span class="mbawoo-cart-drawer__progress-fill" data-mbawoo-cart-progress-fill></span>
					</div>
				</div>

				<div class="mbawoo-cart-drawer__body" data-mbawoo-cart-body aria-live="polite">
					<ul class="mbawoo-cart-drawer__items" data-mbawoo-cart-items></ul>
					<p class="mbawoo-cart-drawer__empty" data-mbawoo-cart-empty hidden><?php esc_html_e( 'Your cart is empty.', 'marketbasketanalysis' ); ?></p>
				</div>

				<section class="mbawoo-cart-drawer__recs" data-mbawoo-cart-recs hidden>
					<h3 class="mbawoo-cart-drawer__recs-heading"><?php esc_html_e( 'Add to your order', 'marketbasketanalysis' ); ?></h3>
					<ul class="mbawoo-cart-drawer__recs-items" data-mbawoo-cart-recs-items></ul>
				</section>

				<footer class="mbawoo-cart-drawer__footer">
					<div class="mbawoo-cart-drawer__subtotal">
						<span><?php esc_html_e( 'Subtotal', 'marketbasketanalysis' ); ?></span>
						<span data-mbawoo-cart-subtotal></span>
					</div>
					<a class="mbawoo-cart-drawer__checkout button alt" data-mbawoo-cart-checkout href="<?php echo esc_url( function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '#' ); ?>">
						<?php esc_html_e( 'Checkout', 'marketbasketanalysis' ); ?>
					</a>
					<a class="mbawoo-cart-drawer__view-cart" href="<?php echo esc_url( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '#' ); ?>">
						<?php esc_html_e( 'View cart', 'marketbasketanalysis' ); ?>
					</a>
				</footer>
			</aside>
		</div>
		<?php
	}

	/**
	 * Resolve the merged, de-duplicated, score-ranked recommendation
	 * list for the current cart. Public so the test suite + the REST
	 * controller can drive selection without going through the WC hook
	 * bus or the JS layer.
	 *
	 * For each product in the cart we pull its top single-antecedent
	 * recommendations from RecommendationsResolver (same scoring as the
	 * PDP widget), keep the highest score seen for any candidate,
	 * EXCLUDE anything already in the cart, then sort by score
	 * descending and truncate to $max_items.
	 *
	 * Multi-item kit rules (a + b → c) are layered in alongside the
	 * single-antecedent recs: RecommendationsResolver::resolve_multi_item
	 * surfaces every genuine FP-Growth bundle whose full antecedent set is
	 * a subset of the cart, scored on the same opportunity rank, so a
	 * mined kit completion fires once the shopper holds all of its
	 * antecedent products. Bundle and single candidates merge through the
	 * SAME keep-highest-score-per-candidate map below, so a candidate
	 * reachable both ways keeps its strongest score and the final ranking
	 * stays score-descending.
	 *
	 * Mirrors PostPurchaseRenderer::recommendations_for_order so the two
	 * surfaces rank identically; the only difference is the exclusion
	 * set is the live cart rather than the placed order.
	 *
	 * @param int[] $cart_product_ids Product ids currently in the cart.
	 * @return array<int, array{product_id:int, confidence:float, lift:float, score:float}>
	 */
	public function recommendations_for_cart( array $cart_product_ids, int $max_items ): array {
		$cart_product_ids = array_values( array_unique( array_filter( array_map( 'intval', $cart_product_ids ) ) ) );
		if ( $cart_product_ids === array() ) {
			return array();
		}
		$max_items = max( 1, min( self::MAX_ITEMS_CEILING, $max_items ) );

		$resolver = $this->resolver();
		$in_cart  = array_fill_keys( $cart_product_ids, true );

		// Pull a few extra per source so the merge has headroom after
		// in-cart exclusion (the resolver caps at 6).
		$per_source = max( $max_items + 2, 4 );

		$best  = array();
		$merge = static function ( array $rec ) use ( &$best, $in_cart ): void {
			$cid = (int) $rec['product_id'];
			if ( $cid <= 0 || isset( $in_cart[ $cid ] ) ) {
				return;
			}
			$score = (float) $rec['score'];
			if ( ! isset( $best[ $cid ] ) || $score > $best[ $cid ]['score'] ) {
				$best[ $cid ] = array(
					'product_id' => $cid,
					'confidence' => (float) $rec['confidence'],
					'lift'       => (float) $rec['lift'],
					'score'      => $score,
				);
			}
		};

		foreach ( $cart_product_ids as $pid ) {
			foreach ( $resolver->for_product( $pid, $per_source ) as $rec ) {
				$merge( $rec );
			}
		}

		// Multi-item kit completions: every mined bundle whose full
		// antecedent set is a subset of the cart. Merged through the same
		// keep-highest-score map so a candidate reachable as both a
		// single-antecedent rec and a kit consequent keeps its best score.
		foreach ( $resolver->resolve_multi_item( $cart_product_ids, $per_source ) as $rec ) {
			$merge( $rec );
		}

		if ( $best === array() ) {
			return array();
		}

		$rows = array_values( $best );
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				// Score descending; product_id ascending as a stable
				// tie-break so the ordering is deterministic across runs.
				if ( $a['score'] === $b['score'] ) {
					return $a['product_id'] <=> $b['product_id'];
				}
				return $b['score'] <=> $a['score'];
			}
		);

		return array_slice( $rows, 0, $max_items );
	}

	/**
	 * Read the configured max-items setting, clamped to 1..3. Falls back
	 * to the default when unset or out of range.
	 */
	public static function max_items(): int {
		$raw = (int) get_option( self::OPT_MAX_ITEMS, self::MAX_ITEMS_DEFAULT );
		if ( $raw < 1 || $raw > self::MAX_ITEMS_CEILING ) {
			return self::MAX_ITEMS_DEFAULT;
		}
		return $raw;
	}

	/**
	 * Read the free-shipping threshold (store currency, major units),
	 * clamped to non-negative. 0 means "no progress bar".
	 */
	public static function threshold(): float {
		$raw = (float) get_option( self::OPT_THRESHOLD, 0 );
		return $raw > 0 ? $raw : 0.0;
	}

	/**
	 * Under-threshold progress copy. Falls back to a sensible default
	 * when the option is empty so the bar is never copy-less.
	 */
	public static function progress_copy(): string {
		$copy = trim( (string) get_option( self::OPT_PROGRESS_COPY, '' ) );
		if ( $copy === '' ) {
			$copy = __( 'You are {remaining} away from free shipping.', 'marketbasketanalysis' );
		}
		return $copy;
	}

	/** Threshold-met success copy, with a sensible default. */
	public static function success_copy(): string {
		$copy = trim( (string) get_option( self::OPT_SUCCESS_COPY, '' ) );
		if ( $copy === '' ) {
			$copy = __( 'You have unlocked free shipping.', 'marketbasketanalysis' );
		}
		return $copy;
	}

	/**
	 * The store's currency formatting bits the JS needs to render money
	 * client-side without a second round-trip. Mirrors the values
	 * WooCommerce uses for wc_price(). Falls back to a plain dollar
	 * format when WooCommerce currency helpers are unavailable.
	 *
	 * @return array{symbol:string, position:string, decimals:int, decimalSep:string, thousandSep:string}
	 */
	private function currency_format(): array {
		if ( ! function_exists( 'get_woocommerce_currency_symbol' ) ) {
			return array(
				'symbol'      => '$',
				'position'    => 'left',
				'decimals'    => 2,
				'decimalSep'  => '.',
				'thousandSep' => ',',
			);
		}
		return array(
			'symbol'      => html_entity_decode( get_woocommerce_currency_symbol() ),
			'position'    => (string) get_option( 'woocommerce_currency_pos', 'left' ),
			'decimals'    => (int) wc_get_price_decimals(),
			'decimalSep'  => (string) wc_get_price_decimal_separator(),
			'thousandSep' => (string) wc_get_price_thousand_separator(),
		);
	}

	/**
	 * Build the RecommendationsResolver against the global $wpdb.
	 * Isolated so tests can substitute a fake by subclassing. Mirrors
	 * PostPurchaseRenderer::resolver().
	 */
	protected function resolver(): RecommendationsResolver {
		return new RecommendationsResolver( $GLOBALS['wpdb'] );
	}
}
