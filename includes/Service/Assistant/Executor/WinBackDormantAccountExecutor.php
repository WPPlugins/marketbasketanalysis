<?php
/**
 * win_back_dormant_account (B2B) executor.
 *
 * Drafts a win-back outreach surface deeplink for a B2B company that
 * has gone quiet vs. its prior cadence. Same draft-only philosophy as
 * the other B2B arms.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class WinBackDormantAccountExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'win_back_dormant_account';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required( $params, array( 'companyGid', 'dormantDays', 'suggestedOffer' ) );
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$company = (string) $params['companyGid'];
		$days    = max( 0, (int) $params['dormantDays'] );
		$offer   = (string) $params['suggestedOffer'];

		$url = $this->admin_link(
			'mbawoo-b2b',
			array(
				'company' => $company,
				'offer'   => $offer,
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf( 'Drafted win-back outreach for company %s (dormant %d days).', $company, $days ),
			'url'     => $url,
			'detail'  => array(
				'companyGid'     => $company,
				'dormantDays'    => $days,
				'suggestedOffer' => $offer,
			),
		);
	}
}
