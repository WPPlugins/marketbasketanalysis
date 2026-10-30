<?php
/**
 * adjust_price (Tier C pricing) executor.
 *
 * Drafts a deeplink into the MBA pricing-intelligence dashboard, with
 * the product + suggested price preloaded. We intentionally do NOT
 * mutate `_regular_price` postmeta here — the merchant confirms the
 * change in their product editor through the dashboard's "Apply"
 * button, which is gated behind a confirmation modal.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class AdjustPriceExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'adjust_price';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required(
			$params,
			array( 'productId', 'currentPriceUsd', 'suggestedPriceUsd', 'expectedRevenueImpactUsd', 'confidence', 'reason' )
		);
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$product_id    = (string) $params['productId'];
		$current_price = (float) $params['currentPriceUsd'];
		$suggested     = (float) $params['suggestedPriceUsd'];
		$expected_lift = (float) $params['expectedRevenueImpactUsd'];
		$confidence    = max( 0.0, min( 1.0, (float) $params['confidence'] ) );
		$reason        = (string) $params['reason'];

		$url = $this->admin_link(
			'mbawoo-pricing',
			array(
				'product'    => $product_id,
				'action'     => 'adjust_price',
				'suggested'  => number_format( $suggested, 2, '.', '' ),
				'current'    => number_format( $current_price, 2, '.', '' ),
				'confidence' => number_format( $confidence, 2, '.', '' ),
				'reason'     => $reason,
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted price adjustment for product %s: $%s -> $%s (lift $%s, confidence %s, %s).',
				$product_id,
				number_format( $current_price, 2 ),
				number_format( $suggested, 2 ),
				number_format( $expected_lift, 2 ),
				number_format( $confidence, 2 ),
				$reason
			),
			'url'     => $url,
			'detail'  => array(
				'productId'                => $product_id,
				'currentPriceUsd'          => $current_price,
				'suggestedPriceUsd'        => $suggested,
				'expectedRevenueImpactUsd' => $expected_lift,
				'confidence'               => $confidence,
				'reason'                   => $reason,
			),
		);
	}
}
