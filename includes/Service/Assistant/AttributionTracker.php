<?php
/**
 * Attribution worker for the typed weekly plan (#13 Phase 2B, wave 2
 * parity port).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant;

defined( 'ABSPATH' ) || exit;

/**
 * Lifecycle of a wp_mbawoo_reports_weekly_plan_action_execution row:
 *
 *   1. Admin clicks "Execute" on a weekly-plan action card. The
 *      dispatcher writes a pending row + calls the per-type executor;
 *      the executor's side effect (drafting a campaign, pausing an
 *      opportunity, etc.) lands at the same time.
 *
 *   2. Within the 14-day window after executed_at, the
 *      `woocommerce_order_status_completed` (or `processing`) hook
 *      invokes {@see AttributionTracker::attribute_order()} with the
 *      WC order id. We pull each line item's product id + revenue
 *      and match against each pending action's payload:
 *        - push_bundle: A+B must BOTH be present (basket-level).
 *        - email_segment: any productId match counts.
 *        - adjust_inventory_threshold / set_inventory_threshold /
 *          archive_dead_sku: the single productId.
 *        - cross_store_bundle: A+B basket-level (same as push_bundle).
 *        - subscription / B2B / pricing arms: no product-level
 *          attribution surface; rows close at window end at 0.
 *
 *   3. {@see AttributionTracker::close_attribution_window()} rolls
 *      pending rows older than 14 days to "succeeded" with their
 *      accumulated delta. Rows that never matched any order close
 *      with revenue_delta_14d=0 (a clean record of "we tried, no
 *      attributable revenue") rather than null.
 *
 * Why streaming over rebuild: scanning every order for each pending
 * execution is O(executions * orders) and dominates wall time at any
 * meaningful catalog scale. Streaming on the order webhook is
 * O(matched_line_items_per_order) and keeps the hook well within the
 * PHP request budget.
 *
 * Why hook on completed/processing instead of cron-only: cron is once
 * a day; the merchant-visible "last week's performance" panel needs
 * to feel responsive after an Execute click.
 */
final class AttributionTracker {

	public const WINDOW_SECONDS = 14 * 86400;

	/** Action types that participate in product-level attribution. */
	private const PRODUCT_ATTRIBUTABLE_TYPES = array(
		'push_bundle',
		'email_segment',
		'adjust_inventory_threshold',
		'set_inventory_threshold',
		'archive_dead_sku',
		'cross_store_bundle',
	);

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Wire WC order hooks so completed orders feed the attribution
	 * worker, and a daily cron tick closes the 14-day window.
	 */
	public function register_hooks(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_order_status' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_order_status' ), 20, 1 );
		// Daily cron tick to close the 14-day window. The hourly
		// dispatcher already fires; we attach a separate single-purpose
		// action for clarity.
		add_action( 'mbawoo_cron_hourly', array( $this, 'on_cron_tick' ) );
	}

	/**
	 * WC order-status hook. Reads the line-item product ids + revenue
	 * out of the order and routes through {@see attribute_order_lines}.
	 *
	 * @param int|string $order_id WC order id.
	 */
	public function on_order_status( $order_id ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order_id = (int) $order_id;
		if ( $order_id <= 0 ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$placed_at_ts = method_exists( $order, 'get_date_created' ) && $order->get_date_created()
			? (int) $order->get_date_created()->getTimestamp()
			: time();

		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$pid = (int) ( method_exists( $item, 'get_product_id' ) ? $item->get_product_id() : 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			$total   = method_exists( $item, 'get_total' ) ? (float) $item->get_total() : 0.0;
			$lines[] = array(
				'productId'   => $pid,
				'lineRevenue' => $total,
			);
		}
		if ( $lines === array() ) {
			return;
		}
		$this->attribute_order_lines( $lines, $placed_at_ts );
	}

	/**
	 * Cron tick — close the attribution window.
	 */
	public function on_cron_tick(): void {
		$this->close_attribution_window();
	}

	/**
	 * Test-friendly entry point. Accepts pre-decoded line items + an
	 * order placed-at timestamp; same matching semantics as
	 * on_order_status above.
	 *
	 * @param array<int, array{productId:int|string, lineRevenue:float}> $lines
	 *
	 * @return array{executions_touched:int, total_revenue_attributed:float}
	 */
	public function attribute_order_lines( array $lines, int $placed_at_ts, ?int $now_ts = null ): array {
		$now_ts           = $now_ts ?? time();
		$window_start     = $now_ts - self::WINDOW_SECONDS;
		$window_start_iso = gmdate( 'Y-m-d H:i:s', $window_start );

		$table = $this->wpdb->prefix . 'mbawoo_reports_weekly_plan_action_execution';

		$pending = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, action_type, executed_at, notes, revenue_delta_14d
				 FROM {$table}
				 WHERE outcome_status = %s
				   AND executed_at >= %s",
				'pending',
				$window_start_iso
			),
			ARRAY_A
		);
		if ( ! is_array( $pending ) || $pending === array() ) {
			return array(
				'executions_touched'       => 0,
				'total_revenue_attributed' => 0.0,
			);
		}

		// Build a key set + revenue map once per call so the per-row
		// loop is O(executions * line_items_per_order) on a tight
		// inner loop.
		$product_set    = array();
		$revenue_by_pid = array();
		foreach ( $lines as $li ) {
			$key                    = self::normalize_product_id( $li['productId'] );
			$product_set[ $key ]    = true;
			$revenue_by_pid[ $key ] = ( $revenue_by_pid[ $key ] ?? 0.0 ) + (float) $li['lineRevenue'];
		}

		$touched      = 0;
		$total_credit = 0.0;

		foreach ( $pending as $exec ) {
			$action_type = (string) $exec['action_type'];
			$exec_at_ts  = strtotime( (string) $exec['executed_at'] . ' UTC' );
			if ( $exec_at_ts === false || $placed_at_ts < $exec_at_ts ) {
				// Order pre-dates the execution: not attributable.
				continue;
			}
			if ( ! in_array( $action_type, self::PRODUCT_ATTRIBUTABLE_TYPES, true ) ) {
				continue;
			}
			$payload = self::read_payload_from_notes( $exec['notes'] );
			if ( $payload === null ) {
				continue;
			}

			$match = self::match_execution( $action_type, $payload, $product_set, $revenue_by_pid );
			if ( ! $match['matched'] || $match['revenue'] <= 0.0 ) {
				continue;
			}
			$previous = $exec['revenue_delta_14d'] === null || $exec['revenue_delta_14d'] === ''
				? 0.0
				: (float) $exec['revenue_delta_14d'];
			$next     = $previous + $match['revenue'];
			$updated  = $this->wpdb->query(
				$this->wpdb->prepare(
					"UPDATE {$table} SET revenue_delta_14d = %f WHERE id = %d",
					$next,
					(int) $exec['id']
				)
			);
			if ( $updated !== false ) {
				++$touched;
				$total_credit += $match['revenue'];
			}
		}

		return array(
			'executions_touched'       => $touched,
			'total_revenue_attributed' => $total_credit,
		);
	}

	/**
	 * Roll pending executions whose 14-day window has closed into the
	 * "succeeded" state. Idempotent: rows already past "pending" are
	 * left alone. The unmatched rows close at revenue_delta_14d=0 (not
	 * null) so the dashboard can show "0 revenue attributed" as a
	 * clean signal rather than missing data.
	 */
	public function close_attribution_window( ?int $now_ts = null ): int {
		$now_ts     = $now_ts ?? time();
		$cutoff_iso = gmdate( 'Y-m-d H:i:s', $now_ts - self::WINDOW_SECONDS );
		$table      = $this->wpdb->prefix . 'mbawoo_reports_weekly_plan_action_execution';

		// First fill in 0 for the unmatched.
		$this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$table}
				 SET revenue_delta_14d = 0
				 WHERE outcome_status = %s
				   AND executed_at < %s
				   AND revenue_delta_14d IS NULL",
				'pending',
				$cutoff_iso
			)
		);

		$closed = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$table}
				 SET outcome_status = %s
				 WHERE outcome_status = %s
				   AND executed_at < %s",
				'succeeded',
				'pending',
				$cutoff_iso
			)
		);
		return is_int( $closed ) ? $closed : 0;
	}

	/**
	 * Recent executions joined with their attributed revenue, ready
	 * for the "Last week's performance" admin panel.
	 *
	 * @return array<int, array{
	 *   id:int, action_type:string, executed_at:string, executed_by:string,
	 *   outcome_status:string, revenue_delta_14d:?float, headline:?string
	 * }>
	 */
	public function list_recent_executions( int $limit = 20 ): array {
		$limit = max( 1, min( 200, $limit ) );
		$table = $this->wpdb->prefix . 'mbawoo_reports_weekly_plan_action_execution';
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, action_type, executed_at, executed_by, outcome_status, revenue_delta_14d, notes
				 FROM {$table}
				 ORDER BY executed_at DESC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'id'                => (int) $r['id'],
				'action_type'       => (string) $r['action_type'],
				'executed_at'       => (string) $r['executed_at'],
				'executed_by'       => (string) $r['executed_by'],
				'outcome_status'    => (string) $r['outcome_status'],
				'revenue_delta_14d' => $r['revenue_delta_14d'] === null || $r['revenue_delta_14d'] === ''
					? null
					: (float) $r['revenue_delta_14d'],
				'headline'          => self::read_headline_from_notes( $r['notes'] ),
			);
		}
		return $out;
	}

	/**
	 * Per-action-type matcher. Returns {matched, revenue} for the
	 * supplied execution payload against the order's normalized
	 * product set + revenue map.
	 *
	 * @param array<string,mixed>     $payload
	 * @param array<string,bool>      $product_set
	 * @param array<string,float>     $revenue_by_pid
	 *
	 * @return array{matched:bool, revenue:float}
	 */
	private static function match_execution(
		string $action_type,
		array $payload,
		array $product_set,
		array $revenue_by_pid
	): array {
		switch ( $action_type ) {
			case 'push_bundle':
			case 'cross_store_bundle':
				$a = isset( $payload['productAId'] ) ? self::normalize_product_id( $payload['productAId'] ) : '';
				$b = isset( $payload['productBId'] ) ? self::normalize_product_id( $payload['productBId'] ) : '';
				if ( $a !== '' && $b !== '' && isset( $product_set[ $a ], $product_set[ $b ] ) ) {
					return array(
						'matched' => true,
						'revenue' => ( $revenue_by_pid[ $a ] ?? 0.0 ) + ( $revenue_by_pid[ $b ] ?? 0.0 ),
					);
				}
				return array(
					'matched' => false,
					'revenue' => 0.0,
				);

			case 'email_segment':
				$pids = isset( $payload['productIds'] ) && is_array( $payload['productIds'] )
					? $payload['productIds']
					: array();
				$rev  = 0.0;
				$any  = false;
				foreach ( $pids as $pid ) {
					$key = self::normalize_product_id( $pid );
					if ( isset( $revenue_by_pid[ $key ] ) ) {
						$rev += $revenue_by_pid[ $key ];
						$any  = true;
					}
				}
				return array(
					'matched' => $any,
					'revenue' => $rev,
				);

			case 'adjust_inventory_threshold':
			case 'set_inventory_threshold':
			case 'archive_dead_sku':
				if ( ! isset( $payload['productId'] ) ) {
					return array(
						'matched' => false,
						'revenue' => 0.0,
					);
				}
				$key = self::normalize_product_id( $payload['productId'] );
				if ( isset( $revenue_by_pid[ $key ] ) ) {
					return array(
						'matched' => true,
						'revenue' => $revenue_by_pid[ $key ],
					);
				}
				return array(
					'matched' => false,
					'revenue' => 0.0,
				);

			default:
				return array(
					'matched' => false,
					'revenue' => 0.0,
				);
		}
	}

	/**
	 * Normalize numeric ids + "gid://..." strings into a single key
	 * shape so attribution matches both numeric WC product ids and
	 * any GID round-trip from a Shopify-formatted action payload.
	 *
	 * @param int|string $input
	 */
	public static function normalize_product_id( $input ): string {
		if ( is_int( $input ) ) {
			return 'wc:' . (string) $input;
		}
		$s = (string) $input;
		if ( $s === '' ) {
			return '';
		}
		if ( str_starts_with( $s, 'gid://' ) ) {
			return $s;
		}
		if ( ctype_digit( $s ) ) {
			return 'wc:' . $s;
		}
		return $s;
	}

	/**
	 * Pull the payload out of the dispatcher-written notes JSON. The
	 * dispatcher writes { headline, payload, detail, url }; we only
	 * need `payload` for the matching pass.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function read_payload_from_notes( ?string $notes ): ?array {
		if ( $notes === null || $notes === '' ) {
			return null;
		}
		$decoded = json_decode( $notes, true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}
		if ( isset( $decoded['payload'] ) && is_array( $decoded['payload'] ) ) {
			return $decoded['payload'];
		}
		return null;
	}

	private static function read_headline_from_notes( ?string $notes ): ?string {
		if ( $notes === null || $notes === '' ) {
			return null;
		}
		$decoded = json_decode( $notes, true );
		if ( is_array( $decoded ) && isset( $decoded['headline'] ) && is_string( $decoded['headline'] ) ) {
			return $decoded['headline'];
		}
		return null;
	}
}
