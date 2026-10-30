<?php
/**
 * Catalog enrichment scan orchestrator (Tier 2 LLM catalog enrichment).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Enrichment;

defined( 'ABSPATH' ) || exit;

/**
 * The generator that fills the enrichment_cache so the catalog-enrichment
 * review queue stops being empty. The review surface (CatalogEnrichmentPage)
 * and the budget meter already exist; this is the "produce suggestions"
 * step. WooCommerce port of
 * packages/bigcommerce/app/services/enrichment/scan.server.ts.
 *
 * Flow per scan:
 *   1. Fetch a bounded batch of published, visible products (oldest-first
 *      so the slice is stable across re-runs).
 *   2. Score each product with the pure QualityScorer. A product with no
 *      LLM-fixable issue is skipped (no LLM spend).
 *   3. For each low-quality product, generate + cache a suggestion per
 *      fixable field via Enricher::enrich_for_scan(), stamping each row with
 *      source='scan' + the product's quality score so the review queue
 *      surfaces the worst listings first.
 *   4. Stop early once the monthly token cap would be exceeded. The budget
 *      is checked BEFORE each product so the scan reports an honest
 *      "stopped at the cap" count rather than burning a per-field
 *      budget_exceeded round-trip for every remaining product.
 *
 * The BYO-key gate is enforced by the caller (the admin-post handler
 * and the cron eligibility gate); this orchestrator assumes it is invoked
 * for a store that may generate. It still degrades gracefully when the key
 * is missing (enrich_for_scan returns false with reason=llm_not_configured
 * recorded as an event).
 *
 * Best-effort: a failure scoring or enriching one product never aborts the
 * batch. Idempotent: re-running a scan upserts the same pending cache rows
 * (the cache key is (product_id, field_type)), so the queue does not
 * accumulate duplicates, and a cache hit within the 7-day TTL spends no
 * token.
 */
final class CatalogScanner {

	/**
	 * Hard ceiling on products inspected in a single scan. A manual scan is
	 * a foreground action behind an admin request; we keep the batch bounded
	 * so it returns promptly even on a large catalog. The token budget is
	 * the real spend limit; this is the wall-clock limit. Mirrors the
	 * BigCommerce DEFAULT_MAX_PRODUCTS.
	 */
	public const DEFAULT_MAX_PRODUCTS = 100;

	private QualityScorer $scorer;

	/**
	 * Whether the store is already at/over its monthly token cap. Defaults to
	 * the real Enricher probe; tests inject a stub. Re-checked before each
	 * enrich so the scan stops on the exact product that crosses the cap.
	 *
	 * @var callable():bool
	 */
	private $budget_probe;

	/**
	 * Generate + cache one suggestion for (product_id, field_type, score).
	 * Returns true when a non-null suggestion landed. Defaults to the real
	 * Enricher::enrich_for_scan; tests inject a stub so the scan loop runs
	 * without an LLM or DB. Mirrors the BigCommerce ScanDeps seam.
	 *
	 * @var callable(int,string,int):bool
	 */
	private $enrich_one;

	/**
	 * @param callable():bool|null            $budget_probe
	 * @param callable(int,string,int):bool|null $enrich_one
	 */
	public function __construct(
		?QualityScorer $scorer = null,
		?callable $budget_probe = null,
		?callable $enrich_one = null
	) {
		$this->scorer = $scorer ?? new QualityScorer();

		if ( $budget_probe !== null && $enrich_one !== null ) {
			$this->budget_probe = $budget_probe;
			$this->enrich_one   = $enrich_one;
			return;
		}
		global $wpdb;
		$enricher           = new Enricher( $wpdb );
		$this->budget_probe = static fn(): bool => $enricher->is_budget_exceeded();
		$this->enrich_one   = static fn( int $pid, string $ft, int $score ): bool => $enricher->enrich_for_scan( $pid, $ft, $score );
	}

	/**
	 * Run a catalog scan. Returns a structured summary the admin handler /
	 * cron map to a banner / log line. Never throws.
	 *
	 * @return array{
	 *   ok:bool,
	 *   scanned:int,
	 *   low_quality:int,
	 *   suggestions_generated:int,
	 *   capped_at_budget:bool,
	 *   products_skipped_at_cap:int,
	 *   errors:int,
	 *   reason?:string,
	 * }
	 */
	public function scan( int $max_products = self::DEFAULT_MAX_PRODUCTS ): array {
		$result = array(
			'ok'                      => true,
			'scanned'                 => 0,
			'low_quality'             => 0,
			'suggestions_generated'   => 0,
			'capped_at_budget'        => false,
			'products_skipped_at_cap' => 0,
			'errors'                  => 0,
		);

		// Short-circuit if already over budget before we fetch the catalog:
		// nothing can be generated, so report it cleanly.
		if ( $this->is_over_budget() ) {
			$result['capped_at_budget'] = true;
			$result['reason']           = 'budget_exceeded';
			return $result;
		}

		$max = max( 1, min( self::DEFAULT_MAX_PRODUCTS, $max_products ) );

		if ( ! function_exists( 'wc_get_products' ) || ! function_exists( 'wc_get_product' ) ) {
			return array_merge(
				$result,
				array(
					'ok'     => false,
					'reason' => 'woocommerce_unavailable',
				)
			);
		}

		$ids = wc_get_products(
			array(
				'limit'      => $max,
				'status'     => 'publish',
				'visibility' => 'visible',
				'orderby'    => 'date',
				'order'      => 'ASC',
				'return'     => 'ids',
			)
		);

		foreach ( (array) $ids as $raw_id ) {
			$product_id = (int) $raw_id;
			if ( $product_id <= 0 ) {
				continue;
			}
			++$result['scanned'];

			$product = wc_get_product( $product_id );
			if ( ! $product instanceof \WC_Product ) {
				++$result['errors'];
				continue;
			}

			try {
				$scored = $this->scorer->score( $this->scored_input( $product ) );
			} catch ( \Throwable $e ) {
				++$result['errors'];
				continue;
			}

			$fields = QualityScorer::fixable_field_types( $scored['issues'] );
			if ( $fields === array() ) {
				continue;
			}
			++$result['low_quality'];

			// Re-check the budget before enriching this product so we stop
			// on the exact product that would cross the cap, and report an
			// honest count of what was skipped.
			if ( $this->is_over_budget() ) {
				$result['capped_at_budget'] = true;
				++$result['products_skipped_at_cap'];
				continue;
			}

			foreach ( $fields as $field_type ) {
				try {
					$written = ( $this->enrich_one )( $product_id, $field_type, (int) $scored['score'] );
					if ( $written ) {
						++$result['suggestions_generated'];
					}
				} catch ( \Throwable $e ) {
					++$result['errors'];
				}
				// Stop mid-product if this field tipped us over the cap, so
				// the next product is reported as skipped rather than half
				// enriched.
				if ( $this->is_over_budget() ) {
					$result['capped_at_budget'] = true;
					break;
				}
			}
		}

		return $result;
	}

	/**
	 * Invoke the budget probe. Wrapped in a method (rather than calling the
	 * closure inline) and marked impure because token usage grows as each
	 * product is enriched, so two probes in the same scan can legitimately
	 * disagree, the whole point of re-checking before each enrich.
	 *
	 * @phpstan-impure
	 */
	private function is_over_budget(): bool {
		return ( $this->budget_probe )();
	}

	/**
	 * Build the QualityScorer input from a WooCommerce product: title, raw
	 * description (the scorer strips HTML), featured-image alt text + image
	 * count, SEO meta from the Yoast / AIOSEO post meta, and the product_tag
	 * term names.
	 *
	 * @return array{
	 *   title:string,
	 *   description:string,
	 *   featured_image_alt:string,
	 *   image_count:int,
	 *   seo_title:string,
	 *   seo_description:string,
	 *   tags:array<int,string>,
	 * }
	 */
	private function scored_input( \WC_Product $product ): array {
		$product_id = (int) $product->get_id();

		$image_id  = (int) $product->get_image_id();
		$alt       = $image_id > 0 ? (string) get_post_meta( $image_id, '_wp_attachment_image_alt', true ) : '';
		$gallery   = (array) $product->get_gallery_image_ids();
		$image_cnt = ( $image_id > 0 ? 1 : 0 ) + count( $gallery );

		$seo_title = (string) get_post_meta( $product_id, '_yoast_wpseo_title', true );
		if ( $seo_title === '' ) {
			$seo_title = (string) get_post_meta( $product_id, '_aioseo_title', true );
		}
		$seo_desc = (string) get_post_meta( $product_id, '_yoast_wpseo_metadesc', true );
		if ( $seo_desc === '' ) {
			$seo_desc = (string) get_post_meta( $product_id, '_aioseo_description', true );
		}

		$tags  = array();
		$terms = get_the_terms( $product_id, 'product_tag' );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( $term instanceof \WP_Term ) {
					$tags[] = $term->name;
				}
			}
		}
		// Fall back to product categories when there are no tags so the
		// scorer's "no real category set" check reflects the merchant's
		// actual taxonomy use, not just the tag taxonomy.
		if ( $tags === array() ) {
			$cat_terms = get_the_terms( $product_id, 'product_cat' );
			if ( is_array( $cat_terms ) ) {
				foreach ( $cat_terms as $term ) {
					if ( $term instanceof \WP_Term ) {
						$tags[] = $term->name;
					}
				}
			}
		}

		return array(
			'title'              => (string) $product->get_name(),
			'description'        => (string) $product->get_description(),
			'featured_image_alt' => $alt,
			'image_count'        => $image_cnt,
			'seo_title'          => $seo_title,
			'seo_description'    => $seo_desc,
			'tags'               => $tags,
		);
	}
}
