<?php
/**
 * merge_duplicate (Tier C catalog hygiene) executor.
 *
 * Drafts a deeplink into the catalog-hygiene merge UI. The merchant
 * confirms the merge there — this executor never mutates wc_product
 * rows directly because the merge requires a per-attribute decision
 * (which images, which description, which SKU wins) that only the
 * merchant can make.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class MergeDuplicateExecutor extends AbstractDeeplinkExecutor {

	public function action_type(): string {
		return 'merge_duplicate';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required(
			$params,
			array( 'primaryProductId', 'duplicateProductId', 'similarity' )
		);
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$primary    = (string) $params['primaryProductId'];
		$duplicate  = (string) $params['duplicateProductId'];
		$similarity = (float) $params['similarity'];

		$url = $this->admin_link(
			'mbawoo-catalog-hygiene',
			array(
				'action'     => 'merge_duplicate',
				'primary'    => $primary,
				'duplicate'  => $duplicate,
				'similarity' => number_format( $similarity, 2, '.', '' ),
			)
		);

		return array(
			'ok'      => true,
			'summary' => sprintf(
				'Drafted merge of %s into %s (similarity %s).',
				$duplicate,
				$primary,
				number_format( $similarity, 2 )
			),
			'url'     => $url,
			'detail'  => array(
				'primaryProductId'   => $primary,
				'duplicateProductId' => $duplicate,
				'similarity'         => $similarity,
			),
		);
	}
}
