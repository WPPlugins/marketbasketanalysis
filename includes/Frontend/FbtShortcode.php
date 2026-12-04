<?php
/**
 * [mbawoo_fbt] shortcode — Frequently Bought Together widget for the
 * storefront. Renders a checkbox-prefixed list of recommendations
 * for the current product (or one passed explicitly).
 *
 * The Gutenberg block (Frontend\FbtBlock) wraps this same template;
 * the shortcode is the canonical render path. Theme builders can
 * also call the template tag directly via mbawoo_render_fbt().
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Frontend;

use MarketBasketAnalysis\WooCommerce\FeatureFlags;
use MarketBasketAnalysis\WooCommerce\Rest\ExperimentImpressionController;
use MarketBasketAnalysis\WooCommerce\Service\Experiment\Catalog;
use MarketBasketAnalysis\WooCommerce\Service\Experiment\Conversion;
use MarketBasketAnalysis\WooCommerce\Service\Experiment\Experiment;

defined( 'ABSPATH' ) || exit;

final class FbtShortcode {

	public const TAG = 'mbawoo_fbt';

	/** Script handle for the storefront impression beacon. */
	public const BEACON_HANDLE = 'mbawoo-fbt-beacon';

	public function register_hooks(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
		// Register (not enqueue) the beacon up front so render() can
		// localize + enqueue it only on pages the widget actually shows.
		add_action( 'wp_enqueue_scripts', array( $this, 'register_beacon' ) );
		// The widget's "Add all to cart" form. wp_loaded at priority 20 is
		// where WooCommerce runs its own add-to-cart form handler: the cart
		// and session are loaded and no output has started.
		add_action( 'wp_loaded', array( $this, 'handle_add_all' ), 20 );
	}

	/** Form field carrying the product ids of the combined add-to-cart. */
	public const ADD_ALL_FIELD = 'mbawoo_fbt_add_all';

	/** Most products one combined add accepts (the widget shows up to 6). */
	private const ADD_ALL_MAX = 6;

	/**
	 * Clean the posted product ids of a combined add: positive, unique,
	 * capped at the most the widget can show. Pure.
	 *
	 * @param mixed $raw The posted field (an array of ids).
	 * @return int[]
	 */
	public static function add_all_ids( $raw ): array {
		$ids = array();
		foreach ( is_array( $raw ) ? $raw : array() as $value ) {
			$id = is_scalar( $value ) ? (int) $value : 0;
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		return array_slice( array_values( $ids ), 0, self::ADD_ALL_MAX );
	}

	/**
	 * Whether a product can go into the cart with one click and no choices:
	 * a visible, purchasable, in-stock simple product. The combined button
	 * covers exactly these; a product that needs options keeps its own
	 * button, which leads to its page.
	 */
	public static function is_one_click( \WC_Product $product ): bool {
		return $product->is_type( 'simple' )
			&& $product->is_visible()
			&& $product->is_purchasable()
			&& $product->is_in_stock();
	}

	/**
	 * Add every product of the widget's "Add all to cart" form to the cart
	 * in one request, then send the shopper where WooCommerce sends them
	 * after any add (the cart, or back to the page with the "added" notice).
	 */
	public function handle_add_all(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- public storefront add-to-cart, nonce-free like WooCommerce's own add-to-cart form so it works on cached pages; it only adds publicly purchasable products to the visitor's own cart.
		if ( ! isset( $_POST[ self::ADD_ALL_FIELD ] ) ) {
			return;
		}
		$ids = self::add_all_ids( array_map( 'absint', (array) wp_unslash( $_POST[ self::ADD_ALL_FIELD ] ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $ids === array() || ! function_exists( 'WC' ) || ! WC()->cart instanceof \WC_Cart ) {
			return;
		}

		$added = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product instanceof \WC_Product || ! self::is_one_click( $product ) ) {
				continue;
			}
			if ( WC()->cart->add_to_cart( $id, 1 ) !== false ) {
				$added[ $id ] = 1;
			}
		}
		if ( $added === array() ) {
			return;
		}

		wc_add_to_cart_message( $added, true );
		$target = 'yes' === get_option( 'woocommerce_cart_redirect_after_add' )
			? wc_get_cart_url()
			: wp_get_referer();
		wp_safe_redirect( is_string( $target ) && $target !== '' ? $target : wc_get_cart_url() );
		exit;
	}

	/**
	 * Register the impression-beacon script handle. Enqueued from
	 * render() only when the widget is shown for a running experiment,
	 * so we never load it on pages without the widget.
	 */
	public function register_beacon(): void {
		$src = MBAWOO_PLUGIN_URL . 'assets/js/fbt-experiment.js';
		wp_register_script( self::BEACON_HANDLE, $src, array(), MBAWOO_VERSION, true );
	}

	/**
	 * Resolve (or mint) the FBT session id for this shopper. Read from
	 * the mbawoo_fbt_session cookie; if absent we mint a uuid and set the
	 * cookie so the impression beacon + the order-attribution join key on
	 * the same value. The cookie is functional (split assignment +
	 * conversion attribution), not tracking/advertising, and carries no
	 * PII. Falls back to a per-request id when headers are already sent.
	 *
	 * httponly is true: no storefront JS ever sees the session id. The
	 * beacon (assets/js/fbt-experiment.js) sends no session id at all;
	 * the impression endpoint reads it from this cookie server-side and
	 * the beacon's nonce is bound to it (see enqueue_beacon). PHP is the
	 * only reader (this method, Rest\ExperimentImpressionController, and
	 * Service\Experiment\Conversion).
	 *
	 * Only the canonical UUID shape wp_generate_uuid4() mints is reused
	 * (ExperimentImpressionController::sanitize_session_id); a cookie in
	 * any other shape is replaced with a fresh id.
	 */
	private function resolve_session_id(): string {
		$cookie = ExperimentImpressionController::session_id_from_cookie();
		if ( '' !== $cookie ) {
			return $cookie;
		}
		$session = (string) wp_generate_uuid4();
		if ( ! headers_sent() ) {
			// 30-day lifetime matches the conversion lookback window.
			setcookie(
				Conversion::SESSION_COOKIE,
				$session,
				array(
					'expires'  => time() + 2592000,
					'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
					'samesite' => 'Lax',
					'secure'   => is_ssl(),
					'httponly' => true,
				)
			);
			$_COOKIE[ Conversion::SESSION_COOKIE ] = $session;
		}
		return $session;
	}

	/**
	 * @param array<string, string>|string $atts
	 */
	public function render( $atts = array(), ?string $content = null ): string {
		$atts = shortcode_atts(
			array(
				'product_id' => '',
				'limit'      => '3',
				'heading'    => __( 'Frequently bought together', 'marketbasketanalysis' ),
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

		// One widget per product page: when the one-click product-page
		// placement is on and the widget is already printed for this
		// product, a block or shortcode further down prints nothing.
		if ( FbtAutoPlacement::is_enabled() && FbtAutoPlacement::was_rendered( $product_id ) ) {
			return '';
		}

		$limit = max( 1, min( 6, (int) $atts['limit'] ) );

		global $wpdb;
		$resolver = new RecommendationsResolver( $wpdb );
		$recs     = $this->resolve_recommendations( $resolver, $product_id, $limit );
		if ( $recs === array() ) {
			return '';
		}

		// A/B split: if a fbt_recs experiment is running, bucket this
		// shopper deterministically. Control suppresses the widget (the
		// shopper sees no recommendations); treatment shows the mined
		// recs. With no running experiment every shopper gets the widget
		// (pre-experiment behavior). The arm + impression are computed /
		// recorded server-side via the beacon so the browser can never
		// flip arms. See Service\Experiment\Experiment::assign_arm.
		// Off behind EXPERIMENTS_ENABLED: no split, every shopper sees the
		// widget and no beacon is sent.
		$experiment = FeatureFlags::experiments_enabled()
			? ( new Experiment( $wpdb ) )->get_running( Catalog::SURFACE_FBT_RECS )
			: null;
		$session_id = '';
		if ( null !== $experiment ) {
			$session_id = $this->resolve_session_id();
			$arm        = Experiment::assign_arm(
				(int) $experiment['experiment_id'],
				$session_id,
				(int) $experiment['traffic_split_pct']
			);
			if ( Experiment::ARM_CONTROL === $arm ) {
				// Control arm: suppress the widget entirely. We still want
				// an impression recorded for the control exposure, so the
				// beacon fires from an invisible marker node.
				$this->enqueue_beacon( $product_id, $session_id, array() );
				return $this->control_marker( $product_id );
			}
		}

		// Enqueue widget CSS once per request. Done here rather than
		// on wp_enqueue_scripts so we only pay the file cost on pages
		// where the shortcode actually renders.
		if ( ! wp_style_is( 'mbawoo-fbt', 'enqueued' ) ) {
			wp_enqueue_style(
				'mbawoo-fbt',
				MBAWOO_PLUGIN_URL . 'assets/css/fbt.css',
				array(),
				MBAWOO_VERSION
			);
		}

		ob_start();
		// Template-overridable: themes can ship their own
		// `templates/marketbasketanalysis/fbt-widget.php` to swap markup.
		$theme_override = locate_template( 'marketbasketanalysis/fbt-widget.php' );
		$template       = $theme_override !== ''
			? $theme_override
			: MBAWOO_PLUGIN_DIR . 'templates/fbt-widget.php';

		// Make template variables explicit. extract() would be
		// shorter but obscures the contract.
		$mbawoo_product_id      = $product_id;
		$mbawoo_limit           = $limit;
		$mbawoo_heading         = (string) $atts['heading'];
		$mbawoo_recommendations = $recs;

		include $template;

		$markup = (string) ob_get_clean();

		// Treatment exposure under a running experiment: fire the
		// impression beacon with the surfaced recommendation ids so the
		// conversion join can match a purchased rec back to this arm.
		if ( null !== $experiment ) {
			$recommended_ids = array();
			foreach ( $recs as $rec ) {
				$rid = (int) $rec['product_id'];
				if ( $rid > 0 ) {
					$recommended_ids[] = $rid;
				}
			}
			$this->enqueue_beacon( $product_id, $session_id, $recommended_ids );
		}

		if ( $markup !== '' ) {
			FbtAutoPlacement::mark_rendered( $product_id );
		}
		return $markup;
	}

	/**
	 * Resolve the recommendation list for the FBT widget: the trigger
	 * product's single-antecedent recs (a → b) merged with any multi-item
	 * kit completions (a + b → c) whose full antecedent set is a subset of
	 * the current kit (the trigger product plus whatever the shopper
	 * already has in the cart). The kit path surfaces the genuine
	 * FP-Growth bundles the engine mines, which the single-antecedent
	 * lookup can never reach.
	 *
	 * Both sources merge through one keep-highest-score-per-candidate map
	 * so a product reachable both ways keeps its strongest score, items
	 * already in the kit are excluded, and the result is ranked score
	 * descending and truncated to $limit. When no cart context is
	 * available (the shopper has an empty cart, or WooCommerce's cart is
	 * not loaded on this request) the kit set is just the trigger product,
	 * which has fewer than two members so resolve_multi_item() short
	 * circuits and the widget shows exactly the single-antecedent recs it
	 * always did.
	 *
	 * @return array<int, array{product_id:int, confidence:float, lift:float, score:float}>
	 */
	private function resolve_recommendations( RecommendationsResolver $resolver, int $product_id, int $limit ): array {
		$kit_set = $this->current_kit_set( $product_id );
		$in_kit  = array_fill_keys( $kit_set, true );

		$best  = array();
		$merge = static function ( array $rec ) use ( &$best, $in_kit ): void {
			$cid = (int) $rec['product_id'];
			// Never recommend a product already part of the kit (trigger
			// product or an item the shopper already holds).
			if ( $cid <= 0 || isset( $in_kit[ $cid ] ) ) {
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

		foreach ( $resolver->for_product( $product_id, $limit ) as $rec ) {
			$merge( $rec );
		}
		foreach ( $resolver->resolve_multi_item( $kit_set, $limit ) as $rec ) {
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

		return array_slice( $rows, 0, $limit );
	}

	/**
	 * Build the kit set for the multi-item match: the trigger product
	 * plus every product currently in the shopper's cart. Used as the
	 * subset test for kit (a + b → c) rules so a bundle completion fires
	 * only when the shopper holds all of its antecedent products.
	 *
	 * Reads the live WooCommerce cart when one is available; degrades to
	 * just the trigger product when WooCommerce is not loaded, the cart
	 * is empty, or this runs outside a cart-bearing request. The trigger
	 * product is always first so the set is never empty.
	 *
	 * @return int[] De-duplicated product ids, trigger product first.
	 */
	private function current_kit_set( int $product_id ): array {
		$ids = array( $product_id );

		if ( ! function_exists( 'WC' ) ) {
			return array_values( array_unique( $ids ) );
		}

		// WC()->cart is null until the cart bootstraps (admin, REST, early
		// front-end), so guard rather than trusting the cart is present.
		$cart = WC()->cart;
		if ( $cart === null ) {
			return array_values( array_unique( $ids ) );
		}

		foreach ( $cart->get_cart() as $item ) {
			if ( is_array( $item ) && isset( $item['product_id'] ) ) {
				$pid = (int) $item['product_id'];
				if ( $pid > 0 ) {
					$ids[] = $pid;
				}
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Localize + enqueue the impression beacon. The arm is NOT passed
	 * (the REST endpoint recomputes it server-side), and neither is the
	 * session id: the endpoint reads it from the httpOnly session cookie.
	 * The widget gets the trigger product, the surfaced recs, the REST
	 * url, a nonce bound to this shopper's session
	 * (ExperimentImpressionController::nonce_action), and the page's
	 * `wp_rest` nonce, which only keeps core's REST cookie check from
	 * dropping a logged-in shopper's identity.
	 *
	 * Skipped when the session id is not the one in the cookie (the
	 * cookie could not be set because headers were already sent): the
	 * endpoint would reject that beacon anyway.
	 *
	 * @param array<int, int> $recommended_ids
	 */
	private function enqueue_beacon( int $product_id, string $session_id, array $recommended_ids ): void {
		if ( '' === $session_id || ExperimentImpressionController::session_id_from_cookie() !== $session_id ) {
			return;
		}
		wp_enqueue_script( self::BEACON_HANDLE );
		wp_localize_script(
			self::BEACON_HANDLE,
			'MbawooFbtExperiment',
			array(
				'restUrl'          => esc_url_raw( rest_url( 'marketbasketanalysis/v1/experiment/impression' ) ),
				'nonce'            => wp_create_nonce( ExperimentImpressionController::nonce_action( $session_id ) ),
				'restNonce'        => wp_create_nonce( 'wp_rest' ),
				'triggerProductId' => $product_id,
				'recommendedIds'   => array_values( $recommended_ids ),
			)
		);
	}

	/**
	 * Invisible marker node for the control arm so the beacon JS has a
	 * stable hook to fire from while the widget itself is suppressed.
	 */
	private function control_marker( int $product_id ): string {
		return sprintf(
			'<span class="mbawoo-fbt-control" data-mbawoo-product-id="%d" hidden aria-hidden="true"></span>',
			$product_id
		);
	}
}
