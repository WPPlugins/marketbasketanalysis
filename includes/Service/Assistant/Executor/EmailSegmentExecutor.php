<?php
/**
 * email_segment executor.
 *
 * Drafts a deeplink into WooCommerce's email customers tool with the
 * subject + product ids pre-applied. WC core doesn't ship a segmented-
 * email composer, so the deeplink lands at /wp-admin/edit.php?post_type=
 * shop_order — the merchant follows up in their preferred ESP. The
 * payload is captured in the audit row so attribution can run on the
 * 14-day window regardless of which tool the merchant uses.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class EmailSegmentExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'email_segment';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required( $params, array( 'segmentName', 'productIds', 'suggestedSubject' ) );
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}
		if ( ! is_array( $params['productIds'] ) || $params['productIds'] === array() ) {
			return $this->fail( 'action_params.productIds must be a non-empty array.' );
		}

		$segment  = (string) $params['segmentName'];
		$subject  = (string) $params['suggestedSubject'];
		$pid_list = array_map( 'strval', $params['productIds'] );

		$url = $this->admin_link(
			'mbawoo-opportunities',
			array(
				'segment' => $segment,
				'subject' => $subject,
				'product' => implode( ',', $pid_list ),
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted email to %s (%d products).',
				$segment,
				count( $pid_list )
			),
			'url'     => $url,
			'detail'  => array(
				'segmentName'      => $segment,
				'productIds'       => $pid_list,
				'suggestedSubject' => $subject,
			),
		);
	}
}
