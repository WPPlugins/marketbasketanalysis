<?php
/**
 * Catalog quality scorer (Tier 2 LLM catalog enrichment).
 *
 * WooCommerce port of
 * packages/bigcommerce/app/services/enrichment/qualityScorer.server.ts
 * (itself a port of the Shopify scorer). Platform-side differences:
 *   - the scored-product shape maps to a WooCommerce product
 *     (description, image alt text, product_tag terms, SEO meta from the
 *     Yoast / AIOSEO post meta) rather than BC's /v3/catalog/products row.
 *   - the issue weights + thresholds match the BigCommerce + Shopify
 *     scorers verbatim, so all three platforms rank the same listing the
 *     same way.
 *
 * Pure / deterministic: no DB, no LLM, no I/O. The scan path runs this on
 * every fetched product to decide which listings are worth spending an
 * LLM token on; spending a token per product just to triage would waste
 * the budget and miss the budget gate.
 *
 * Despite the name "scorer", the scanner only consumes the issue list (it
 * routes each issue to a field type via field_type_for_issue). The 0..100
 * score is surfaced so the scan can prefer the lowest-quality listings
 * first when the token budget is tight, and is persisted on the cache row
 * (quality_score) so the review queue sorts the worst listings to the top.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Enrichment;

defined( 'ABSPATH' ) || exit;

final class QualityScorer {

	public const ISSUE_THIN_DESCRIPTION   = 'thin_description';
	public const ISSUE_VENDOR_BOILERPLATE = 'vendor_boilerplate';
	public const ISSUE_MISSING_ALT_TEXT   = 'missing_alt_text';
	public const ISSUE_DEFAULT_SEO_META   = 'default_seo_meta';
	public const ISSUE_MISSING_CATEGORY   = 'missing_category';
	public const ISSUE_LOW_IMAGE_COUNT    = 'low_image_count';

	/**
	 * Per-issue weights. Sum across all six issues is 100 (a maximally bad
	 * listing scores 0). Mirrors the BigCommerce + Shopify weights verbatim.
	 *
	 * @var array<string,int>
	 */
	private const ISSUE_WEIGHTS = array(
		self::ISSUE_THIN_DESCRIPTION   => 25,
		self::ISSUE_VENDOR_BOILERPLATE => 20,
		self::ISSUE_MISSING_ALT_TEXT   => 15,
		self::ISSUE_DEFAULT_SEO_META   => 15,
		self::ISSUE_MISSING_CATEGORY   => 15,
		self::ISSUE_LOW_IMAGE_COUNT    => 10,
	);

	/** Minimum plain-text description length below which we flag thin. */
	private const THIN_DESCRIPTION_MIN_CHARS = 50;

	/** Image count at or below which we flag "low_image_count". */
	private const LOW_IMAGE_COUNT_THRESHOLD = 1;

	/**
	 * Vendor-boilerplate token list. The most common dropshipping /
	 * AliExpress / import strings that appear verbatim across thousands of
	 * stores. Case-insensitive substring match on the plain-text
	 * description. Mirrors the BigCommerce list.
	 *
	 * @var array<int,string>
	 */
	private const VENDOR_BOILERPLATE_PHRASES = array(
		'thank you for shopping with us',
		'free worldwide shipping',
		'limited stock available',
		'100% brand new and high quality',
		'please allow',
		'due to the difference between different monitors',
		'we ship worldwide',
		'100% satisfaction guaranteed',
		'as the picture shows',
		'made of high-quality material',
	);

	/**
	 * Category names that count as "no real category set". Case-insensitive.
	 *
	 * @var array<int,string>
	 */
	private const PLACEHOLDER_CATEGORY_TAGS = array(
		'uncategorized',
		'uncategorised',
		'other',
		'misc',
		'miscellaneous',
	);

	/**
	 * Field type each issue routes to. The scanner uses this to decide which
	 * enricher field to generate. low_image_count has no LLM-fixable field
	 * (the merchant must upload an image), so it maps to '' and is filtered
	 * out before enrichment. Mirrors fieldTypeForIssue on the BC enricher.
	 *
	 * @var array<string,string>
	 */
	private const ISSUE_FIELD_MAP = array(
		self::ISSUE_THIN_DESCRIPTION   => Enricher::FIELD_DESCRIPTION,
		self::ISSUE_VENDOR_BOILERPLATE => Enricher::FIELD_DESCRIPTION,
		self::ISSUE_MISSING_ALT_TEXT   => Enricher::FIELD_ALT_TEXT,
		self::ISSUE_DEFAULT_SEO_META   => Enricher::FIELD_SEO_META,
		self::ISSUE_MISSING_CATEGORY   => Enricher::FIELD_CATEGORY,
		self::ISSUE_LOW_IMAGE_COUNT    => '',
	);

	/**
	 * Score a product. Pure: the input is a normalised fact array the
	 * scanner builds from the WC_Product, so this class never touches the
	 * product object or the DB.
	 *
	 * @param array{
	 *   title:string,
	 *   description?:string,
	 *   featured_image_alt?:string,
	 *   image_count?:int,
	 *   seo_title?:string,
	 *   seo_description?:string,
	 *   tags?:array<int,string>,
	 * } $product
	 * @return array{score:int,issues:array<int,array{type:string,weight:int,reason:string,field_type:string}>}
	 */
	public function score( array $product ): array {
		$issues = array();

		$plain_description = trim( self::strip_html( (string) ( $product['description'] ?? '' ) ) );

		// 1) Thin description.
		if ( mb_strlen( $plain_description ) < self::THIN_DESCRIPTION_MIN_CHARS ) {
			$issues[] = $this->issue(
				self::ISSUE_THIN_DESCRIPTION,
				sprintf(
					/* translators: 1: current char count, 2: minimum char count */
					__( 'Description is %1$d chars (min %2$d).', 'marketbasketanalysis' ),
					mb_strlen( $plain_description ),
					self::THIN_DESCRIPTION_MIN_CHARS
				)
			);
		} else {
			// Only check boilerplate on a description with enough content to
			// be real; a short boilerplate string already trips thin and we
			// do not double-count.
			$matched = $this->match_vendor_boilerplate( $plain_description );
			if ( $matched !== null ) {
				$issues[] = $this->issue(
					self::ISSUE_VENDOR_BOILERPLATE,
					sprintf(
						/* translators: %s: matched boilerplate phrase */
						__( 'Description contains generic boilerplate "%s".', 'marketbasketanalysis' ),
						$matched
					)
				);
			}
		}

		// 2) Missing alt text on the featured image. Only flag when the
		// product has at least one image; a product with zero images gets
		// dinged by low_image_count and the merchant should upload an image
		// before we worry about alt text.
		$image_count = (int) ( $product['image_count'] ?? 0 );
		$alt_text    = trim( (string) ( $product['featured_image_alt'] ?? '' ) );
		if ( $image_count > 0 && $alt_text === '' ) {
			$issues[] = $this->issue(
				self::ISSUE_MISSING_ALT_TEXT,
				__( 'Featured image has no alt text.', 'marketbasketanalysis' )
			);
		}

		// 3) SEO meta title empty or identical to the product title (the
		// default when the merchant never customised the meta block).
		$seo_title = trim( (string) ( $product['seo_title'] ?? '' ) );
		$title     = trim( (string) $product['title'] );
		if ( $seo_title === '' || strtolower( $seo_title ) === strtolower( $title ) ) {
			$issues[] = $this->issue(
				self::ISSUE_DEFAULT_SEO_META,
				$seo_title === ''
					? __( 'SEO meta title is empty.', 'marketbasketanalysis' )
					: __( 'SEO meta title is identical to the product title.', 'marketbasketanalysis' )
			);
		}

		// 4) Category tags empty or placeholder-only.
		$tags = array();
		foreach ( (array) ( $product['tags'] ?? array() ) as $tag ) {
			$tag = trim( (string) $tag );
			if ( $tag !== '' ) {
				$tags[] = $tag;
			}
		}
		$has_placeholder_only = $tags !== array();
		foreach ( $tags as $tag ) {
			if ( ! in_array( strtolower( $tag ), self::PLACEHOLDER_CATEGORY_TAGS, true ) ) {
				$has_placeholder_only = false;
				break;
			}
		}
		if ( $tags === array() || $has_placeholder_only ) {
			$issues[] = $this->issue(
				self::ISSUE_MISSING_CATEGORY,
				$tags === array()
					? __( 'Product has no category tags.', 'marketbasketanalysis' )
					: __( 'Product only has placeholder categories (Uncategorized, Other).', 'marketbasketanalysis' )
			);
		}

		// 5) Low image count.
		if ( $image_count <= self::LOW_IMAGE_COUNT_THRESHOLD ) {
			$issues[] = $this->issue(
				self::ISSUE_LOW_IMAGE_COUNT,
				$image_count === 0
					? __( 'Product has no images.', 'marketbasketanalysis' )
					: __( 'Product has only one image.', 'marketbasketanalysis' )
			);
		}

		// Sort by weight descending; stable for ties so behaviour pins.
		usort(
			$issues,
			static fn( array $a, array $b ): int => $b['weight'] <=> $a['weight']
		);

		$deduction = 0;
		foreach ( $issues as $issue ) {
			$deduction += $issue['weight'];
		}
		$score = max( 0, 100 - $deduction );

		return array(
			'score'  => $score,
			'issues' => $issues,
		);
	}

	/**
	 * The LLM-fixable field types implied by an issue list, de-duplicated
	 * and in a stable order. low_image_count contributes no field (its
	 * map entry is ''), so it is dropped here. The scanner enriches one
	 * suggestion per returned field type.
	 *
	 * @param array<int,array{type:string,weight:int,reason:string,field_type:string}> $issues
	 * @return array<int,string>
	 */
	public static function fixable_field_types( array $issues ): array {
		$out  = array();
		$seen = array();
		foreach ( $issues as $issue ) {
			$field = (string) $issue['field_type'];
			if ( $field === '' || isset( $seen[ $field ] ) ) {
				continue;
			}
			$seen[ $field ] = true;
			$out[]          = $field;
		}
		return $out;
	}

	/**
	 * Returns the matched boilerplate phrase, or null when none of the
	 * configured phrases appear. Substring match, case-insensitive.
	 */
	private function match_vendor_boilerplate( string $text ): ?string {
		$lower = strtolower( $text );
		foreach ( self::VENDOR_BOILERPLATE_PHRASES as $phrase ) {
			if ( strpos( $lower, $phrase ) !== false ) {
				return $phrase;
			}
		}
		return null;
	}

	/**
	 * @return array{type:string,weight:int,reason:string,field_type:string}
	 */
	private function issue( string $type, string $reason ): array {
		return array(
			'type'       => $type,
			'weight'     => self::ISSUE_WEIGHTS[ $type ] ?? 0,
			'reason'     => $reason,
			'field_type' => self::ISSUE_FIELD_MAP[ $type ] ?? '',
		);
	}

	/**
	 * Cheap HTML strip. Replaces tags with a single space so adjacent inline
	 * tags do not smash words together, then collapses whitespace. Not a
	 * sanitizer: the output is only used for length + substring checks,
	 * never rendered. Mirrors the BC scorer's stripHtml.
	 */
	public static function strip_html( string $input ): string {
		if ( $input === '' ) {
			return '';
		}
		$out = (string) preg_replace( '/<[^>]*>/', ' ', $input );
		$out = wp_specialchars_decode( $out, ENT_QUOTES );
		$out = (string) preg_replace( '/\s+/', ' ', $out );
		return trim( $out );
	}
}
