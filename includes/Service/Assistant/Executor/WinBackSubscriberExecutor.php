<?php
/**
 * win_back_subscriber (Tier C subscription) executor.
 *
 * Drafts a deeplink into the WC Subscriptions admin filtered by
 * contract id, with the recommended discount + bundle products
 * preloaded. Real discount/bundle commit happens in
 * /wp-admin/admin.php?page=wc-subscriptions when the merchant
 * confirms.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

use MarketBasketAnalysis\WooCommerce\Service\SubscriptionIntelligence\ChurnPredictor;

defined( 'ABSPATH' ) || exit;

final class WinBackSubscriberExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'win_back_subscriber';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required(
			$params,
			array( 'subscriptionContractId', 'customerId', 'churnRiskScore', 'recommendedDiscount', 'suggestedBundleProducts' )
		);
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$contract = (string) $params['subscriptionContractId'];
		$customer = (string) $params['customerId'];
		$risk     = max( 0.0, min( 1.0, (float) $params['churnRiskScore'] ) );
		$discount = (float) $params['recommendedDiscount'];
		if ( ! is_array( $params['suggestedBundleProducts'] ) ) {
			return $this->fail( 'action_params.suggestedBundleProducts must be an array.' );
		}
		$bundle = array_map( 'strval', $params['suggestedBundleProducts'] );

		// Pull the latest cached risk from the predictor so we never
		// surface a stale Shopify-side score; the predictor gracefully
		// no-ops when WC Subscriptions isn't active.
		$risk = $this->fresh_risk_or( $contract, $risk );

		$url = $this->admin_link(
			'mbawoo-subscription-insights',
			array(
				'contract' => $contract,
				'customer' => $customer,
				'discount' => (string) $discount,
				'product'  => implode( ',', $bundle ),
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted win-back for subscriber %s (risk=%s, discount=%s%%).',
				$customer,
				number_format( $risk, 2 ),
				number_format( $discount, 1 )
			),
			'url'     => $url,
			'detail'  => array(
				'subscriptionContractId'  => $contract,
				'customerId'              => $customer,
				'churnRiskScore'          => $risk,
				'recommendedDiscount'     => $discount,
				'suggestedBundleProducts' => $bundle,
			),
		);
	}

	/**
	 * Look up the freshest cached risk score for the given contract id.
	 * The Shopify port hands us an opaque contract id (a numeric WC
	 * subscription post id when porting from Shopify-equivalent rows);
	 * when the predictor can resolve it, prefer that score. When the
	 * predictor is unavailable (no WC Subscriptions) or the contract
	 * isn't numeric, fall back to the caller-supplied risk.
	 */
	private function fresh_risk_or( string $contract, float $fallback ): float {
		if ( ! ctype_digit( $contract ) ) {
			return $fallback;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return $fallback;
		}
		$predictor  = new ChurnPredictor( $wpdb );
		$prediction = $predictor->predict( (int) $contract );
		if ( is_array( $prediction ) && isset( $prediction['risk'] ) ) {
			return (float) $prediction['risk'];
		}
		return $fallback;
	}
}
