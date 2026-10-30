<?php
/**
 * run_price_test (Tier C pricing) executor.
 *
 * Drafts a deeplink into the MBA pricing-intelligence dashboard's
 * A/B test scheduler. The merchant selects the segment + commits the
 * test in their existing checkout-experiment framework — we don't
 * mutate `_regular_price` directly.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class RunPriceTestExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'run_price_test';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required(
			$params,
			array( 'productId', 'currentPriceUsd', 'testPriceUsd', 'durationDays', 'expectedConversionLift' )
		);
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$product_id = (string) $params['productId'];
		$current    = (float) $params['currentPriceUsd'];
		$test       = (float) $params['testPriceUsd'];
		$duration   = max( 1, (int) $params['durationDays'] );
		$lift       = (float) $params['expectedConversionLift'];

		$url = $this->admin_link(
			'mbawoo-pricing',
			array(
				'product'  => $product_id,
				'action'   => 'run_price_test',
				'test'     => number_format( $test, 2, '.', '' ),
				'duration' => (string) $duration,
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted price test for product %s: $%s -> $%s over %d days (expected lift %s%%).',
				$product_id,
				number_format( $current, 2 ),
				number_format( $test, 2 ),
				$duration,
				number_format( $lift * 100, 1 )
			),
			'url'     => $url,
			'detail'  => array(
				'productId'              => $product_id,
				'currentPriceUsd'        => $current,
				'testPriceUsd'           => $test,
				'durationDays'           => $duration,
				'expectedConversionLift' => $lift,
			),
		);
	}
}
