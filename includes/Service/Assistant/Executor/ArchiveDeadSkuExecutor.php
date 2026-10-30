<?php
/**
 * archive_dead_sku (Tier C catalog hygiene) executor.
 *
 * Drafts a deeplink into the MBA catalog-hygiene dashboard with the
 * SKU + sunk-capital info preloaded. The merchant clicks "Archive" in
 * the dashboard which fires the actual WC product status update; the
 * executor itself never sets `post_status='draft'`.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class ArchiveDeadSkuExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'archive_dead_sku';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required(
			$params,
			array( 'productId', 'daysWithoutSale', 'inventoryUnits', 'capitalSunkUsd' )
		);
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$product_id   = (string) $params['productId'];
		$days_idle    = max( 0, (int) $params['daysWithoutSale'] );
		$inv_units    = max( 0, (int) $params['inventoryUnits'] );
		$capital_sunk = (float) $params['capitalSunkUsd'];

		$url = $this->admin_link(
			'mbawoo-catalog-hygiene',
			array(
				'action'    => 'archive_dead_sku',
				'productId' => $product_id,
				'days'      => (string) $days_idle,
				'inv'       => (string) $inv_units,
				'capital'   => number_format( $capital_sunk, 2, '.', '' ),
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted archive for product %s (%d days without sale, %d units, $%s sunk).',
				$product_id,
				$days_idle,
				$inv_units,
				number_format( $capital_sunk, 2 )
			),
			'url'     => $url,
			'detail'  => array(
				'productId'       => $product_id,
				'daysWithoutSale' => $days_idle,
				'inventoryUnits'  => $inv_units,
				'capitalSunkUsd'  => $capital_sunk,
			),
		);
	}
}
