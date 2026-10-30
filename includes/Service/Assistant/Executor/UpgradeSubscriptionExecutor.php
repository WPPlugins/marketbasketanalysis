<?php
/**
 * upgrade_subscription (Tier C subscription) executor.
 *
 * Drafts a deeplink into the WC Subscriptions admin with a proposed
 * tier change preloaded. The merchant confirms the change-tier flow
 * there.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

use MarketBasketAnalysis\WooCommerce\Service\SubscriptionIntelligence\ChurnPredictor;

defined( 'ABSPATH' ) || exit;

final class UpgradeSubscriptionExecutor extends AbstractDeeplinkExecutor {

	/**
	 * Upgrade-suppression threshold. Above this risk we refuse to
	 * draft an upsell — the subscriber is likely to lapse and a
	 * win-back is more appropriate.
	 */
	private const SUPPRESS_UPGRADE_RISK = 0.70;

	public function action_type(): string {
		return 'upgrade_subscription';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required(
			$params,
			array( 'subscriptionContractId', 'currentTier', 'proposedTier', 'expectedRevenueLiftUsd' )
		);
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$contract = (string) $params['subscriptionContractId'];
		$from     = (string) $params['currentTier'];
		$to       = (string) $params['proposedTier'];
		$lift     = (float) $params['expectedRevenueLiftUsd'];

		// Pull cached churn risk; if the subscriber is high-risk we
		// suggest the merchant run a win-back first rather than
		// drafting an upsell. The predictor gracefully no-ops when WC
		// Subscriptions isn't active (returns null).
		$risk = $this->lookup_risk( $contract );
		if ( null !== $risk && $risk >= self::SUPPRESS_UPGRADE_RISK ) {
			return $this->fail(
				sprintf(
					'Upgrade suppressed: churn risk %s exceeds threshold %s. Run win_back_subscriber first.',
					number_format( $risk, 2 ),
					number_format( self::SUPPRESS_UPGRADE_RISK, 2 )
				)
			);
		}

		$url = $this->admin_link(
			'mbawoo-subscription-insights',
			array(
				'contract' => $contract,
				'from'     => $from,
				'to'       => $to,
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted tier upgrade proposal: %s -> %s (+$%s/mo).',
				$from,
				$to,
				number_format( $lift, 2 )
			),
			'url'     => $url,
			'detail'  => array(
				'subscriptionContractId' => $contract,
				'currentTier'            => $from,
				'proposedTier'           => $to,
				'expectedRevenueLiftUsd' => $lift,
				'churnRiskScore'         => $risk,
			),
		);
	}

	private function lookup_risk( string $contract ): ?float {
		if ( ! ctype_digit( $contract ) ) {
			return null;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return null;
		}
		$predictor  = new ChurnPredictor( $wpdb );
		$prediction = $predictor->predict( (int) $contract );
		if ( is_array( $prediction ) && isset( $prediction['risk'] ) ) {
			return (float) $prediction['risk'];
		}
		return null;
	}
}
