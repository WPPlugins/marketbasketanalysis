<?php
/**
 * propose_volume_tier (B2B) executor.
 *
 * Drafts a deeplink into the host site's WC Customers admin filtered
 * by company id, with the proposed tier qty + discount surfaced as
 * query args. The merchant confirms the tier in their active B2B
 * plugin (B2BKing / Wholesale Suite / WooCommerce B2B) — we do NOT
 * write tier rows on their behalf because the plugins each store
 * tiers under a different schema and overwriting the wrong one would
 * leave the merchant with stale pricing.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class ProposeVolumeTierExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'propose_volume_tier';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required( $params, array( 'companyGid', 'productGid', 'thresholdUnits', 'discountPct' ) );
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$company   = (string) $params['companyGid'];
		$product   = (string) $params['productGid'];
		$threshold = max( 1, (int) $params['thresholdUnits'] );
		$discount  = (float) $params['discountPct'];

		$url = $this->admin_link(
			'mbawoo-b2b',
			array(
				'company'   => $company,
				'product'   => $product,
				'threshold' => (string) $threshold,
				'discount'  => (string) $discount,
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted volume-tier proposal: %s%% off at %d units (company %s).',
				number_format( $discount, 1 ),
				$threshold,
				$company
			),
			'url'     => $url,
			'detail'  => array(
				'companyGid'     => $company,
				'productGid'     => $product,
				'thresholdUnits' => $threshold,
				'discountPct'    => $discount,
			),
		);
	}
}
