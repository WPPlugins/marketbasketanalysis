<?php
/**
 * B2B company / group resolver (Bet 3).
 *
 * WooCommerce core does NOT ship B2B functionality; the customer
 * typically installs one of:
 *   - B2BKing (B2BKing\\Core)
 *   - WooCommerce B2B (WCB2B)
 *   - Wholesale Suite (WWP_Wholesale_Roles)
 *
 * This resolver abstracts over those plugins via class_exists +
 * function_exists guards so the rest of the module can ask "which
 * group is this user in?" without caring which plugin is active.
 *
 * Graceful-degrade contract: when NO B2B plugin is detected, every
 * method returns null / empty. The rest of the module continues to
 * run against DTC pricing + DTC mining.
 *
 * Cache: the resolved group id is cached in the
 * mbawoo_reports_b2b_company_cache custom table for 24h to avoid re-querying
 * the plugin's API + user meta tables on every recommendation
 * request.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\B2B;

defined( 'ABSPATH' ) || exit;

final class CompanyResolver {

	/** Cache TTL in seconds (24 hours). */
	public const CACHE_TTL_SECONDS = 86400;

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Detect which B2B plugin is active. Returns "b2bking" |
	 * "wcb2b" | "wholesale_suite" | "" (none).
	 *
	 * Cheap class_exists checks; the result is NOT cached because the
	 * activation state of a plugin can flip between requests on a
	 * dev box.
	 */
	public function detect_active_plugin(): string {
		if ( class_exists( 'B2BKing\\Core\\B2BKing' ) || function_exists( 'b2bking_get_user_group' ) ) {
			return 'b2bking';
		}
		if ( class_exists( 'WCB2B' ) || function_exists( 'wcb2b_get_user_group' ) ) {
			return 'wcb2b';
		}
		if ( class_exists( 'WWP_Wholesale_Roles' ) || function_exists( 'wholesale_get_user_role' ) ) {
			return 'wholesale_suite';
		}
		return '';
	}

	/**
	 * Convenience boolean for callers that only want to know whether
	 * any B2B plugin is active.
	 */
	public function is_b2b_enabled(): bool {
		return $this->detect_active_plugin() !== '';
	}

	/**
	 * Resolve the B2B "company" (group / role) id for a customer.
	 *
	 * Returns null in three cases:
	 *   - no B2B plugin is active
	 *   - the customer is a regular DTC buyer (no group / role)
	 *   - the plugin's API raised an error
	 *
	 * Cached for 24h in mbawoo_reports_b2b_company_cache (insert-or-update on
	 * the (customer_id) row).
	 *
	 * @return array{
	 *   plugin: string,
	 *   group_id: string,
	 *   resolved_at: int
	 * }|null
	 */
	public function resolve_for_customer( int $customer_id, ?int $now_ts = null ): ?array {
		if ( $customer_id <= 0 ) {
			return null;
		}
		$now_ts = $now_ts ?? time();

		$cached = $this->read_cache( $customer_id );
		if ( $cached !== null && ( $now_ts - $cached['resolved_at'] ) < self::CACHE_TTL_SECONDS ) {
			return $cached;
		}

		$plugin = $this->detect_active_plugin();
		if ( $plugin === '' ) {
			return null;
		}

		$group_id = $this->fetch_from_plugin( $plugin, $customer_id );
		if ( $group_id === null || $group_id === '' ) {
			return null;
		}

		$row = array(
			'plugin'      => $plugin,
			'group_id'    => $group_id,
			'resolved_at' => $now_ts,
		);
		$this->write_cache( $customer_id, $row );
		return $row;
	}

	/**
	 * Plugin-specific group lookup. Each branch reads from the
	 * detected plugin's preferred API:
	 *   - B2BKing exposes `b2bking_get_user_group(int): int|string`
	 *   - WooCommerce B2B exposes `wcb2b_get_user_group(int): mixed`
	 *   - Wholesale Suite stores the role on the WP user (no helper)
	 *
	 * Any throw is caught + treated as "no group". The plugin APIs
	 * are not stable across major versions so we'd rather degrade
	 * gracefully than crash a checkout-render path.
	 */
	private function fetch_from_plugin( string $plugin, int $customer_id ): ?string {
		try {
			switch ( $plugin ) {
				case 'b2bking':
					if ( function_exists( 'b2bking_get_user_group' ) ) {
						$gid = b2bking_get_user_group( $customer_id );
						return $gid === null || $gid === '' ? null : (string) $gid;
					}
					return null;
				case 'wcb2b':
					if ( function_exists( 'wcb2b_get_user_group' ) ) {
						$gid = wcb2b_get_user_group( $customer_id );
						return $gid === null || $gid === '' ? null : (string) $gid;
					}
					return null;
				case 'wholesale_suite':
					if ( function_exists( 'wholesale_get_user_role' ) ) {
						$role = wholesale_get_user_role( $customer_id );
						return is_string( $role ) && $role !== '' ? $role : null;
					}
					// Fallback to raw WP user roles (wholesale_* convention).
					$user = function_exists( 'get_userdata' ) ? get_userdata( $customer_id ) : null;
					if ( $user && is_array( $user->roles ?? null ) ) {
						foreach ( $user->roles as $r ) {
							if ( is_string( $r ) && str_starts_with( $r, 'wholesale_' ) ) {
								return $r;
							}
						}
					}
					return null;
				default:
					return null;
			}
		} catch ( \Throwable $_e ) {
			return null;
		}
	}

	/**
	 * Read a cached row for a customer; null on miss / malformed
	 * data.
	 *
	 * @return array{plugin: string, group_id: string, resolved_at: int}|null
	 */
	private function read_cache( int $customer_id ): ?array {
		$table = $this->wpdb->prefix . 'mbawoo_reports_b2b_company_cache';
		$row   = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT plugin, group_id, resolved_at FROM {$table} WHERE customer_id = %d",
				$customer_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		$plugin = isset( $row['plugin'] ) ? (string) $row['plugin'] : '';
		$gid    = isset( $row['group_id'] ) ? (string) $row['group_id'] : '';
		$at     = isset( $row['resolved_at'] ) ? (int) $row['resolved_at'] : 0;
		if ( $plugin === '' || $gid === '' || $at <= 0 ) {
			return null;
		}
		return array(
			'plugin'      => $plugin,
			'group_id'    => $gid,
			'resolved_at' => $at,
		);
	}

	/**
	 * Insert-or-update the cache row.
	 *
	 * @param array{plugin: string, group_id: string, resolved_at: int} $row
	 */
	private function write_cache( int $customer_id, array $row ): void {
		$table = $this->wpdb->prefix . 'mbawoo_reports_b2b_company_cache';
		$this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$table} (customer_id, plugin, group_id, resolved_at)
				 VALUES (%d, %s, %s, %d)
				 ON DUPLICATE KEY UPDATE plugin = VALUES(plugin), group_id = VALUES(group_id), resolved_at = VALUES(resolved_at)",
				$customer_id,
				$row['plugin'],
				$row['group_id'],
				$row['resolved_at']
			)
		);
	}
}
