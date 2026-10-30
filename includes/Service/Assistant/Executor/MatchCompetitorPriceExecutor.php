<?php
/**
 * match_competitor_price (Tier C pricing) executor.
 *
 * Drafts a deeplink with the competitor's price preloaded. The
 * merchant confirms in the dashboard; the executor does not write
 * postmeta.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class MatchCompetitorPriceExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'match_competitor_price';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required(
			$params,
			array( 'productId', 'currentPriceUsd', 'competitorName', 'competitorPriceUsd' )
		);
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$product_id      = (string) $params['productId'];
		$current_price   = (float) $params['currentPriceUsd'];
		$competitor      = (string) $params['competitorName'];
		$competitor_pric = (float) $params['competitorPriceUsd'];

		$url = $this->admin_link(
			'mbawoo-pricing',
			array(
				'product'    => $product_id,
				'action'     => 'match_competitor_price',
				'target'     => number_format( $competitor_pric, 2, '.', '' ),
				'competitor' => $competitor,
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted price match for product %s vs %s: $%s -> $%s.',
				$product_id,
				$competitor,
				number_format( $current_price, 2 ),
				number_format( $competitor_pric, 2 )
			),
			'url'     => $url,
			'detail'  => array(
				'productId'          => $product_id,
				'currentPriceUsd'    => $current_price,
				'competitorName'     => $competitor,
				'competitorPriceUsd' => $competitor_pric,
			),
		);
	}
}
