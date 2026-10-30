<?php
/**
 * propose_payment_term_extension (B2B) executor.
 *
 * Drafts a payment-term change deeplink for a company that's been a
 * reliable payer with rising AOV. The merchant confirms in the B2B
 * plugin's term-management UI; we never write payment terms here
 * directly.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class ProposePaymentTermExtensionExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'propose_payment_term_extension';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required( $params, array( 'companyGid', 'currentTermDays', 'suggestedTermDays', 'justification' ) );
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$company        = (string) $params['companyGid'];
		$current_term   = max( 0, (int) $params['currentTermDays'] );
		$suggested_term = max( 0, (int) $params['suggestedTermDays'] );
		$justification  = (string) $params['justification'];

		$url = $this->admin_link(
			'mbawoo-b2b',
			array(
				'company'       => $company,
				'currentTerm'   => (string) $current_term,
				'suggestedTerm' => (string) $suggested_term,
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted payment-term proposal: Net-%d -> Net-%d (company %s).',
				$current_term,
				$suggested_term,
				$company
			),
			'url'     => $url,
			'detail'  => array(
				'companyGid'        => $company,
				'currentTermDays'   => $current_term,
				'suggestedTermDays' => $suggested_term,
				'justification'     => $justification,
			),
		);
	}
}
