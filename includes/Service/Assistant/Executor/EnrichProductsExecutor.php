<?php
/**
 * enrich_products (Bet 1) executor.
 *
 * Deeplinks the merchant into the MBA catalog-enrichment dashboard
 * with the suggested-field type pre-filtered. No LLM call here; the
 * merchant applies suggestions one-by-one through the dashboard
 * behind a confirmation modal.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class EnrichProductsExecutor extends AbstractDeeplinkExecutor {

	/** Allow-list of suggested field types. Mirrors actionTypes.ts. */
	public const VALID_FIELDS = array( 'description', 'alt_text', 'category_tags', 'seo_meta' );

	public function action_type(): string {
		return 'enrich_products';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required( $params, array( 'lowQualityCount', 'suggestedFields', 'projectedSeoImpact' ) );
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$low_quality_count = max( 0, (int) $params['lowQualityCount'] );
		$projected_impact  = max( 0, (int) $params['projectedSeoImpact'] );

		if ( ! is_array( $params['suggestedFields'] ) || $params['suggestedFields'] === array() ) {
			return $this->fail( 'action_params.suggestedFields must be a non-empty array.' );
		}
		$fields = array();
		foreach ( $params['suggestedFields'] as $f ) {
			$f = (string) $f;
			if ( ! in_array( $f, self::VALID_FIELDS, true ) ) {
				return $this->fail( 'action_params.suggestedFields contains unsupported value: ' . $f );
			}
			$fields[] = $f;
		}

		$args = array(
			'field'     => $fields[0],
			'minIssues' => '1',
		);
		$url  = $this->admin_link( 'mbawoo-catalog-enrichment', $args );

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted catalog enrichment plan for %d low-quality listings (+%d projected SEO score).',
				$low_quality_count,
				$projected_impact
			),
			'url'     => $url,
			'detail'  => array(
				'lowQualityCount'    => $low_quality_count,
				'suggestedFields'    => $fields,
				'projectedSeoImpact' => $projected_impact,
			),
		);
	}
}
