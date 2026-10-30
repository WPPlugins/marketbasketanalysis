<?php
/**
 * Store-metrics value object for the onboarding opener's "we see your data"
 * block.
 *
 * The WooCommerce port of the BigCommerce StoreMetricsBlock inputs
 * (packages/bigcommerce/app/components/onboarding/StoreMetricsBlock.tsx +
 * the getStoreOnboardingMetrics loader read): the all-time completed-order
 * count, the oldest completed order's date (for a plain-language history
 * span), the customer count, and the two verdict flags the block reads. The
 * hub resolves these once from WooCommerce data and hands the typed shape in.
 *
 * PURE: this carries no wpdb handle and runs no query; the hub does the reads.
 * The history-span formatter is a pure static so it is unit-testable without
 * WordPress.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding;

defined( 'ABSPATH' ) || exit;

final class StoreMetrics {

	/**
	 * @param int|null    $total_orders       All-time completed order count, or
	 *                                         null when unreadable.
	 * @param string|null $oldest_order_date   ISO / SQL datetime of the oldest
	 *                                         completed order, or null.
	 * @param int|null    $customer_count      Customer count, or null when unreadable.
	 * @param bool        $has_enough_for_data Whether there are enough orders to
	 *                                         mine (the DISPLAY verdict).
	 * @param bool        $orders_known        Whether the order count could be read
	 *                                         AT ALL (false keeps the verdict neutral
	 *                                         rather than mislabeling an established
	 *                                         store as new).
	 */
	public function __construct(
		public readonly ?int $total_orders,
		public readonly ?string $oldest_order_date,
		public readonly ?int $customer_count,
		public readonly bool $has_enough_for_data,
		public readonly bool $orders_known
	) {}

	/**
	 * Plain-language span from a date string to now, up to the two largest
	 * non-zero units (e.g. "1 year, 4 months", "3 months, 6 days", "5 days").
	 * Returns null for a missing / unparseable / future date. No em dashes.
	 *
	 * Port of the BigCommerce StoreMetricsBlock historySpan(); kept pure + static
	 * so the onboarding metrics test exercises it without WordPress.
	 */
	public static function history_span( ?string $oldest ): ?string {
		if ( $oldest === null || trim( $oldest ) === '' ) {
			return null;
		}
		try {
			$start = new \DateTimeImmutable( $oldest, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return null;
		}
		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		if ( $start->getTimestamp() > $now->getTimestamp() ) {
			return null;
		}

		$diff   = $now->diff( $start );
		$years  = (int) $diff->y;
		$months = (int) $diff->m;
		$days   = (int) $diff->d;

		$unit = static function ( int $n, string $name ): string {
			return $n . ' ' . $name . ( $n === 1 ? '' : 's' );
		};

		$parts = array();
		if ( $years > 0 ) {
			$parts[] = $unit( $years, 'year' );
		}
		if ( $months > 0 ) {
			$parts[] = $unit( $months, 'month' );
		}
		if ( $years === 0 && $months === 0 ) {
			$parts[] = $unit( max( $days, 0 ), 'day' );
		} elseif ( $years === 0 && $days > 0 ) {
			$parts[] = $unit( $days, 'day' );
		}

		return implode( ', ', array_slice( $parts, 0, 2 ) );
	}
}
