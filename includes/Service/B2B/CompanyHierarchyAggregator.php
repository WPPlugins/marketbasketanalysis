<?php
/**
 * B2B customer-group hierarchy aggregator (Bet 3).
 *
 * WooCommerce B2B plugins model "customers in the same company /
 * wholesale role share a purchasing pattern" via roles or groups
 * rather than the Magento / Shopify Plus Company + Location tree.
 *
 * This aggregator rolls up the recent WC orders placed by every user
 * in a given B2B group into a per-product histogram so the weekly
 * plan + recommendation scorer can recommend at the group level
 * rather than per-user.
 *
 * Roll-up is intentionally simple: a SQL aggregation over
 * mbawoo_order_items joined to wp_users on the role / group meta key,
 * capped at the most recent 1000 line items per group so a single
 * large group can't blow out the prompt token budget.
 *
 * Graceful-degrade: when no B2B plugin is active, group_id is empty,
 * or there are no matching users, returns an empty rollup. Never
 * throws on missing data.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\B2B;

defined( 'ABSPATH' ) || exit;

final class CompanyHierarchyAggregator {

	/**
	 * Hard cap on aggregated line items per group. Bounds the prompt
	 * payload + protects against pathological roll-ups.
	 */
	private const MAX_LINE_ITEMS = 1000;

	/** Cap on returned top-products list. */
	private const TOP_N = 20;

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly CompanyResolver $companies
	) {}

	/**
	 * Roll up purchases for a single group / role.
	 *
	 * @return array{
	 *   group_id: string,
	 *   plugin: string,
	 *   customer_count: int,
	 *   total_spend: float,
	 *   top_products: array<int, array{product_id: int, total_units: int, customer_count: int}>
	 * }
	 */
	public function aggregate_group( string $group_id, ?string $plugin = null ): array {
		$plugin = $plugin ?? $this->companies->detect_active_plugin();
		if ( $group_id === '' || $plugin === '' ) {
			return array(
				'group_id'       => $group_id,
				'plugin'         => $plugin,
				'customer_count' => 0,
				'total_spend'    => 0.0,
				'top_products'   => array(),
			);
		}

		$customer_ids = $this->resolve_customers_in_group( $plugin, $group_id );
		if ( $customer_ids === array() ) {
			return array(
				'group_id'       => $group_id,
				'plugin'         => $plugin,
				'customer_count' => 0,
				'total_spend'    => 0.0,
				'top_products'   => array(),
			);
		}

		$histogram = $this->aggregate_histogram( $customer_ids );
		return array(
			'group_id'       => $group_id,
			'plugin'         => $plugin,
			'customer_count' => count( $customer_ids ),
			'total_spend'    => $histogram['total_spend'],
			'top_products'   => $histogram['top_products'],
		);
	}

	/**
	 * Find every WP user assigned to a B2B group / role. Plugin-aware
	 * lookups; empty result on a no-op platform.
	 *
	 * @return array<int, int>
	 */
	private function resolve_customers_in_group( string $plugin, string $group_id ): array {
		switch ( $plugin ) {
			case 'b2bking':
				return $this->users_by_meta( 'b2bking_customergroup', $group_id );
			case 'wcb2b':
				return $this->users_by_meta( 'wcb2b_group', $group_id );
			case 'wholesale_suite':
				return $this->users_by_role( $group_id );
			default:
				return array();
		}
	}

	/**
	 * @return array<int, int>
	 */
	private function users_by_meta( string $meta_key, string $meta_value ): array {
		$users_table    = $this->wpdb->users;
		$usermeta_table = $this->wpdb->usermeta;
		$rows           = $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT u.ID FROM {$users_table} AS u
				 INNER JOIN {$usermeta_table} AS m
				 ON m.user_id = u.ID AND m.meta_key = %s AND m.meta_value = %s",
				$meta_key,
				$meta_value
			)
		);
		return is_array( $rows ) ? array_map( 'intval', $rows ) : array();
	}

	/**
	 * @return array<int, int>
	 */
	private function users_by_role( string $role ): array {
		$users_table    = $this->wpdb->users;
		$usermeta_table = $this->wpdb->usermeta;
		// WP stores roles as a serialized array in wp_usermeta.wp_capabilities;
		// a LIKE over the serialized string is the standard cheap path.
		$like = '%' . $this->wpdb->esc_like( '"' . $role . '"' ) . '%';
		$rows = $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT u.ID FROM {$users_table} AS u
				 INNER JOIN {$usermeta_table} AS m
				 ON m.user_id = u.ID AND m.meta_key = %s AND m.meta_value LIKE %s",
				'wp_capabilities',
				$like
			)
		);
		return is_array( $rows ) ? array_map( 'intval', $rows ) : array();
	}

	/**
	 * Build the per-product histogram across the supplied customer
	 * list. Reads from mbawoo_order_items, which the mining extractor
	 * populates from WC orders.
	 *
	 * @param array<int, int> $customer_ids
	 * @return array{
	 *   total_spend: float,
	 *   top_products: array<int, array{product_id: int, total_units: int, customer_count: int}>
	 * }
	 */
	private function aggregate_histogram( array $customer_ids ): array {
		if ( $customer_ids === array() ) {
			return array(
				'total_spend'  => 0.0,
				'top_products' => array(),
			);
		}
		$items_table  = $this->wpdb->prefix . 'mbawoo_order_items';
		$orders_table = $this->wpdb->prefix . 'mbawoo_orders';
		$placeholders = implode( ',', array_fill( 0, count( $customer_ids ), '%d' ) );
		$limit        = self::MAX_LINE_ITEMS;

		// SQL aggregation. We tolerate the order-items table being
		// absent (fresh install) by catching the wpdb error and
		// returning an empty rollup.
		$query = "SELECT i.product_id,
				 SUM(i.quantity) AS total_units,
				 SUM(i.line_total) AS total_spend,
				 COUNT(DISTINCT o.customer_id) AS customer_count
				 FROM {$items_table} AS i
				 INNER JOIN {$orders_table} AS o ON o.order_id = i.order_id
				 WHERE o.customer_id IN ({$placeholders})
				 GROUP BY i.product_id
				 ORDER BY total_units DESC
				 LIMIT {$limit}";
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare( $query, ...$customer_ids ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || $rows === array() ) {
			return array(
				'total_spend'  => 0.0,
				'top_products' => array(),
			);
		}

		$total_spend = 0.0;
		$top         = array();
		foreach ( $rows as $row ) {
			$pid          = (int) ( $row['product_id'] ?? 0 );
			$total_units  = (int) ( $row['total_units'] ?? 0 );
			$customers    = (int) ( $row['customer_count'] ?? 0 );
			$total_spend += (float) ( $row['total_spend'] ?? 0.0 );
			if ( $pid <= 0 ) {
				continue;
			}
			$top[] = array(
				'product_id'     => $pid,
				'total_units'    => $total_units,
				'customer_count' => $customers,
			);
			if ( count( $top ) >= self::TOP_N ) {
				break;
			}
		}
		return array(
			'total_spend'  => $total_spend,
			'top_products' => $top,
		);
	}

	/**
	 * Estimate dormancy risk for a group: how many days since the
	 * most recent order, relative to the group's typical cadence.
	 * Returns null when there aren't enough orders to make a call.
	 *
	 * @param array<int, string> $recent_order_dates_iso  Newest first.
	 * @return array{dormant_days: int, risk: string}|null
	 */
	public function estimate_dormancy( array $recent_order_dates_iso, ?int $now_ts = null ): ?array {
		if ( count( $recent_order_dates_iso ) < 3 ) {
			return null;
		}
		$now_ts = $now_ts ?? time();
		$newest = strtotime( $recent_order_dates_iso[0] ) ?: 0;
		if ( $newest <= 0 ) {
			return null;
		}
		$dormant_days = (int) max( 0, floor( ( $now_ts - $newest ) / 86400 ) );
		$gaps         = array();
		$n_dates      = count( $recent_order_dates_iso );
		for ( $i = 0; $i + 1 < $n_dates && $i < 9; $i++ ) {
			$a = strtotime( $recent_order_dates_iso[ $i ] ) ?: 0;
			$b = strtotime( $recent_order_dates_iso[ $i + 1 ] ) ?: 0;
			if ( $a > 0 && $b > 0 ) {
				$gaps[] = abs( $a - $b ) / 86400;
			}
		}
		if ( $gaps === array() ) {
			return null;
		}
		sort( $gaps );
		$median = $gaps[ (int) floor( count( $gaps ) / 2 ) ];
		if ( $median <= 0 ) {
			return null;
		}
		$ratio = $dormant_days / $median;
		$risk  = $ratio >= 3 ? 'high' : ( $ratio >= 1.5 ? 'medium' : 'low' );
		return array(
			'dormant_days' => $dormant_days,
			'risk'         => $risk,
		);
	}
}
