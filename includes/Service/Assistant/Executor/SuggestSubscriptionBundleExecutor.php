<?php
/**
 * suggest_subscription_bundle (Tier C subscription) executor.
 *
 * Drafts a deeplink into the subscription-insights admin for a
 * customer who hasn't subscribed yet but whose buying pattern
 * resembles top subscribers. The merchant turns the deeplink into a
 * marketing campaign in their preferred ESP.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class SuggestSubscriptionBundleExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'suggest_subscription_bundle';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required(
			$params,
			array( 'customerId', 'candidateProductIds', 'projectedMonthlyRevenue' )
		);
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$customer = (string) $params['customerId'];
		if ( ! is_array( $params['candidateProductIds'] ) || $params['candidateProductIds'] === array() ) {
			return $this->fail( 'action_params.candidateProductIds must be a non-empty array.' );
		}
		$products = array_map( 'strval', $params['candidateProductIds'] );
		$monthly  = (float) $params['projectedMonthlyRevenue'];

		$url = $this->admin_link(
			'mbawoo-subscription-insights',
			array(
				'customer' => $customer,
				'product'  => implode( ',', $products ),
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted subscription bundle suggestion for customer %s (projected $%s/mo).',
				$customer,
				number_format( $monthly, 2 )
			),
			'url'     => $url,
			'detail'  => array(
				'customerId'              => $customer,
				'candidateProductIds'     => $products,
				'projectedMonthlyRevenue' => $monthly,
			),
		);
	}
}
