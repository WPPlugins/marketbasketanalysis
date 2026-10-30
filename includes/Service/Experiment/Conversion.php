<?php
/**
 * Conversion attribution for the wired fbt_recs experiment surface, WC
 * port.
 *
 * Two hooks:
 *   - woocommerce_checkout_create_order: stamps the shopper's FBT
 *     session id (set as a cookie by the storefront widget) onto the
 *     order as the `_mbawoo_fbt_session` meta, so attribution survives past
 *     the cookie's lifetime and works for guest + logged-in buyers.
 *   - woocommerce_thankyou: for the currently-running fbt_recs
 *     experiment, joins each ordered line item back to a recent
 *     RecommendationImpression for the same session whose surfaced
 *     recommendation list (treatment) or trigger (control) lines up with
 *     the purchased product, and writes a RecommendationConversion row
 *     crediting that impression's arm.
 *
 * Only conversions for the currently-running experiment are written, so
 * a stopped test's window stays frozen. Idempotent on
 * (experiment_id, order_id, converted_product_id) via the table's
 * unique key, so a duplicate thankyou fire never double-attributes.
 *
 * Mirrors joinOrderToRecommendationImpressions in
 * packages/shopify/app/services/experiments/tracking.server.ts. A write
 * failure here must NEVER block the buyer's thankyou page render.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Experiment;

defined( 'ABSPATH' ) || exit;

final class Conversion {

	public const SESSION_COOKIE     = 'mbawoo_fbt_session';
	public const ORDER_SESSION_META = '_mbawoo_fbt_session';

	private const LOOKBACK_SECONDS = 2592000; // 30 days.

	public function __construct(
		private readonly \wpdb $wpdb
	) {}

	public function register_hooks(): void {
		add_action( 'woocommerce_checkout_create_order', array( $this, 'stamp_session_on_order' ), 10, 1 );
		add_action( 'woocommerce_thankyou', array( $this, 'on_thankyou' ), 10, 1 );
	}

	/**
	 * Persist the FBT session cookie onto the order at create time so the
	 * thankyou join can re-derive the arm. Fire-and-forget.
	 *
	 * @param mixed $order \WC_Order during checkout.
	 */
	public function stamp_session_on_order( $order ): void {
		if ( ! ( $order instanceof \WC_Order ) ) {
			return;
		}
		$cookie = isset( $_COOKIE[ self::SESSION_COOKIE ] )
			? sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::SESSION_COOKIE ] ) )
			: '';
		$cookie = preg_replace( '/[^A-Za-z0-9\-]/', '', $cookie );
		if ( null === $cookie || '' === $cookie ) {
			return;
		}
		$order->update_meta_data( self::ORDER_SESSION_META, substr( $cookie, 0, 128 ) );
	}

	/**
	 * woocommerce_thankyou handler. Swallows any error so the buyer's
	 * thankyou page always renders.
	 *
	 * @param int $order_id
	 */
	public function on_thankyou( $order_id ): void {
		try {
			$this->record_conversions_for_order( (int) $order_id );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Join an order back to recent FBT impressions and persist conversion
	 * rows. Public so the test suite can drive it without the WC hook bus.
	 * Returns the number of conversion rows written.
	 */
	public function record_conversions_for_order( int $order_id, int $store_id = 0 ): int {
		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return 0;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return 0;
		}

		$experiment = ( new Experiment( $this->wpdb ) )->get_running( Catalog::SURFACE_FBT_RECS, $store_id );
		if ( null === $experiment ) {
			return 0;
		}
		$experiment_id = (int) $experiment['experiment_id'];

		$session_id = (string) $order->get_meta( self::ORDER_SESSION_META );
		$line_items = $this->collect_line_totals( $order );
		if ( array() === $line_items ) {
			return 0;
		}

		$impressions = $this->recent_impressions( $experiment_id, $session_id, $store_id );
		if ( array() === $impressions ) {
			return 0;
		}

		$written = 0;
		foreach ( $line_items as $product_id => $line_value ) {
			$match = $this->match_impression( $impressions, (int) $product_id );
			if ( null === $match ) {
				continue;
			}
			$ok = $this->insert_conversion(
				$experiment_id,
				$store_id,
				(string) $match['session_id'],
				(int) $match['trigger_product_id'],
				(int) $product_id,
				$order_id,
				(string) $match['arm_id'],
				(float) $line_value
			);
			if ( $ok ) {
				++$written;
			}
		}
		return $written;
	}

	/**
	 * Pull recent impressions for this experiment, scoped to the session
	 * id when the order carried one (precise), else a recent-by-experiment
	 * scan (less precise but keeps cookie-less buyers attributable).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function recent_impressions( int $experiment_id, string $session_id, int $store_id ): array {
		$table = $this->wpdb->prefix . 'mbawoo_reports_recommendation_impression';
		$since = gmdate( 'Y-m-d H:i:s', time() - self::LOOKBACK_SECONDS );

		if ( '' !== $session_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT session_id, trigger_product_id, arm_id, recommended_product_ids
					 FROM {$table}
					 WHERE experiment_id = %d AND store_id = %d AND session_id = %s
					   AND impressed_at >= %s
					 ORDER BY impressed_at DESC LIMIT 50",
					$experiment_id,
					$store_id,
					$session_id,
					$since
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT session_id, trigger_product_id, arm_id, recommended_product_ids
					 FROM {$table}
					 WHERE experiment_id = %d AND store_id = %d AND impressed_at >= %s
					 ORDER BY impressed_at DESC LIMIT 50",
					$experiment_id,
					$store_id,
					$since
				),
				ARRAY_A
			);
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Find the impression that surfaced (treatment, in the recs list) or
	 * would have surfaced (control, matched on its PDP trigger) the
	 * purchased product.
	 *
	 * @param array<int, array<string, mixed>> $impressions
	 * @return array<string, mixed>|null
	 */
	private function match_impression( array $impressions, int $purchased_product_id ): ?array {
		foreach ( $impressions as $imp ) {
			if ( (int) ( $imp['trigger_product_id'] ?? 0 ) === $purchased_product_id ) {
				return $imp;
			}
			$recs = json_decode( (string) ( $imp['recommended_product_ids'] ?? '[]' ), true );
			if ( is_array( $recs ) && in_array( $purchased_product_id, array_map( 'intval', $recs ), true ) ) {
				return $imp;
			}
		}
		return null;
	}

	private function insert_conversion(
		int $experiment_id,
		int $store_id,
		string $session_id,
		int $trigger_product_id,
		int $converted_product_id,
		int $order_id,
		string $arm_id,
		float $line_item_value
	): bool {
		$table = $this->wpdb->prefix . 'mbawoo_reports_recommendation_conversion';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok = $this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT IGNORE INTO {$table}
					(store_id, experiment_id, session_id, trigger_product_id, converted_product_id, order_id, arm_id, line_item_value, converted_at)
				 VALUES (%d, %d, %s, %d, %d, %d, %s, %f, %s)",
				$store_id,
				$experiment_id,
				$session_id,
				$trigger_product_id,
				$converted_product_id,
				$order_id,
				$arm_id,
				$line_item_value,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return false !== $ok && (int) $ok > 0;
	}

	/**
	 * Sum line totals keyed by product id. Variations roll into the
	 * parent product id since recommendations are keyed at product level.
	 *
	 * @return array<int, float>
	 */
	private function collect_line_totals( \WC_Order $order ): array {
		$totals = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! ( $item instanceof \WC_Order_Item_Product ) ) {
				continue;
			}
			$pid = (int) $item->get_product_id();
			if ( $pid <= 0 ) {
				continue;
			}
			$totals[ $pid ] = ( $totals[ $pid ] ?? 0.0 ) + (float) $item->get_total();
		}
		return $totals;
	}
}
