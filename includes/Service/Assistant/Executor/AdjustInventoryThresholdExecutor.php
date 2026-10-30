<?php
/**
 * adjust_inventory_threshold executor.
 *
 * Persists a per-product inventory threshold override into the
 * `mbawoo_inventory_threshold_overrides` option, encoded as a JSON map of
 * product_id => { threshold, updatedAt }. The inventory forecaster
 * reads this option on its next tick and replaces the shop default
 * for the listed SKUs.
 *
 * Distinct from set_inventory_threshold: this executor assumes an
 * existing override (the action body carries currentThreshold) and is
 * emitted for products the merchant has already tuned manually.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class AdjustInventoryThresholdExecutor extends AbstractDeeplinkExecutor {

	public const OPTION = 'mbawoo_inventory_threshold_overrides';

	public function __construct( private readonly \wpdb $wpdb ) {}

	public function action_type(): string {
		return 'adjust_inventory_threshold';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required( $params, array( 'productId', 'currentThreshold', 'suggestedThreshold', 'projectedDemand' ) );
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$product_id          = (string) $params['productId'];
		$current_threshold   = (int) $params['currentThreshold'];
		$suggested_threshold = (int) $params['suggestedThreshold'];
		$projected_demand    = (int) $params['projectedDemand'];

		$overrides                = $this->read_overrides();
		$overrides[ $product_id ] = array(
			'threshold' => $suggested_threshold,
			'updatedAt' => gmdate( 'c' ),
		);
		$this->write_overrides( $overrides );

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Set inventory threshold for %s to %d (was %d, projected demand %d).',
				$product_id,
				$suggested_threshold,
				$current_threshold,
				$projected_demand
			),
			'url'     => $this->admin_link( 'mbawoo-forecasts' ),
			'detail'  => array(
				'productId'         => $product_id,
				'previousThreshold' => $current_threshold,
				'newThreshold'      => $suggested_threshold,
				'projectedDemand'   => $projected_demand,
			),
		);
	}

	/** @return array<string, array{threshold:int, updatedAt:string}> */
	private function read_overrides(): array {
		$raw = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}
		$out = array();
		foreach ( $raw as $pid => $entry ) {
			if ( is_array( $entry ) && isset( $entry['threshold'] ) ) {
				$out[ (string) $pid ] = array(
					'threshold' => (int) $entry['threshold'],
					'updatedAt' => isset( $entry['updatedAt'] ) ? (string) $entry['updatedAt'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * @param array<string, array{threshold:int, updatedAt:string}> $overrides
	 */
	private function write_overrides( array $overrides ): void {
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $overrides, false );
		}
	}
}
