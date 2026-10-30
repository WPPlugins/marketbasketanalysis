<?php
/**
 * cross_store_bundle (Tier C cross-store) executor.
 *
 * Promotes a bundle discovered in one sister shop into another. The
 * executor only flags the bundle as a candidate; the merchant
 * confirms in the target shop's admin install — same Polaris-style
 * gating as the pricing arms.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class CrossStoreBundleExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'cross_store_bundle';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required(
			$params,
			array( 'sourceShop', 'targetShop', 'ruleId', 'productAId', 'productBId', 'lift', 'projectedCrossStoreRevenue' )
		);
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$source    = (string) $params['sourceShop'];
		$target    = (string) $params['targetShop'];
		$rule_id   = (string) $params['ruleId'];
		$product_a = (string) $params['productAId'];
		$product_b = (string) $params['productBId'];
		$lift      = (float) $params['lift'];
		$projected = (float) $params['projectedCrossStoreRevenue'];

		$url = $this->admin_link(
			'mbawoo-cross-store',
			array(
				'from'     => $source,
				'rule'     => $rule_id,
				'productA' => $product_a,
				'productB' => $product_b,
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted cross-store bundle: %s -> %s (lift=%s, projected $%s).',
				$source,
				$target,
				number_format( $lift, 2 ),
				number_format( $projected, 2 )
			),
			'url'     => $url,
			'detail'  => array(
				'sourceShop'                 => $source,
				'targetShop'                 => $target,
				'ruleId'                     => $rule_id,
				'productAId'                 => $product_a,
				'productBId'                 => $product_b,
				'lift'                       => $lift,
				'projectedCrossStoreRevenue' => $projected,
			),
		);
	}
}
