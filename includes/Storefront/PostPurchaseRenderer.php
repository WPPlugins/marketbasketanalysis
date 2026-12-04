<?php
/**
 * Post-purchase upsell renderer. Hooks the Thank You / order-received
 * page (woocommerce_thankyou) and surfaces 1-3 recommended add-on
 * products beneath the order summary, each with a one-click
 * add-to-cart / reorder CTA.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Storefront;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver;

/**
 * This is a known competitive surface (Wiser, Rebuy, LimeSpot,
 * Selleasy, Candy Rack all ship a post-purchase offer) and one of the
 * highest-converting placements in the funnel: the shopper has just
 * demonstrated intent and entered payment details.
 *
 * It deliberately reuses the SAME recommendation source the rest of
 * the plugin runs on (Frontend\RecommendationsResolver, which reads
 * the latest completed mining job's scored opportunities) so the
 * ranking matches the PDP "Frequently bought together" widget exactly.
 * No new rec engine is introduced.
 *
 * Selection: for every product on the freshly placed order we ask the
 * resolver for its top single-antecedent recommendations, merge them
 * keeping the highest score seen for any candidate, drop anything the
 * buyer just purchased, and render the top N (capped by the
 * mbawoo_post_purchase_max_items setting, 1..3).
 *
 * Graceful by construction: when the module is disabled, the order is
 * unreadable, there are no completed mining jobs, or every candidate
 * was already purchased, render_for_order() returns early and the page
 * shows nothing extra. No broken card, no empty heading.
 *
 * Availability: opt-in per store. It renders only when the merchant
 * switches it on in Settings (OPT_ENABLED, off by default). It offers
 * only order-based pairs at or above the evidence floor
 * (Mining\OpportunityRank::MIN_PAIR_ORDERS_FOR_RANK); a pair suggested by
 * AI, or bought together fewer times than the floor, is never offered
 * here. The recommendation data is produced locally by the mining run.
 */
final class PostPurchaseRenderer {

	/**
	 * Per-store opt-in. 'yes' renders the offers on the order-received
	 * page; anything else (the default) renders nothing. This is a new
	 * option name on purpose: the earlier `mbawoo_post_purchase_enabled`
	 * option was seeded as 'yes' on every install, so reading it would
	 * switch the surface on for stores that never chose it.
	 */
	public const OPT_ENABLED = 'mbawoo_post_purchase_offers_enabled';

	/**
	 * Maximum recommended products shown on the Thank You page. Clamped
	 * to 1..3 — more than three add-on offers on a confirmation screen
	 * reads as spam and depresses conversion.
	 */
	public const OPT_MAX_ITEMS = 'mbawoo_post_purchase_max_items';

	private const MAX_ITEMS_DEFAULT = 3;
	private const MAX_ITEMS_CEILING = 3;

	/** True when the merchant switched post-purchase offers on (off by default). */
	public static function is_enabled(): bool {
		return get_option( self::OPT_ENABLED, 'no' ) === 'yes';
	}

	public function register_hooks(): void {
		// Priority 20 keeps us below WooCommerce's own order-details
		// output (the order table renders at the default priority 10),
		// so the upsell appears after the order summary rather than
		// shoving it down the page.
		add_action( 'woocommerce_thankyou', array( $this, 'render_for_order' ), 20, 1 );
	}

	/**
	 * woocommerce_thankyou handler. Echoes the upsell widget for the
	 * just-placed order, or nothing at all when there is nothing safe
	 * to show. Never throws into the buyer's confirmation render: any
	 * unexpected failure degrades to an empty surface.
	 *
	 * @param int|string $order_id
	 */
	public function render_for_order( $order_id ): void {
		try {
			$this->render( (int) $order_id );
		} catch ( \Throwable $e ) {
			// The buyer already has their confirmation page. A recs
			// failure must never disrupt it — swallow and show nothing.
			unset( $e );
		}
	}

	private function render( int $order_id ): void {
		if ( ! self::is_enabled() ) {
			return;
		}
		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$purchased_ids = $this->purchased_product_ids( $order );
		if ( $purchased_ids === array() ) {
			return;
		}

		$max_items = self::max_items();
		$recs      = $this->recommendations_for_order( $purchased_ids, $max_items );
		if ( $recs === array() ) {
			return;
		}

		// Reuse the FBT widget stylesheet — the post-purchase template
		// renders the same card markup, just under a different wrapper
		// class. Enqueue lazily so we only pay the file cost on the
		// order-received page where the widget actually renders.
		if ( function_exists( 'wp_style_is' ) && ! wp_style_is( 'mbawoo-fbt', 'enqueued' ) && defined( 'MBAWOO_PLUGIN_URL' ) ) {
			wp_enqueue_style(
				'mbawoo-fbt',
				MBAWOO_PLUGIN_URL . 'assets/css/fbt.css',
				array(),
				defined( 'MBAWOO_VERSION' ) ? MBAWOO_VERSION : '0.0.0'
			);
		}

		// Template-overridable: themes can ship their own
		// templates/marketbasketanalysis/post-purchase-upsell.php.
		$theme_override = function_exists( 'locate_template' )
			? locate_template( 'marketbasketanalysis/post-purchase-upsell.php' )
			: '';
		$template       = $theme_override !== ''
			? $theme_override
			: MBAWOO_PLUGIN_DIR . 'templates/post-purchase-upsell.php';

		// Explicit template contract (mirrors FbtShortcode::render()).
		$mbawoo_order_id        = $order_id;
		$mbawoo_heading         = (string) apply_filters(
			'mbawoo_post_purchase_heading',
			__( 'Add these to your order', 'marketbasketanalysis' )
		);
		$mbawoo_recommendations = $recs;

		include $template;
	}

	/**
	 * Resolve the merged, de-duplicated, score-ranked recommendation
	 * list for an order. Public so the test suite can drive the
	 * selection logic without going through the WC hook bus or the
	 * template include.
	 *
	 * For each purchased product we pull its top single-antecedent
	 * recommendations from RecommendationsResolver (same scoring as the
	 * PDP widget, order-based pairs at or above the evidence floor only), keep the highest score observed for any candidate,
	 * exclude anything already on the order, then sort by score
	 * descending and truncate to $max_items.
	 *
	 * @param int[] $purchased_ids Product ids on the placed order.
	 * @return array<int, array{product_id:int, confidence:float, lift:float, score:float}>
	 */
	public function recommendations_for_order( array $purchased_ids, int $max_items ): array {
		$purchased_ids = array_values( array_unique( array_filter( array_map( 'intval', $purchased_ids ) ) ) );
		if ( $purchased_ids === array() ) {
			return array();
		}
		$max_items = max( 1, min( self::MAX_ITEMS_CEILING, $max_items ) );

		$resolver  = $this->resolver();
		$purchased = array_fill_keys( $purchased_ids, true );

		// Keyed by candidate product_id so a product recommended off
		// several purchased items collapses to a single row at its best
		// score. Pull a few extra per source so the merge has headroom
		// after purchased-item exclusion (the resolver caps at 6).
		$per_source = max( $max_items + 2, 4 );

		$best = array();
		foreach ( $purchased_ids as $pid ) {
			foreach ( $resolver->for_product_with_evidence( $pid, $per_source ) as $rec ) {
				// RecommendationsResolver::for_product() guarantees the
				// product_id / confidence / lift / score keys, so no
				// defensive coalescing is needed on the offsets here.
				$cid = (int) $rec['product_id'];
				if ( $cid <= 0 || isset( $purchased[ $cid ] ) ) {
					continue;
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
			}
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
	 * Read the configured max-items setting, clamped to 1..3. Falls
	 * back to the default when unset or out of range.
	 */
	public static function max_items(): int {
		$raw = (int) get_option( self::OPT_MAX_ITEMS, self::MAX_ITEMS_DEFAULT );
		if ( $raw < 1 || $raw > self::MAX_ITEMS_CEILING ) {
			return self::MAX_ITEMS_DEFAULT;
		}
		return $raw;
	}

	/**
	 * Distinct product ids on the order's line items. Variations roll
	 * up to their parent product id, matching how the resolver keys
	 * rules at the product (not variation) level.
	 *
	 * @return int[]
	 */
	private function purchased_product_ids( \WC_Order $order ): array {
		$ids = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! ( $item instanceof \WC_Order_Item_Product ) ) {
				continue;
			}
			$pid = (int) $item->get_product_id();
			if ( $pid > 0 ) {
				$ids[ $pid ] = true;
			}
		}
		return array_keys( $ids );
	}

	/**
	 * Build the RecommendationsResolver against the global $wpdb.
	 * Isolated so tests can substitute a fake by subclassing.
	 */
	protected function resolver(): RecommendationsResolver {
		return new RecommendationsResolver( $GLOBALS['wpdb'] );
	}
}
