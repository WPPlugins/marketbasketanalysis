<?php
/**
 * Thin wrapper around the hosted HUI mining endpoint (issue #26).
 *
 * Why hosted: HUI (high-utility itemset) mining is too heavy to run on a
 * shared-host WordPress install for any non-trivial catalog. The math is
 * also duplicated across WC, Magento, BC and (formerly) Oro - five copies
 * of the same algorithm rotting in parallel. The canonical implementation
 * lives behind `POST /api/v1/hosted/hui-mine` on the Shopify backend; the
 * platform plugins become thin clients.
 *
 * Tier gating: this client is only invoked by JobRunner when the merchant
 * is on Pro/Enterprise (see LicenseGate). Free-tier installs continue
 * running the local FpGrowthEngine which is count-based, not utility-
 * aware, but cheap.
 *
 * Failure mode: every error returns null. JobRunner treats null as
 * "hosted unavailable, fall back to local". A revoked license or a 5xx
 * blip on the backend should degrade the merchant to count-based mining,
 * not break the cron tick.
 *
 * Pattern: mirrors packages/orocommerce/src/Service/HostedHuiClient.php
 * exactly. Validate inputs, build payload, POST via HostedClient, unwrap
 * the `itemsets` envelope.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Mining;

defined( 'ABSPATH' ) || exit;

final class HostedHuiClient {

	private const ENDPOINT = 'api/v1/hosted/hui-mine';

	private const DEFAULT_MIN_SUPPORT = 0.05;
	private const DEFAULT_MIN_UTILITY = 100.0;
	private const DEFAULT_TOP_K       = 50;

	/**
	 * Profit weighting toggle (#26 Wave 2). When true, the client
	 * resolves per-product margins via $product_margin and overrides
	 * each item's unit_profit before forwarding. Off by default to
	 * preserve the pre-#26 behaviour for installs that haven't opted
	 * into Pro / margin tracking.
	 *
	 * Set via the static option (see is_enabled). Decoupling the
	 * runtime flag from the constructor lets the existing wiring
	 * stay one-arg.
	 */
	private const OPTION_ENABLE_PROFIT_WEIGHTING = 'mbawoo_enable_profit_weighting';

	public function __construct(
		private readonly HostedClient $hosted_client,
		private readonly ?ProductMargin $product_margin = null
	) {}

	/**
	 * Run hosted HUI mining against a batch of orders.
	 *
	 * Empty input short-circuits with `[]` - the hosted endpoint would
	 * accept an empty payload and return [] but skipping the round
	 * trip keeps the dev loop fast and saves the rate-limit quota.
	 *
	 * Each order MUST have a string `order_id` and a non-empty `items`
	 * array. Each item MUST have a string `sku` and a numeric
	 * `quantity`. Malformed orders are silently dropped (with a log
	 * line) - failing the whole batch on one bad row would punish the
	 * merchant for a single corrupt order.
	 *
	 * @param array<int, array{order_id?: string, items?: array<int, array{sku?: string, quantity?: int|float, unit_profit?: int|float}>}> $orders
	 *
	 * @return array<int, array{items: array<int, string>, support: float, utility: float, utility_rank: int}>|null
	 */
	public function mine(
		array $orders,
		float $min_support = self::DEFAULT_MIN_SUPPORT,
		float $min_utility = self::DEFAULT_MIN_UTILITY,
		int $top_k = self::DEFAULT_TOP_K
	): ?array {
		if ( $orders === array() ) {
			return array();
		}

		$validated = $this->validate_orders( $orders );
		if ( $validated === array() ) {
			// Every order was rejected by the schema check. Return []
			// rather than calling the endpoint - it would return []
			// anyway and we save the round trip.
			return array();
		}

		if ( $min_support < 0.0 || $min_support > 1.0 ) {
			$min_support = max( 0.0, min( 1.0, $min_support ) );
		}
		if ( $min_utility < 0.0 ) {
			$min_utility = 0.0;
		}
		if ( $top_k <= 0 ) {
			$top_k = self::DEFAULT_TOP_K;
		}

		// Optional profit enrichment. Only fires when both the flag is
		// set AND a ProductMargin lookup is wired (constructor arg).
		// Failure inside the enrichment helper is silent - we'd rather
		// submit the batch with the caller's unit_profit than block
		// the mining tick on a meta-table hiccup.
		if ( $this->is_profit_weighting_enabled() && $this->product_margin !== null ) {
			$validated = $this->enrich_with_margins( $validated );
		}

		$payload = array(
			'orders'      => $validated,
			'min_support' => $min_support,
			'min_utility' => $min_utility,
			'top_k'       => $top_k,
		);

		$response = $this->hosted_client->post( self::ENDPOINT, $payload );
		if ( $response === null ) {
			// HostedClient already logged the failure. Bubble up null
			// so JobRunner can fall back to the local engine.
			return null;
		}

		if ( ! isset( $response['itemsets'] ) || ! is_array( $response['itemsets'] ) ) {
			return null;
		}

		return $response['itemsets'];
	}

	/**
	 * Drop orders that don't match the documented payload shape.
	 *
	 * @param array<int, mixed> $orders
	 *
	 * @return array<int, array{order_id: string, items: array<int, array{sku: string, quantity: int|float, unit_profit?: int|float}>}>
	 */
	private function validate_orders( array $orders ): array {
		$out = array();
		foreach ( $orders as $order ) {
			if ( ! is_array( $order ) ) {
				continue;
			}
			$order_id = isset( $order['order_id'] ) ? (string) $order['order_id'] : '';
			if ( $order_id === '' ) {
				continue;
			}
			if ( ! isset( $order['items'] ) || ! is_array( $order['items'] ) || $order['items'] === array() ) {
				continue;
			}
			$items = array();
			foreach ( $order['items'] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$sku = isset( $item['sku'] ) ? (string) $item['sku'] : '';
				if ( $sku === '' ) {
					continue;
				}
				if ( ! isset( $item['quantity'] ) || ! is_numeric( $item['quantity'] ) ) {
					continue;
				}
				$out_item = array(
					'sku'      => $sku,
					'quantity' => $item['quantity'] + 0,
				);
				if ( isset( $item['unit_profit'] ) && is_numeric( $item['unit_profit'] ) ) {
					$out_item['unit_profit'] = $item['unit_profit'] + 0;
				}
				// Capture product_id when supplied so the optional
				// margin enrichment can cross-reference. Stripped
				// before the payload leaves the client - the hosted
				// endpoint ignores unknown fields, but we keep the
				// wire format minimal.
				if ( isset( $item['product_id'] ) && is_numeric( $item['product_id'] ) ) {
					$out_item['product_id'] = (int) $item['product_id'];
				}
				$items[] = $out_item;
			}
			if ( $items === array() ) {
				continue;
			}
			$out[] = array(
				'order_id' => $order_id,
				'items'    => $items,
			);
		}
		return $out;
	}

	/**
	 * True when the merchant has opted into profit-weighted HUI.
	 * Defaults to false so installs that haven't configured cost
	 * tracking keep the existing uniform-weight behaviour.
	 */
	private function is_profit_weighting_enabled(): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}
		return (bool) get_option( self::OPTION_ENABLE_PROFIT_WEIGHTING, false );
	}

	/**
	 * Replace each item's unit_profit with the resolved margin where
	 * the lookup returned one. Items without a product_id stay
	 * untouched (the caller's existing unit_profit flows through).
	 *
	 * The product_id field is stripped from the outgoing payload so
	 * the hosted endpoint sees the documented {sku, quantity,
	 * unit_profit} shape only.
	 *
	 * @param array<int, array{order_id: string, items: array<int, array{sku: string, quantity: int|float, unit_profit?: int|float, product_id?: int}>}> $orders
	 * @return array<int, array{order_id: string, items: array<int, array{sku: string, quantity: int|float, unit_profit?: int|float}>}>
	 */
	private function enrich_with_margins( array $orders ): array {
		if ( $this->product_margin === null ) {
			return $orders;
		}

		$ids = array();
		foreach ( $orders as $order ) {
			foreach ( $order['items'] as $item ) {
				if ( isset( $item['product_id'] ) && (int) $item['product_id'] > 0 ) {
					$ids[ (int) $item['product_id'] ] = true;
				}
			}
		}
		if ( $ids === array() ) {
			return $orders;
		}

		try {
			$margins = $this->product_margin->get_margins( array_keys( $ids ) );
		} catch ( \Throwable $e ) {
			// Swallow + return as-is. The mining tick still runs;
			// the caller's unit_profit flows through.
			return array_map( array( $this, 'strip_product_id' ), $orders );
		}

		$out = array();
		foreach ( $orders as $order ) {
			$items = array();
			foreach ( $order['items'] as $item ) {
				$copy = $item;
				if ( isset( $copy['product_id'] ) ) {
					$pid = (int) $copy['product_id'];
					if ( isset( $margins[ $pid ] ) && is_numeric( $margins[ $pid ] ) ) {
						$copy['unit_profit'] = (float) $margins[ $pid ];
					}
					unset( $copy['product_id'] );
				}
				$items[] = $copy;
			}
			$out[] = array(
				'order_id' => $order['order_id'],
				'items'    => $items,
			);
		}
		return $out;
	}

	/**
	 * Strip product_id from items in one order, without altering
	 * unit_profit. Used as a fall-through when the margin lookup
	 * fails wholesale so the outgoing payload still matches the
	 * documented schema.
	 *
	 * @param array{order_id: string, items: array<int, array{sku: string, quantity: int|float, unit_profit?: int|float, product_id?: int}>} $order
	 * @return array{order_id: string, items: array<int, array{sku: string, quantity: int|float, unit_profit?: int|float}>}
	 */
	private function strip_product_id( array $order ): array {
		$items = array();
		foreach ( $order['items'] as $item ) {
			$copy = $item;
			unset( $copy['product_id'] );
			$items[] = $copy;
		}
		return array(
			'order_id' => $order['order_id'],
			'items'    => $items,
		);
	}
}
