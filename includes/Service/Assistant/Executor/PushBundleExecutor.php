<?php
/**
 * push_bundle executor.
 *
 * Drafts a bundle campaign deeplink to the MBA opportunities admin
 * page with the rule id pre-applied as a filter. Same draft-only
 * philosophy as the Shopify port: we never push email on the
 * merchant's behalf without an explicit confirm click in their
 * existing marketing tool (Mailchimp, Klaviyo, WC native).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class PushBundleExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'push_bundle';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required( $params, array( 'ruleId', 'productAId', 'productBId' ) );
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$rule_id         = (string) $params['ruleId'];
		$product_a       = (string) $params['productAId'];
		$product_b       = (string) $params['productBId'];
		$segment_summary = isset( $params['segmentSummary'] ) ? (string) $params['segmentSummary'] : '';

		$url = $this->admin_link(
			'mbawoo-opportunities',
			array(
				'rule'     => $rule_id,
				'campaign' => 'bundle_' . $rule_id,
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted bundle campaign for rule %s (%s).',
				$rule_id,
				$segment_summary === '' ? 'no segment summary' : $segment_summary
			),
			'url'     => $url,
			'detail'  => array(
				'ruleId'         => $rule_id,
				'productAId'     => $product_a,
				'productBId'     => $product_b,
				'segmentSummary' => $segment_summary,
			),
		);
	}
}
