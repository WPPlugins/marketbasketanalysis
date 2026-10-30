<?php
/**
 * LLM catalog enrichment generator (Tier 2).
 *
 * Given a WooCommerce product id and a target field_type, this:
 *   1. Checks the 7-day cache. Hit ⇒ return cached content.
 *   2. Checks the monthly token budget. Exceeded ⇒ return null +
 *      reason="budget_exceeded".
 *   3. Builds a field-specific prompt + calls Anthropic Claude via the
 *      existing ClaudeClient (BYO key from settings).
 *   4. Validates the response. Retry once on validation failure with a
 *      tightening suffix.
 *   5. Persists the accepted suggestion to enrichment_cache + a usage
 *      event to enrichment_event for budget tracking + audit.
 *
 * Anti-fabrication validators: reject emoji, markdown leakage, banned
 * "premium quality"/"world's best"-style phrases, and over-length
 * outputs.
 *
 * Ported from packages/shopify/app/services/catalog/enricher.server.ts
 * and the prompt + budget peers in the same dir.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Enrichment;

use MarketBasketAnalysis\WooCommerce\Database\EnrichmentCacheTable;
use MarketBasketAnalysis\WooCommerce\Database\EnrichmentEventTable;
use MarketBasketAnalysis\WooCommerce\Ai\ClaudeClient;

defined( 'ABSPATH' ) || exit;

final class Enricher {

	public const FIELD_DESCRIPTION     = 'description';
	public const FIELD_ALT_TEXT        = 'alt_text';
	public const FIELD_CATEGORY        = 'category_tags';
	public const FIELD_SEO_META        = 'seo_meta';
	public const FIELD_MARKETING_BLURB = 'marketing_blurb';

	/**
	 * Post-meta key the marketing blurb writes to. WooCommerce has no
	 * native "marketing blurb" column, so the on-wedge field lands on a
	 * product custom field (post meta) an AI shopping agent / a storefront
	 * JSON-LD emitter can read. NOT underscore-prefixed, so it shows up in
	 * the product "Custom Fields" panel for the merchant to see + edit.
	 */
	public const MARKETING_BLURB_META_KEY = 'mbawoo_marketing_blurb';

	public const CACHE_TTL_SECONDS = 7 * 86400;

	public const OPT_MONTHLY_BUDGET     = 'mbawoo_reports_enrichment_monthly_tokens';
	public const DEFAULT_MONTHLY_BUDGET = 500000;

	private const DESCRIPTION_MAX_CHARS         = 600;
	private const DESCRIPTION_MIN_SENTENCES     = 2;
	private const DESCRIPTION_MAX_SENTENCES     = 5;
	private const ALT_TEXT_MAX_CHARS            = 125;
	private const CATEGORY_TAG_MIN_COUNT        = 2;
	private const CATEGORY_TAG_MAX_COUNT        = 6;
	private const SEO_TITLE_MAX_CHARS           = 60;
	private const SEO_DESCRIPTION_MAX_CHARS     = 160;
	private const MARKETING_BLURB_MIN_SENTENCES = 1;
	private const MARKETING_BLURB_MAX_SENTENCES = 2;
	private const MARKETING_BLURB_MAX_CHARS     = 280;

	/** Partner product titles surfaced to the blurb prompt. */
	private const MAX_PAIRED_PRODUCTS = 3;

	/** @var array<int,string> */
	private const BANNED_PHRASES = array(
		'premium quality',
		"world's best",
		'world class',
		'best in class',
		'unmatched',
		'unparalleled',
		'cutting-edge',
		'state of the art',
		'state-of-the-art',
	);

	/** @var \wpdb */
	private $wpdb;

	private ClaudeClient $client;

	private string $cache_table;
	private string $event_table;

	public function __construct( $wpdb, ?ClaudeClient $client = null ) {
		$this->wpdb        = $wpdb;
		$this->client      = $client ?? new ClaudeClient();
		$this->cache_table = EnrichmentCacheTable::table_name( $wpdb->prefix );
		$this->event_table = EnrichmentEventTable::table_name( $wpdb->prefix );
	}

	/**
	 * The four issue-driven field types the catalog scan + the per-product
	 * Generate form know how to produce. The marketing blurb is NOT here:
	 * it has no quality-issue trigger and is generated on demand via
	 * generate_blurb(), so it lives in appliable_field_types() but not in
	 * the generatable-from-an-issue set.
	 *
	 * @return array<int,string>
	 */
	public static function supported_field_types(): array {
		return array( self::FIELD_DESCRIPTION, self::FIELD_ALT_TEXT, self::FIELD_CATEGORY, self::FIELD_SEO_META );
	}

	/**
	 * Every field type the apply path can write back, including the on-wedge
	 * marketing blurb. Used by the admin page's filter dropdown + the before
	 * / after read so the blurb participates in review like any other field.
	 *
	 * @return array<int,string>
	 */
	public static function appliable_field_types(): array {
		return array(
			self::FIELD_DESCRIPTION,
			self::FIELD_ALT_TEXT,
			self::FIELD_CATEGORY,
			self::FIELD_SEO_META,
			self::FIELD_MARKETING_BLURB,
		);
	}

	/**
	 * Human label for a field type, for the admin UI. Centralised so the
	 * page never hand-spells a label.
	 */
	public static function field_label( string $field_type ): string {
		switch ( $field_type ) {
			case self::FIELD_DESCRIPTION:
				return __( 'Description', 'marketbasketanalysis' );
			case self::FIELD_ALT_TEXT:
				return __( 'Alt text', 'marketbasketanalysis' );
			case self::FIELD_CATEGORY:
				return __( 'Category tags', 'marketbasketanalysis' );
			case self::FIELD_SEO_META:
				return __( 'SEO meta', 'marketbasketanalysis' );
			case self::FIELD_MARKETING_BLURB:
				return __( 'Marketing blurb', 'marketbasketanalysis' );
			default:
				return $field_type;
		}
	}

	/**
	 * Top-level entry: returns the cached or freshly-generated suggestion
	 * for (product_id, field_type).
	 *
	 * @return array{
	 *   product_id:int,
	 *   field_type:string,
	 *   content:?string,
	 *   from_cache:bool,
	 *   reason?:string,
	 *   tags?:array<int,string>,
	 *   seo_title?:string,
	 *   seo_description?:string,
	 * }|\WP_Error
	 */
	public function enrich( int $product_id, string $field_type ) {
		if ( ! in_array( $field_type, self::supported_field_types(), true ) ) {
			return new \WP_Error( 'enrichment_field_type_invalid', 'Unsupported field_type: ' . $field_type );
		}
		if ( $product_id <= 0 ) {
			return new \WP_Error( 'enrichment_invalid_product', 'product_id must be positive' );
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			return new \WP_Error( 'enrichment_product_missing', 'Product not found' );
		}

		return $this->run_generation( $product_id, $field_type );
	}

	/**
	 * On-demand marketing-blurb generation for one product. The four core
	 * fields are produced by the issue-driven scan; the marketing blurb has
	 * no quality-issue trigger, so the merchant asks for it explicitly. It
	 * runs the SAME cache + budget + validate + retry path as enrich() (so
	 * the result lands in the same review queue), with the blurb prompt fed
	 * bundle context (frequently-bought-with titles) from the latest mining
	 * job so the blurb can speak to the cross-sell situation an agent cares
	 * about. Mirrors generateMarketingBlurb on the BigCommerce side.
	 *
	 * @return array{
	 *   product_id:int,
	 *   field_type:string,
	 *   content:?string,
	 *   from_cache:bool,
	 *   reason?:string,
	 * }|\WP_Error
	 */
	public function generate_blurb( int $product_id ) {
		if ( $product_id <= 0 ) {
			return new \WP_Error( 'enrichment_invalid_product', 'product_id must be positive' );
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			return new \WP_Error( 'enrichment_product_missing', 'Product not found' );
		}

		return $this->run_generation( $product_id, self::FIELD_MARKETING_BLURB );
	}

	/**
	 * Shared cache + budget + generate + validate + retry core for both the
	 * issue-driven enrich() path and the on-demand generate_blurb() path.
	 * Caches every accepted suggestion (with the supplied ranking metadata)
	 * and records a usage event for budget tracking + audit.
	 *
	 * @param int    $quality_score 0..100 rank for the queue; defaults to
	 *                              "unranked" (100) for the manual paths.
	 * @return array{
	 *   product_id:int,
	 *   field_type:string,
	 *   content:?string,
	 *   from_cache:bool,
	 *   reason?:string,
	 *   tags?:array<int,string>,
	 *   seo_title?:string,
	 *   seo_description?:string,
	 * }
	 */
	private function run_generation(
		int $product_id,
		string $field_type,
		string $source = EnrichmentCacheTable::SOURCE_MANUAL,
		int $quality_score = EnrichmentCacheTable::DEFAULT_QUALITY_SCORE
	): array {
		$cached = $this->read_cache( $product_id, $field_type );
		if ( $cached !== null ) {
			$this->record_event( $product_id, $field_type, 0, 0, true, '', 'cache_hit' );
			return $this->split_for_field( $product_id, $field_type, $cached, true );
		}

		if ( $this->is_budget_exceeded() ) {
			$this->record_event( $product_id, $field_type, 0, 0, false, '', 'budget_exceeded' );
			return array(
				'product_id' => $product_id,
				'field_type' => $field_type,
				'content'    => null,
				'from_cache' => false,
				'reason'     => 'budget_exceeded',
			);
		}

		if ( ! $this->client->is_configured() ) {
			$this->record_event( $product_id, $field_type, 0, 0, false, '', 'llm_not_configured' );
			return array(
				'product_id' => $product_id,
				'field_type' => $field_type,
				'content'    => null,
				'from_cache' => false,
				'reason'     => 'llm_not_configured',
			);
		}

		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			return array(
				'product_id' => $product_id,
				'field_type' => $field_type,
				'content'    => null,
				'from_cache' => false,
				'reason'     => 'product_not_found',
			);
		}

		$facts                           = $this->extract_facts( $product );
		[ $system_prompt, $user_prompt ] = $this->build_prompt( $field_type, $facts );

		$first = $this->call_and_validate( $system_prompt, $user_prompt, $field_type );
		$model = (string) get_option( 'mbawoo_ai_anthropic_model', 'claude-haiku-4-5' );
		$this->record_event(
			$product_id,
			$field_type,
			self::approximate_tokens( $user_prompt ),
			self::approximate_tokens( $first['raw'] ),
			false,
			$model,
			$first['ok'] ? 'ok' : 'validation_failed_1'
		);
		if ( $first['ok'] ) {
			$this->write_cache( $product_id, $field_type, $first['content'], $source, $quality_score );
			return $this->split_for_field( $product_id, $field_type, $first['content'], false );
		}

		$retry_user_prompt = $user_prompt . "\n\nYour previous reply was rejected because: " . $first['reason'] . '. Strictly follow the rules above and reply again.';
		$second            = $this->call_and_validate( $system_prompt, $retry_user_prompt, $field_type );
		$this->record_event(
			$product_id,
			$field_type,
			self::approximate_tokens( $retry_user_prompt ),
			self::approximate_tokens( $second['raw'] ),
			false,
			$model,
			$second['ok'] ? 'ok_retry' : 'validation_failed_2'
		);
		if ( $second['ok'] ) {
			$this->write_cache( $product_id, $field_type, $second['content'], $source, $quality_score );
			return $this->split_for_field( $product_id, $field_type, $second['content'], false );
		}

		return array(
			'product_id' => $product_id,
			'field_type' => $field_type,
			'content'    => null,
			'from_cache' => false,
			'reason'     => 'validation_failed_twice:' . $second['reason'],
		);
	}

	/**
	 * Generate + cache a single field for a product as part of a catalog
	 * scan. Thin wrapper over run_generation() that stamps the row with
	 * source='scan' + the product's quality score so the review queue can
	 * surface the worst listings first. Returns true when a non-null
	 * suggestion was written (cache hit or fresh), false otherwise. Used by
	 * CatalogScanner; never throws.
	 */
	public function enrich_for_scan( int $product_id, string $field_type, int $quality_score ): bool {
		if ( ! in_array( $field_type, self::supported_field_types(), true ) || $product_id <= 0 ) {
			return false;
		}
		$result = $this->run_generation(
			$product_id,
			$field_type,
			EnrichmentCacheTable::SOURCE_SCAN,
			max( 0, min( 100, $quality_score ) )
		);
		return ( $result['content'] ?? null ) !== null;
	}

	/**
	 * Apply the CACHED suggestion to the WooCommerce product. Returns true
	 * on success, WP_Error on failure. The marketing blurb writes to a
	 * product custom field (post meta); the other four write to their native
	 * WooCommerce/SEO targets.
	 *
	 * @return bool|\WP_Error
	 */
	public function apply( int $product_id, string $field_type ) {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT generated_content FROM {$this->cache_table} WHERE product_id = %d AND field_type = %s LIMIT 1",
				$product_id,
				$field_type
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return new \WP_Error( 'enrichment_no_cached', 'No cached suggestion to apply' );
		}
		return $this->apply_content( $product_id, $field_type, (string) $row['generated_content'] );
	}

	/**
	 * Apply merchant-EDITED content instead of the cached suggestion. The
	 * before/after editor on the admin page lets the merchant tweak the AI
	 * proposal before it lands on the live product; this is the write path
	 * for that edited text. The edit is NOT re-validated against the hard
	 * rules: a merchant editing their own copy is trusted the same way a
	 * merchant typing directly into the product editor is. An empty edit is
	 * rejected so a blank textarea cannot wipe a live field. Mirrors
	 * applyEnrichmentContent on the BigCommerce side.
	 *
	 * @return bool|\WP_Error
	 */
	public function apply_content( int $product_id, string $field_type, string $content ) {
		if ( ! in_array( $field_type, self::appliable_field_types(), true ) ) {
			return new \WP_Error( 'enrichment_field_type_invalid', 'Unsupported field_type: ' . $field_type );
		}
		$content = trim( $content );
		if ( $content === '' ) {
			return new \WP_Error( 'empty_content', 'Cannot apply an empty value' );
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			return new \WP_Error( 'enrichment_product_missing', 'Product not found' );
		}

		switch ( $field_type ) {
			case self::FIELD_DESCRIPTION:
				$product->set_description( $content );
				$product->save();
				break;
			case self::FIELD_ALT_TEXT:
				$image_id = (int) $product->get_image_id();
				if ( $image_id > 0 ) {
					update_post_meta( $image_id, '_wp_attachment_image_alt', $content );
				}
				break;
			case self::FIELD_CATEGORY:
				$tags = array_values( array_filter( array_map( 'trim', preg_split( '/\r?\n|,/', $content ) ?: array() ) ) );
				if ( $tags !== array() ) {
					wp_set_object_terms( $product_id, $tags, 'product_tag', false );
				}
				break;
			case self::FIELD_SEO_META:
				$title = '';
				$desc  = '';
				if ( preg_match( '/^\s*TITLE:\s*(.+)$/im', $content, $m ) ) {
					$title = trim( $m[1] );
				}
				if ( preg_match( '/^\s*DESCRIPTION:\s*(.+)$/im', $content, $m ) ) {
					$desc = trim( $m[1] );
				}
				if ( $title !== '' ) {
					update_post_meta( $product_id, '_yoast_wpseo_title', $title );
					update_post_meta( $product_id, '_aioseo_title', $title );
				}
				if ( $desc !== '' ) {
					update_post_meta( $product_id, '_yoast_wpseo_metadesc', $desc );
					update_post_meta( $product_id, '_aioseo_description', $desc );
				}
				break;
			case self::FIELD_MARKETING_BLURB:
				// The on-wedge field: an agent / bundle-context line stored on
				// a product custom field (post meta), NOT on a core listing
				// field. Idempotent: update_post_meta overwrites in place.
				update_post_meta( $product_id, self::MARKETING_BLURB_META_KEY, $content );
				break;
		}

		// Flip the cache row to applied so the suggestion leaves the review
		// queue. Scoped to (product_id, field_type); the marketing blurb may
		// not have a cache row when applied straight from an edit before a
		// generate, but the update is a harmless no-op in that case.
		$this->wpdb->update(
			$this->cache_table,
			array(
				'is_applied' => 1,
				'applied_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'product_id' => $product_id,
				'field_type' => $field_type,
			),
			array( '%d', '%s' ),
			array( '%d', '%s' )
		);
		return true;
	}

	/**
	 * Apply one pending suggestion identified by its cache_id. Looks the row
	 * up, applies the cached content to the product, and returns a structured
	 * result the bulk handler aggregates. Idempotent: an already-applied row
	 * is a no-op success (already_applied=true), an expired row is reported
	 * rather than written. The single source of truth for "apply one row by
	 * id", reused by the bulk apply-selected path.
	 *
	 * @return array{ok:bool,already_applied?:bool,error?:string,field_type?:string}
	 */
	public function apply_by_cache_id( int $cache_id ): array {
		if ( $cache_id <= 0 ) {
			return array(
				'ok'    => false,
				'error' => 'bad_id',
			);
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT product_id, field_type, generated_content, is_applied, expires_at FROM {$this->cache_table} WHERE cache_id = %d LIMIT 1",
				$cache_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return array(
				'ok'    => false,
				'error' => 'not_found',
			);
		}
		if ( (int) $row['is_applied'] === 1 ) {
			return array(
				'ok'              => true,
				'already_applied' => true,
				'field_type'      => (string) $row['field_type'],
			);
		}
		$expires = strtotime( (string) ( $row['expires_at'] ?? '' ) . ' UTC' );
		if ( $expires <= 0 || $expires <= time() ) {
			return array(
				'ok'         => false,
				'error'      => 'expired',
				'field_type' => (string) $row['field_type'],
			);
		}

		$result = $this->apply_content(
			(int) $row['product_id'],
			(string) $row['field_type'],
			(string) $row['generated_content']
		);
		if ( is_wp_error( $result ) ) {
			return array(
				'ok'         => false,
				'error'      => (string) $result->get_error_code(),
				'field_type' => (string) $row['field_type'],
			);
		}
		return array(
			'ok'              => true,
			'already_applied' => false,
			'field_type'      => (string) $row['field_type'],
		);
	}

	/** Mark a pending suggestion skipped (applied flag set so it leaves the queue). */
	public function skip_by_cache_id( int $cache_id ): bool {
		if ( $cache_id <= 0 ) {
			return false;
		}
		$updated = $this->wpdb->update(
			$this->cache_table,
			array(
				'is_applied' => 1,
				'applied_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'cache_id' => $cache_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		return $updated !== false && (int) $updated > 0;
	}

	/**
	 * Read the live "before" value of a single field for the side-by-side
	 * preview. Read-only: never writes. Returns null when it cannot be read
	 * (deleted product) so the preview degrades to "current value
	 * unavailable" rather than failing the page. Mirrors readCurrentField on
	 * the BigCommerce side.
	 */
	public function read_current_field( int $product_id, string $field_type ): ?string {
		if ( ! in_array( $field_type, self::appliable_field_types(), true ) || $product_id <= 0 ) {
			return null;
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			return null;
		}

		switch ( $field_type ) {
			case self::FIELD_DESCRIPTION:
				return (string) $product->get_description();
			case self::FIELD_ALT_TEXT:
				$image_id = (int) $product->get_image_id();
				if ( $image_id <= 0 ) {
					return '';
				}
				return (string) get_post_meta( $image_id, '_wp_attachment_image_alt', true );
			case self::FIELD_CATEGORY:
				$terms = get_the_terms( $product_id, 'product_tag' );
				if ( ! is_array( $terms ) ) {
					return '';
				}
				$names = array();
				foreach ( $terms as $term ) {
					if ( $term instanceof \WP_Term ) {
						$names[] = $term->name;
					}
				}
				return implode( ', ', $names );
			case self::FIELD_SEO_META:
				$title = (string) get_post_meta( $product_id, '_yoast_wpseo_title', true );
				if ( $title === '' ) {
					$title = (string) get_post_meta( $product_id, '_aioseo_title', true );
				}
				$desc = (string) get_post_meta( $product_id, '_yoast_wpseo_metadesc', true );
				if ( $desc === '' ) {
					$desc = (string) get_post_meta( $product_id, '_aioseo_description', true );
				}
				if ( $title === '' && $desc === '' ) {
					return '';
				}
				return 'TITLE: ' . $title . "\nDESCRIPTION: " . $desc;
			case self::FIELD_MARKETING_BLURB:
				return (string) get_post_meta( $product_id, self::MARKETING_BLURB_META_KEY, true );
			default:
				return null;
		}
	}

	/**
	 * Monthly token budget enforcer. Sums tokens_in + tokens_out for the
	 * calendar month. Marked impure because token usage grows as suggestions
	 * are generated, so two calls in the same scope can legitimately return
	 * different values (the scan loop re-checks after each enrich).
	 *
	 * @phpstan-impure
	 */
	public function is_budget_exceeded(): bool {
		$cap = (int) get_option( self::OPT_MONTHLY_BUDGET, self::DEFAULT_MONTHLY_BUDGET );
		if ( $cap <= 0 ) {
			return false;
		}
		$start = gmdate( 'Y-m-01 00:00:00' );
		$sum   = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COALESCE(SUM(tokens_in + tokens_out), 0) FROM {$this->event_table} WHERE generated_at >= %s",
				$start
			)
		);
		return $sum >= $cap;
	}

	public function tokens_this_month(): int {
		$start = gmdate( 'Y-m-01 00:00:00' );
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COALESCE(SUM(tokens_in + tokens_out), 0) FROM {$this->event_table} WHERE generated_at >= %s",
				$start
			)
		);
	}

	/** @return array<int,array<string,mixed>> */
	public function recent_cache_rows( int $limit = 50 ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->cache_table} ORDER BY generated_at DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Pending (un-applied, unexpired) suggestions for the review queue,
	 * ranked worst-listing-first (lowest quality_score) so the merchant
	 * triages the thinnest products before the marginal ones. Optional
	 * field-type filter mirrors the BC listPendingForStore filter.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function pending_for_queue( ?string $field_type = null, int $limit = 50 ): array {
		$now = gmdate( 'Y-m-d H:i:s' );
		if ( $field_type !== null && $field_type !== '' ) {
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT * FROM {$this->cache_table}
					 WHERE is_applied = 0 AND expires_at > %s AND field_type = %s
					 ORDER BY quality_score ASC, generated_at DESC
					 LIMIT %d",
					$now,
					$field_type,
					$limit
				),
				ARRAY_A
			);
		} else {
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT * FROM {$this->cache_table}
					 WHERE is_applied = 0 AND expires_at > %s
					 ORDER BY quality_score ASC, generated_at DESC
					 LIMIT %d",
					$now,
					$limit
				),
				ARRAY_A
			);
		}
		return is_array( $rows ) ? $rows : array();
	}

	/** Month-to-date token usage broken down per field type. @return array<string,int> */
	public function tokens_by_field_this_month(): array {
		$start = gmdate( 'Y-m-01 00:00:00' );
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT field_type, COALESCE(SUM(tokens_in + tokens_out), 0) AS tokens
				 FROM {$this->event_table}
				 WHERE generated_at >= %s
				 GROUP BY field_type
				 ORDER BY tokens DESC",
				$start
			),
			ARRAY_A
		);
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['field_type'] ] = (int) $row['tokens'];
		}
		return $out;
	}

	// ---- internal ----

	private function read_cache( int $product_id, string $field_type ): ?string {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT generated_content, expires_at FROM {$this->cache_table} WHERE product_id = %d AND field_type = %s LIMIT 1",
				$product_id,
				$field_type
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		$expires = strtotime( (string) ( $row['expires_at'] ?? '' ) . ' UTC' );
		if ( $expires <= 0 || $expires <= time() ) {
			return null;
		}
		return (string) $row['generated_content'];
	}

	private function write_cache(
		int $product_id,
		string $field_type,
		string $content,
		string $source = EnrichmentCacheTable::SOURCE_MANUAL,
		int $quality_score = EnrichmentCacheTable::DEFAULT_QUALITY_SCORE
	): void {
		$now     = gmdate( 'Y-m-d H:i:s' );
		$expires = gmdate( 'Y-m-d H:i:s', time() + self::CACHE_TTL_SECONDS );
		$source  = $source === EnrichmentCacheTable::SOURCE_SCAN
			? EnrichmentCacheTable::SOURCE_SCAN
			: EnrichmentCacheTable::SOURCE_MANUAL;
		$score   = max( 0, min( 100, $quality_score ) );

		$existing = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT cache_id FROM {$this->cache_table} WHERE product_id = %d AND field_type = %s LIMIT 1",
				$product_id,
				$field_type
			)
		);
		if ( $existing > 0 ) {
			$this->wpdb->update(
				$this->cache_table,
				array(
					'generated_content' => $content,
					'quality_score'     => $score,
					'source'            => $source,
					'generated_at'      => $now,
					'expires_at'        => $expires,
				),
				array( 'cache_id' => $existing ),
				array( '%s', '%d', '%s', '%s', '%s' ),
				array( '%d' )
			);
			return;
		}
		$this->wpdb->insert(
			$this->cache_table,
			array(
				'product_id'        => $product_id,
				'field_type'        => $field_type,
				'generated_content' => $content,
				'is_applied'        => 0,
				'quality_score'     => $score,
				'source'            => $source,
				'generated_at'      => $now,
				'expires_at'        => $expires,
			),
			array( '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);
	}

	private function record_event(
		int $product_id,
		string $field_type,
		int $tokens_in,
		int $tokens_out,
		bool $from_cache,
		string $model,
		string $outcome
	): void {
		$this->wpdb->insert(
			$this->event_table,
			array(
				'product_id'   => $product_id,
				'field_type'   => $field_type,
				'tokens_in'    => $tokens_in,
				'tokens_out'   => $tokens_out,
				'from_cache'   => $from_cache ? 1 : 0,
				'model'        => $model,
				'outcome'      => $outcome,
				'generated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%d', '%d', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * @param \WC_Product|\WC_Product_Variation $product
	 * @return array<string,mixed>
	 */
	private function extract_facts( $product ): array {
		$cats    = array();
		$cat_ids = (array) $product->get_category_ids();
		foreach ( $cat_ids as $cid ) {
			$term = get_term( (int) $cid, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$cats[] = (string) $term->name;
			}
		}
		$facts = array(
			'title'        => (string) $product->get_name(),
			'sku'          => (string) $product->get_sku(),
			'short_desc'   => (string) $product->get_short_description(),
			'description'  => (string) $product->get_description(),
			'price'        => (string) $product->get_price(),
			'categories'   => $cats,
			'product_type' => (string) $product->get_type(),
		);

		// The marketing blurb is the one field that speaks to the cross-sell
		// situation, so feed it the frequently-bought-with titles the mining
		// pipeline already computed. Resolved best-effort; an empty list lets
		// the blurb degrade to a standalone product blurb.
		$paired = $this->resolve_paired_titles( (int) $product->get_id() );
		if ( $paired !== array() ) {
			$facts['paired_with'] = $paired;
		}

		return $facts;
	}

	/**
	 * Resolve the "frequently bought with" product titles for a product from
	 * the latest completed mining job, for the marketing-blurb prompt. Reads
	 * the same rules index the storefront recommendation lookup uses (single
	 * antecedent = this product, ranked by lift), then resolves the
	 * consequent product titles. Best-effort + pure-read: any miss (no job
	 * yet, no rules, no titles) returns an empty list. Mirrors
	 * resolveBundleContext on the BigCommerce side.
	 *
	 * @return array<int,string>
	 */
	private function resolve_paired_titles( int $product_id ): array {
		if ( $product_id <= 0 ) {
			return array();
		}
		$jobs_table  = $this->wpdb->prefix . 'mbawoo_jobs';
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';

		$job_id = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT job_id FROM {$jobs_table} WHERE status = %s ORDER BY finished_at DESC LIMIT 1",
				'done'
			)
		);
		if ( $job_id <= 0 ) {
			return array();
		}

		$consequent_ids = $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT consequent_id FROM {$rules_table}
				 WHERE job_id = %d AND antecedent_single_id = %d
				 ORDER BY lift DESC, confidence DESC
				 LIMIT %d",
				$job_id,
				$product_id,
				self::MAX_PAIRED_PRODUCTS * 2
			)
		);
		if ( ! is_array( $consequent_ids ) || $consequent_ids === array() ) {
			return array();
		}

		$titles = array();
		$seen   = array();
		foreach ( $consequent_ids as $cid ) {
			$cid = (int) $cid;
			if ( $cid <= 0 || isset( $seen[ $cid ] ) ) {
				continue;
			}
			$seen[ $cid ] = true;
			$partner      = function_exists( 'wc_get_product' ) ? wc_get_product( $cid ) : null;
			if ( $partner ) {
				$name = trim( (string) $partner->get_name() );
				if ( $name !== '' ) {
					$titles[] = $name;
				}
			}
			if ( count( $titles ) >= self::MAX_PAIRED_PRODUCTS ) {
				break;
			}
		}
		return $titles;
	}

	/**
	 * @param array<string,mixed> $facts
	 * @return array{0:string,1:string} [system, user]
	 */
	private function build_prompt( string $field_type, array $facts ): array {
		$facts_json = (string) wp_json_encode( $facts );
		switch ( $field_type ) {
			case self::FIELD_DESCRIPTION:
				$system = "You are a careful e-commerce copywriter. Write factual, concrete product descriptions strictly grounded in the supplied facts. Hard rules: no markdown, no emojis, no banned phrases like 'premium quality' or 'world-class', no fabricated specs, "
					. self::DESCRIPTION_MIN_SENTENCES . ' to ' . self::DESCRIPTION_MAX_SENTENCES . ' sentences, '
					. self::DESCRIPTION_MAX_CHARS . ' characters max. Reply with the description only — no preamble.';
				$user   = "Write a product description for the following item. Facts (JSON):\n" . $facts_json;
				return array( $system, $user );
			case self::FIELD_ALT_TEXT:
				$system = 'You write product image alt text for screen readers. Hard rules: one sentence, '
					. self::ALT_TEXT_MAX_CHARS . " characters max, no markdown, no emoji, no banned phrases, do NOT begin with 'image of', 'picture of' or 'photo of'. Reply with the alt text only.";
				$user   = "Write alt text for the product image. Facts (JSON):\n" . $facts_json;
				return array( $system, $user );
			case self::FIELD_CATEGORY:
				$system = 'You assign concise product category tags. Hard rules: ' . self::CATEGORY_TAG_MIN_COUNT
					. '–' . self::CATEGORY_TAG_MAX_COUNT . ' tags, one per line, lowercase, no markdown, no emojis, no banned phrases. Reply with the tags only — one per line.';
				$user   = "Assign category tags for the product. Facts (JSON):\n" . $facts_json;
				return array( $system, $user );
			case self::FIELD_SEO_META:
				$system = "You write product SEO meta. Reply with EXACTLY two lines in this format:\nTITLE: <up to "
					. self::SEO_TITLE_MAX_CHARS . " chars>\nDESCRIPTION: <up to " . self::SEO_DESCRIPTION_MAX_CHARS
					. " chars>\nHard rules: no markdown, no emoji, no banned phrases, do not fabricate specs.";
				$user   = "Write SEO meta for the product. Facts (JSON):\n" . $facts_json;
				return array( $system, $user );
			case self::FIELD_MARKETING_BLURB:
				// The on-wedge field. A short, factual blurb an AI shopping
				// agent can quote when it explains why this product fits a
				// basket. The facts JSON carries a `paired_with` list (the
				// frequently-bought-with titles) when the mining pipeline has
				// data, so the blurb can name the cross-sell situation rather
				// than a generic standalone pitch.
				$system = 'You write a short marketing blurb an AI shopping agent can quote to explain why a product fits a shopper\'s basket. Hard rules: '
					. self::MARKETING_BLURB_MIN_SENTENCES . ' to ' . self::MARKETING_BLURB_MAX_SENTENCES . ' sentences, '
					. self::MARKETING_BLURB_MAX_CHARS . ' characters max. State plainly what the product is and the single situation it fits best. When the facts list paired products, name what it completes or pairs with; do NOT invent a pairing that is not supplied. No markdown, no emojis, no banned phrases, no fabricated specs. Reply with the blurb only — no preamble.';
				$user   = "Write a marketing blurb for the product. Facts (JSON):\n" . $facts_json;
				return array( $system, $user );
		}
		return array( '', '' );
	}

	/**
	 * @return array{ok:bool,content:string,raw:string,reason:string}
	 */
	private function call_and_validate( string $system_prompt, string $user_prompt, string $field_type ): array {
		try {
			$raw = $this->client->send_prompt( $user_prompt, $system_prompt );
		} catch ( \Throwable $e ) {
			return array(
				'ok'      => false,
				'content' => '',
				'raw'     => '',
				'reason'  => 'send_prompt_failed:' . $e->getMessage(),
			);
		}
		$validated = $this->validate( $raw, $field_type );
		return array(
			'ok'      => $validated['ok'],
			'content' => $validated['content'],
			'raw'     => $raw,
			'reason'  => $validated['reason'],
		);
	}

	/**
	 * @return array{ok:bool,content:string,reason:string}
	 */
	public function validate( string $raw, string $field_type ): array {
		$content = trim( $raw );
		if ( $content === '' ) {
			return array(
				'ok'      => false,
				'content' => '',
				'reason'  => 'empty',
			);
		}
		// Strip wrapping quotes.
		if ( ( $content[0] === '"' && substr( $content, -1 ) === '"' ) || ( $content[0] === "'" && substr( $content, -1 ) === "'" ) ) {
			$content = trim( substr( $content, 1, -1 ) );
		}
		// Markdown leakage.
		if ( preg_match( '/^\s*(?:[#*\-_>`]|```)/m', $content ) ) {
			return array(
				'ok'      => false,
				'content' => '',
				'reason'  => 'contains_markdown',
			);
		}
		// Emoji (basic non-ASCII pictographs).
		if ( preg_match( '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $content ) ) {
			return array(
				'ok'      => false,
				'content' => '',
				'reason'  => 'contains_emoji',
			);
		}
		$lower = strtolower( $content );
		foreach ( self::BANNED_PHRASES as $phrase ) {
			if ( strpos( $lower, $phrase ) !== false ) {
				return array(
					'ok'      => false,
					'content' => '',
					'reason'  => 'banned_phrase:' . $phrase,
				);
			}
		}

		switch ( $field_type ) {
			case self::FIELD_DESCRIPTION:
				if ( mb_strlen( $content ) > self::DESCRIPTION_MAX_CHARS ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'description_too_long',
					);
				}
				$sentences = self::split_sentences( $content );
				if ( count( $sentences ) < self::DESCRIPTION_MIN_SENTENCES ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'too_few_sentences',
					);
				}
				if ( count( $sentences ) > self::DESCRIPTION_MAX_SENTENCES ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'too_many_sentences',
					);
				}
				return array(
					'ok'      => true,
					'content' => $content,
					'reason'  => '',
				);
			case self::FIELD_ALT_TEXT:
				$trimmed = preg_replace( '/\.$/', '', $content );
				if ( mb_strlen( (string) $trimmed ) > self::ALT_TEXT_MAX_CHARS ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'alt_too_long',
					);
				}
				$low = strtolower( (string) $trimmed );
				if ( strpos( $low, 'image of' ) === 0 || strpos( $low, 'picture of' ) === 0 || strpos( $low, 'photo of' ) === 0 ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'alt_starts_with_image_of',
					);
				}
				if ( preg_match( '/[.!?]\s+\S/', (string) $trimmed ) ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'alt_multiple_sentences',
					);
				}
				return array(
					'ok'      => true,
					'content' => (string) $trimmed,
					'reason'  => '',
				);
			case self::FIELD_CATEGORY:
				$lines = preg_split( '/\r?\n/', $content );
				$lines = is_array( $lines ) ? array_map(
					static function ( $l ) {
						return trim( (string) preg_replace( '/^[-*\d.\s]+/', '', (string) $l ) );
					},
					$lines
				) : array();
				$lines = array_values( array_filter( $lines, static fn( $l ) => $l !== '' ) );
				if ( count( $lines ) < self::CATEGORY_TAG_MIN_COUNT ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'too_few_tags',
					);
				}
				if ( count( $lines ) > self::CATEGORY_TAG_MAX_COUNT ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'too_many_tags',
					);
				}
				return array(
					'ok'      => true,
					'content' => implode( "\n", $lines ),
					'reason'  => '',
				);
			case self::FIELD_SEO_META:
				$title = '';
				$desc  = '';
				if ( preg_match( '/^\s*TITLE:\s*(.+)$/im', $content, $m ) ) {
					$title = trim( $m[1], " \t\n\r\"'" );
				}
				if ( preg_match( '/^\s*DESCRIPTION:\s*(.+)$/im', $content, $m ) ) {
					$desc = trim( $m[1], " \t\n\r\"'" );
				}
				if ( $title === '' || $desc === '' ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'seo_missing_blocks',
					);
				}
				if ( mb_strlen( $title ) > self::SEO_TITLE_MAX_CHARS ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'seo_title_too_long',
					);
				}
				if ( mb_strlen( $desc ) > self::SEO_DESCRIPTION_MAX_CHARS ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'seo_description_too_long',
					);
				}
				return array(
					'ok'      => true,
					'content' => 'TITLE: ' . $title . "\nDESCRIPTION: " . $desc,
					'reason'  => '',
				);
			case self::FIELD_MARKETING_BLURB:
				if ( mb_strlen( $content ) > self::MARKETING_BLURB_MAX_CHARS ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'blurb_too_long',
					);
				}
				$sentences = self::split_sentences( $content );
				if ( count( $sentences ) < self::MARKETING_BLURB_MIN_SENTENCES ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'blurb_too_few_sentences',
					);
				}
				if ( count( $sentences ) > self::MARKETING_BLURB_MAX_SENTENCES ) {
					return array(
						'ok'      => false,
						'content' => '',
						'reason'  => 'blurb_too_many_sentences',
					);
				}
				return array(
					'ok'      => true,
					'content' => $content,
					'reason'  => '',
				);
		}
		return array(
			'ok'      => false,
			'content' => '',
			'reason'  => 'unknown_field',
		);
	}

	/** @return array<int,string> */
	private static function split_sentences( string $s ): array {
		$parts = preg_split( '/(?<=[.!?])\s+/', $s );
		if ( ! is_array( $parts ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', $parts ), static fn( $p ) => $p !== '' ) );
	}

	/**
	 * @param array<int,array<string,mixed>>|array<string,mixed> $facts
	 */
	private function split_for_field( int $product_id, string $field_type, string $content, bool $from_cache ): array {
		$base = array(
			'product_id' => $product_id,
			'field_type' => $field_type,
			'content'    => $content,
			'from_cache' => $from_cache,
		);
		if ( $field_type === self::FIELD_CATEGORY ) {
			$tags         = array_values(
				array_filter(
					array_map(
						static fn( $l ) => trim( (string) $l ),
						preg_split( '/\r?\n/', $content ) ?: array()
					),
					static fn( $l ) => $l !== ''
				)
			);
			$base['tags'] = $tags;
		} elseif ( $field_type === self::FIELD_SEO_META ) {
			if ( preg_match( '/^\s*TITLE:\s*(.+)$/im', $content, $m ) ) {
				$base['seo_title'] = trim( $m[1] );
			}
			if ( preg_match( '/^\s*DESCRIPTION:\s*(.+)$/im', $content, $m ) ) {
				$base['seo_description'] = trim( $m[1] );
			}
		}
		return $base;
	}

	/** Cheap token approximation: 1 token per ~4 characters. */
	public static function approximate_tokens( string $s ): int {
		$len = strlen( $s );
		if ( $len === 0 ) {
			return 0;
		}
		return (int) ceil( $len / 4 );
	}
}
