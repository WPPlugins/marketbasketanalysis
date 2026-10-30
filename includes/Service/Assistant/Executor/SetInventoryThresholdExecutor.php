<?php
/**
 * set_inventory_threshold (Tier C catalog hygiene) executor.
 *
 * Writes the first inventory threshold for a SKU that previously had
 * none. Distinct from adjust_inventory_threshold (which expects an
 * existing override). Same persistence target (the
 * `mbawoo_inventory_threshold_overrides` option JSON map) so the
 * forecaster reads one source.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class SetInventoryThresholdExecutor extends AbstractDeeplinkExecutor {

	public const OPTION = AdjustInventoryThresholdExecutor::OPTION;

	public function __construct( private readonly \wpdb $wpdb ) {}

	public function action_type(): string {
		return 'set_inventory_threshold';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required(
			$params,
			array( 'productId', 'suggestedThreshold', 'projectedDemand' )
		);
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$product_id          = (string) $params['productId'];
		$suggested_threshold = max( 0, (int) $params['suggestedThreshold'] );
		$projected_demand    = max( 0, (int) $params['projectedDemand'] );

		$raw = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}
		$raw[ $product_id ] = array(
			'threshold' => $suggested_threshold,
			'updatedAt' => gmdate( 'c' ),
		);
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $raw, false );
		}

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Set first inventory threshold for %s to %d (projected demand %d).',
				$product_id,
				$suggested_threshold,
				$projected_demand
			),
			'url'     => $this->admin_link( 'mbawoo-catalog-hygiene' ),
			'detail'  => array(
				'productId'       => $product_id,
				'newThreshold'    => $suggested_threshold,
				'projectedDemand' => $projected_demand,
			),
		);
	}
}
