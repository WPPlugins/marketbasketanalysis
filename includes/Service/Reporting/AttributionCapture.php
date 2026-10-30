<?php
/**
 * Attribution capture worker for the Reports surface.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Reporting;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Repository\AttributedOrderRepository;
use MarketBasketAnalysis\WooCommerce\Repository\JobRepository;

/**
 * Proves the standing value of MarketBasketAnalysis by crediting real
 * WooCommerce orders to the recommendations the app surfaced. On the
 * woocommerce_order_status_completed / woocommerce_order_status_processing
 * transitions it inspects the order and, when it can ground the order to
 * an activated recommendation, writes one idempotent
 * wp_mbawoo_reports_attributed_order row the Reports page reads.
 *
 * This is the WooCommerce port of the BigCommerce orders/created
 * attribution capture
 * (packages/bigcommerce/app/services/reporting/attributionCapture.server.ts).
 * It is DISTINCT from Service\Assistant\AttributionTracker, which credits
 * typed weekly-plan action executions; this worker credits the
 * recommendation surface itself.
 *
 * Two grounded signals, strongest first (the same precedence as BC):
 *
 *   1. "bundle_promotion": the order applied a coupon this app wired from
 *      an activated bundle opportunity. We match the order's applied
 *      coupon codes against the MBA bundle-coupon marker
 *      (code prefix "mba-bundle"). When the code carries the originating
 *      rule id (e.g. "mba-bundle-42", written by PushBundleExecutor's
 *      "bundle_<ruleId>" campaign), we resolve it to the live opportunity
 *      so the credit attaches to the right row. This is the strongest
 *      claim: the shopper received the exact cart discount the app wired.
 *
 *   2. "recommended_pair": the order's line items contain BOTH sides of an
 *      ACTIVE opportunity's recommended pair (every antecedent product id
 *      plus the consequent product id), even with no discount applied.
 *      This credits the FBT / cross-sell surface that recommends the pair.
 *
 * Design constraints (these mirror the BC capture's contract):
 *   - IDEMPOTENT: the row is UNIQUE on order_id, and the repository writes
 *     with INSERT IGNORE, so a status-transition replay can never
 *     double-count.
 *   - NON-FATAL: every failure mode is swallowed. Nothing here throws into
 *     the order-status hook, so a detection failure can never break order
 *     processing or mining.
 *   - NO PII: only the order id, the matched product ids, and the
 *     attributed subtotal are persisted. No customer identifier is stored.
 *
 * The detection math (match_attribution) is pure so it unit-tests without
 * a live store; the resolve + persist halves wrap it.
 */
final class AttributionCapture {

	/**
	 * Coupon-code prefix that marks a coupon as an MBA bundle promotion.
	 * Any coupon applied to the order whose code starts with this is the
	 * WooCommerce analog of a BigCommerce OpportunityPromotion firing. The
	 * trailing segment, when numeric, is the originating rule id (matching
	 * PushBundleExecutor's "bundle_<ruleId>" campaign), used to resolve the
	 * crediting opportunity.
	 */
	private const BUNDLE_COUPON_PREFIX = 'mba-bundle';

	/**
	 * Cap on the active opportunities resolved per order so the per-order
	 * cost stays bounded on large stores. Mirrors the BC loadActivePairs
	 * limit.
	 */
	private const ACTIVE_PAIR_LIMIT = 500;

	/**
	 * Request-lifetime cache of whether the mba tables exist, so a store
	 * without them (before the first activation, or a partial install) does
	 * not log a DB error on every completed-order transition.
	 */
	private ?bool $tables_ready = null;

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly AttributedOrderRepository $repository
	) {}

	/**
	 * Wire the WC order-status hooks. Both transitions a paid order can
	 * pass through fire the capture; the UNIQUE order_id row guarantees
	 * at-most-once attribution regardless of how many times they fire.
	 */
	public function register_hooks(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_order_status' ), 30, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_order_status' ), 30, 1 );
	}

	/**
	 * WC order-status hook entry point. Best-effort + non-fatal: every
	 * failure mode resolves to a quiet return so order processing is never
	 * disturbed.
	 *
	 * @param int|string $order_id WC order id.
	 */
	public function on_order_status( $order_id ): void {
		try {
			$order_id = (int) $order_id;
			if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
				return;
			}

			// Cheap idempotency pre-check: skip all work when this order is
			// already attributed. The UNIQUE index is still the backstop.
			if ( $this->repository->exists_for_order( $order_id ) ) {
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			$snapshot = $this->snapshot_order( $order_id, $order );
			if ( $snapshot === null ) {
				return;
			}

			$active_pairs = $this->load_active_pairs();
			if ( $snapshot['coupon_codes'] === array() && $active_pairs === array() ) {
				// Nothing to attribute against.
				return;
			}

			$match = self::match_attribution(
				$snapshot['product_ids'],
				$snapshot['coupon_codes'],
				$active_pairs
			);
			if ( $match === null ) {
				return;
			}

			$this->repository->insert_if_absent(
				$order_id,
				$match['opportunity_id'],
				$match['attribution_type'],
				$snapshot['revenue'],
				$snapshot['currency'],
				$match['bundle_product_ids']
			);
		} catch ( \Throwable $e ) {
			// Belt-and-suspenders: no detection failure can break the
			// order-status transition. Swallow and move on.
			return;
		}
	}

	/**
	 * Pure detection: decide whether an order is MBA-attributable, and
	 * with which signal. Precedence: bundle_promotion beats
	 * recommended_pair (a real discount is the stronger claim). Returns
	 * null when neither signal fires.
	 *
	 * @param int[]                      $product_ids Distinct order line-item product ids.
	 * @param array<int, array{code:string, opportunity_id:int}> $coupon_signals Applied MBA bundle coupons.
	 * @param array<int, array{opportunity_id:int, antecedent_ids:int[], consequent_id:int}> $active_pairs
	 * @return array{attribution_type:string, opportunity_id:int, bundle_product_ids:int[]}|null
	 */
	public static function match_attribution(
		array $product_ids,
		array $coupon_signals,
		array $active_pairs
	): ?array {
		$product_set = array();
		foreach ( $product_ids as $pid ) {
			$int = (int) $pid;
			if ( $int > 0 ) {
				$product_set[ $int ] = true;
			}
		}

		// Signal 1: an MBA bundle coupon fired on this order.
		if ( $coupon_signals !== array() ) {
			$signal = $coupon_signals[0];
			return array(
				'attribution_type'   => AttributedOrderRepository::TYPE_BUNDLE_PROMOTION,
				'opportunity_id'     => (int) $signal['opportunity_id'],
				// Credit the products actually on the order.
				'bundle_product_ids' => array_keys( $product_set ),
			);
		}

		// Signal 2: the order contains both sides of an active pair.
		if ( count( $product_set ) >= 2 && $active_pairs !== array() ) {
			foreach ( $active_pairs as $pair ) {
				$consequent = (int) $pair['consequent_id'];
				if ( $consequent <= 0 || ! isset( $product_set[ $consequent ] ) ) {
					continue;
				}
				$antecedents = array();
				$ok          = true;
				foreach ( $pair['antecedent_ids'] as $aid ) {
					$aid = (int) $aid;
					if ( $aid <= 0 ) {
						$ok = false;
						break;
					}
					if ( ! isset( $product_set[ $aid ] ) ) {
						$ok = false;
						break;
					}
					$antecedents[] = $aid;
				}
				if ( ! $ok || $antecedents === array() ) {
					continue;
				}
				$bundle = array_values( array_unique( array_merge( $antecedents, array( $consequent ) ) ) );
				return array(
					'attribution_type'   => AttributedOrderRepository::TYPE_RECOMMENDED_PAIR,
					'opportunity_id'     => (int) $pair['opportunity_id'],
					'bundle_product_ids' => $bundle,
				);
			}
		}

		return null;
	}

	/**
	 * Normalize a WC order into the shape the matcher consumes: distinct
	 * line-item product ids, applied MBA bundle-coupon signals, the
	 * attributed subtotal, and the currency. No customer data leaks out.
	 * Returns null when the order has no line items.
	 *
	 * @param \WC_Order|object $order
	 * @return array{product_ids:int[], coupon_codes:array<int, array{code:string, opportunity_id:int}>, revenue:float, currency:string}|null
	 */
	private function snapshot_order( int $order_id, $order ): ?array {
		$product_ids = array();
		$subtotal    = 0.0;
		if ( method_exists( $order, 'get_items' ) ) {
			foreach ( $order->get_items() as $item ) {
				$pid = (int) ( method_exists( $item, 'get_product_id' ) ? $item->get_product_id() : 0 );
				if ( $pid > 0 ) {
					$product_ids[ $pid ] = $pid;
				}
				if ( method_exists( $item, 'get_subtotal' ) ) {
					$subtotal += (float) $item->get_subtotal();
				} elseif ( method_exists( $item, 'get_total' ) ) {
					$subtotal += (float) $item->get_total();
				}
			}
		}
		$product_ids = array_values( $product_ids );
		if ( $product_ids === array() ) {
			return null;
		}

		// Attributed revenue = the line-item subtotal (pre shipping/tax),
		// the honest credit for a bundle / pair. Fall back to the order
		// total when no line subtotal was available.
		$revenue = $subtotal;
		if ( $revenue <= 0.0 && method_exists( $order, 'get_total' ) ) {
			$revenue = (float) $order->get_total();
		}

		$currency = method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : '';
		if ( $currency === '' && function_exists( 'get_woocommerce_currency' ) ) {
			$currency = (string) get_woocommerce_currency();
		}

		return array(
			'product_ids'  => $product_ids,
			'coupon_codes' => $this->mbawoo_bundle_coupon_signals( $order ),
			'revenue'      => $revenue,
			'currency'     => $currency,
		);
	}

	/**
	 * The applied coupons on the order whose code marks them as MBA bundle
	 * promotions, each resolved (when possible) to the opportunity that
	 * created them. Returns the strongest-resolved signals first
	 * (opportunity-resolved before unresolved) so the matcher credits a
	 * concrete opportunity when one is recoverable.
	 *
	 * The WC analog of the BigCommerce promotion map: a coupon code
	 * starting with "mba-bundle" is the marker; a trailing numeric segment
	 * is the originating rule id (PushBundleExecutor writes the campaign as
	 * "bundle_<ruleId>"), resolved to the live opportunity here.
	 *
	 * @param \WC_Order|object $order
	 * @return array<int, array{code:string, opportunity_id:int}>
	 */
	private function mbawoo_bundle_coupon_signals( $order ): array {
		$codes = array();
		if ( method_exists( $order, 'get_coupon_codes' ) ) {
			$codes = (array) $order->get_coupon_codes();
		} elseif ( method_exists( $order, 'get_used_coupons' ) ) {
			$codes = (array) $order->get_used_coupons();
		}

		$resolved   = array();
		$unresolved = array();
		foreach ( $codes as $raw ) {
			$code = strtolower( trim( (string) $raw ) );
			if ( $code === '' || ! $this->is_mbawoo_bundle_code( $code ) ) {
				continue;
			}
			$rule_id        = $this->rule_id_from_code( $code );
			$opportunity_id = $rule_id > 0 ? $this->opportunity_id_for_rule( $rule_id ) : 0;
			$signal         = array(
				'code'           => $code,
				'opportunity_id' => $opportunity_id,
			);
			if ( $opportunity_id > 0 ) {
				$resolved[] = $signal;
			} else {
				$unresolved[] = $signal;
			}
		}

		return array_merge( $resolved, $unresolved );
	}

	/**
	 * True when a coupon code is an MBA bundle promotion: it starts with
	 * the bundle prefix followed by a separator ('-' or '_') or end of
	 * string, so an unrelated code that merely begins with the letters is
	 * not mistaken for one.
	 */
	private function is_mbawoo_bundle_code( string $code ): bool {
		$prefix = self::BUNDLE_COUPON_PREFIX;
		if ( $code === $prefix ) {
			return true;
		}
		$len = strlen( $prefix );
		if ( strncmp( $code, $prefix, $len ) !== 0 ) {
			return false;
		}
		$next = $code[ $len ] ?? '';
		return $next === '-' || $next === '_';
	}

	/**
	 * Pull the originating rule id from an MBA bundle coupon code. The
	 * code carries the rule id as its trailing numeric segment
	 * ("mba-bundle-42" / "mba_bundle_42"); returns 0 when the code carries
	 * no numeric suffix.
	 */
	private function rule_id_from_code( string $code ): int {
		if ( preg_match( '/(\d+)$/', $code, $m ) === 1 ) {
			return (int) $m[1];
		}
		return 0;
	}

	/**
	 * Resolve a rule id to its live, non-dismissed opportunity id, or 0
	 * when none exists. The opportunity row carries the crediting id the
	 * report builder joins on.
	 */
	private function opportunity_id_for_rule( int $rule_id ): int {
		$opps_table = $this->wpdb->prefix . 'mbawoo_opportunities';
		$id         = $this->wpdb->get_var(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix; value bound below.
				"SELECT opportunity_id FROM {$opps_table}
				 WHERE rule_id = %d AND override_dismissed = 0
				 ORDER BY opportunity_id DESC LIMIT 1",
				$rule_id
			)
		);
		return $id === null ? 0 : (int) $id;
	}

	/**
	 * Load the store's ACTIVE recommended pairs from the latest completed
	 * mining job, each as { opportunity_id, antecedent product ids,
	 * consequent product id }. WooCommerce rule item ids ARE the WC
	 * product ids (no ItemMap indirection like BC), so the antecedent /
	 * consequent ids map straight through.
	 *
	 * Bounded to ACTIVE_PAIR_LIMIT opportunities so the per-order cost
	 * stays small. A pair with no resolvable consequent is skipped.
	 *
	 * @return array<int, array{opportunity_id:int, antecedent_ids:int[], consequent_id:int}>
	 */
	private function load_active_pairs(): array {
		$opps_table  = $this->wpdb->prefix . 'mbawoo_opportunities';
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';
		$jobs_table  = $this->wpdb->prefix . 'mbawoo_jobs';

		// Cached table-exists guard. Without the mba tables (before the first
		// activation, or a partial install) the queries below would log a DB
		// error on every completed-order transition. Check once per request.
		if ( null === $this->tables_ready ) {
			$this->tables_ready = true;
			foreach ( array( $jobs_table, $rules_table, $opps_table ) as $mbawoo_table ) {
				$found = (string) $this->wpdb->get_var(
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SHOW TABLES LIKE with an escaped, bound pattern.
					$this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->wpdb->esc_like( $mbawoo_table ) )
				);
				if ( $found !== $mbawoo_table ) {
					$this->tables_ready = false;
					break;
				}
			}
		}
		if ( ! $this->tables_ready ) {
			return array();
		}

		// Scope to the latest completed job so we attribute against the
		// recommendations that are actually live, matching the storefront /
		// substitutions read path.
		$job_id = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted $wpdb->prefix.
				"SELECT job_id FROM {$jobs_table} WHERE status = %s ORDER BY finished_at DESC LIMIT 1",
				JobRepository::STATUS_DONE
			)
		);
		if ( $job_id <= 0 ) {
			return array();
		}

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from trusted $wpdb->prefix; values bound below.
				"SELECT o.opportunity_id, r.antecedent_json, r.antecedent_single_id, r.consequent_id
				 FROM {$opps_table} AS o
				 INNER JOIN {$rules_table} AS r ON r.rule_id = o.rule_id
				 WHERE o.job_id = %d AND o.override_dismissed = 0
				 ORDER BY o.override_pinned DESC, o.score DESC
				 LIMIT %d",
				$job_id,
				self::ACTIVE_PAIR_LIMIT
			),
			ARRAY_A
		);

		$pairs = array();
		foreach ( (array) $rows as $row ) {
			$consequent = (int) $row['consequent_id'];
			if ( $consequent <= 0 ) {
				continue;
			}
			$antecedents = self::antecedent_ids_from_row(
				(int) $row['antecedent_single_id'],
				(string) $row['antecedent_json']
			);
			if ( $antecedents === array() ) {
				continue;
			}
			$pairs[] = array(
				'opportunity_id' => (int) $row['opportunity_id'],
				'antecedent_ids' => $antecedents,
				'consequent_id'  => $consequent,
			);
		}
		return $pairs;
	}

	/**
	 * Resolve a rule's antecedent product ids. Prefers the denormalized
	 * single-antecedent column when set (the common single-item case),
	 * else decodes the antecedent_json int[]. Pure so the resolver tests
	 * without a database.
	 *
	 * @return int[]
	 */
	public static function antecedent_ids_from_row( int $antecedent_single_id, string $antecedent_json ): array {
		if ( $antecedent_single_id > 0 ) {
			return array( $antecedent_single_id );
		}
		$decoded = json_decode( $antecedent_json, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$ids = array();
		foreach ( $decoded as $value ) {
			$int = (int) $value;
			if ( $int > 0 ) {
				$ids[ $int ] = $int;
			}
		}
		return array_values( $ids );
	}
}
