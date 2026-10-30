<?php
/**
 * Extracts orders + line items from WooCommerce for a mining run.
 *
 * Reads `wp_wc_order_product_lookup` — the analytics table WC
 * maintains alongside both legacy (CPT) and HPOS order storage. One
 * row per (order, product) in completed-state orders. Using the
 * lookup table means we work on both HPOS and legacy stores with no
 * branching.
 *
 * Returns the data as a flat list of transactions for the engine to
 * mine: array<int order_id, int[] product_ids>.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

final class OrderExtractor {

	private const COMPLETED_STATUSES       = array( 'completed', 'processing', 'on-hold' );
	private const TABLE_EXISTS_CACHE_GROUP = 'mbawoo';
	private const TABLE_EXISTS_TTL_SECONDS = HOUR_IN_SECONDS;

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * @return array<int, int[]>  Map of order_id → list of product_ids in the order
	 */
	public function transactions_in_window( int $window_days ): array {
		$prefix = $this->wpdb->prefix;
		$table  = "{$prefix}wc_order_product_lookup";

		// Guard: bail out cleanly if the analytics table isn't
		// present (very old WC installs). The caller surfaces the
		// resulting empty result as "no transactions found."
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}

		// Window cutoff. We trust the WC `date_created` column as
		// the analytics table's authoritative timestamp.
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $window_days * DAY_IN_SECONDS ) );

		// wp_wc_order_product_lookup doesn't carry order status; we
		// have to join to the order itself. HPOS-friendly path:
		// wp_wc_orders + wp_wc_order_product_lookup. Legacy path:
		// posts + wp_wc_order_product_lookup. Try HPOS first, fall
		// back to posts if the HPOS table doesn't exist.
		$orders_table_hpos = "{$prefix}wc_orders";
		$has_hpos          = $this->table_exists( $orders_table_hpos );

		$statuses  = self::COMPLETED_STATUSES;
		$status_in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// Both wp_posts and the HPOS wp_wc_orders table store the status
		// prefixed (e.g. 'wc-completed'), so both branches match the
		// prefixed list. The prior HPOS branch sent the unprefixed
		// statuses, which matched nothing and mined 0 transactions on
		// every HPOS store (every new WooCommerce install).
		$statuses_wp = array_map( static fn ( string $s ) => 'wc-' . $s, $statuses );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $has_hpos ) {
			$sql  = "SELECT lookup.order_id, lookup.product_id
					FROM {$prefix}wc_order_product_lookup AS lookup
					INNER JOIN {$orders_table_hpos} AS o ON o.id = lookup.order_id
					WHERE o.status IN ({$status_in})
					  AND o.date_created_gmt >= %s
					ORDER BY lookup.order_id";
			$args = array_merge( $statuses_wp, array( $cutoff ) );
		} else {
			$sql  = "SELECT lookup.order_id, lookup.product_id
					FROM {$prefix}wc_order_product_lookup AS lookup
					INNER JOIN {$this->wpdb->posts} AS p ON p.ID = lookup.order_id
					WHERE p.post_type = 'shop_order'
					  AND p.post_status IN ({$status_in})
					  AND p.post_date_gmt >= %s
					ORDER BY lookup.order_id";
			$args = array_merge( $statuses_wp, array( $cutoff ) );
		}
		// phpcs:enable

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, ...$args ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$transactions = array();
		foreach ( $rows as $row ) {
			$order_id   = (int) $row['order_id'];
			$product_id = (int) $row['product_id'];
			if ( $order_id <= 0 || $product_id <= 0 ) {
				continue;
			}
			// Single-product orders contribute nothing to co-purchase
			// patterns. We could drop them here, but leaving them in
			// lets the engine compute item frequency correctly. The
			// pair-counting query naturally skips them.
			$transactions[ $order_id ][] = $product_id;
		}

		// Dedupe items within a single order (a 2× quantity of the
		// same SKU shouldn't double-count for support).
		foreach ( $transactions as $order_id => $items ) {
			$transactions[ $order_id ] = array_values( array_unique( $items ) );
		}

		return $transactions;
	}

	/**
	 * Cached SHOW TABLES check. The result lives in the WP object
	 * cache for an hour. A persistent backend (Redis / Memcached)
	 * shares it across requests; the default in-process cache still
	 * de-dupes the SHOW TABLES round-trip inside a single mining run.
	 *
	 * Object cache is preferred over a static property here because
	 * static properties don't survive opcache restarts on some shared
	 * hosts, and the WC table genuinely can disappear (e.g. WC was
	 * deactivated mid-flight), so a cheap re-check on the next hour
	 * is cheap insurance.
	 *
	 * SHOW TABLES LIKE returns the matching table NAME (a string
	 * like "wp_wc_order_product_lookup") or null. We check for null
	 * / empty rather than casting, the cast would always be 0.
	 */
	private function table_exists( string $table ): bool {
		$cache_key = 'table_exists:' . $table;
		$cached    = wp_cache_get( $cache_key, self::TABLE_EXISTS_CACHE_GROUP );
		if ( $cached === '1' || $cached === '0' ) {
			return $cached === '1';
		}

		$found  = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$this->wpdb->esc_like( $table )
			)
		);
		$exists = ! ( $found === null || $found === '' );
		wp_cache_set(
			$cache_key,
			$exists ? '1' : '0',
			self::TABLE_EXISTS_CACHE_GROUP,
			self::TABLE_EXISTS_TTL_SECONDS
		);
		return $exists;
	}
}
