<?php
/**
 * renew_contract (B2B) executor.
 *
 * Drafts a contract-renewal nudge surface deeplink. The merchant
 * confirms in their B2B plugin's admin; we don't mutate contract
 * rows directly here for the same reason as ProposeVolumeTier.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class RenewContractExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'renew_contract';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required( $params, array( 'companyGid', 'contractEndDate', 'renewalReason' ) );
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$company = (string) $params['companyGid'];
		$end     = (string) $params['contractEndDate'];
		$reason  = (string) $params['renewalReason'];

		$url = $this->admin_link(
			'mbawoo-b2b',
			array(
				'company' => $company,
				'renewal' => $end,
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf( 'Drafted renewal nudge for company %s (contract ends %s).', $company, $end ),
			'url'     => $url,
			'detail'  => array(
				'companyGid'      => $company,
				'contractEndDate' => $end,
				'renewalReason'   => $reason,
			),
		);
	}
}
