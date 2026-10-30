<?php
/**
 * Shared product-iteration helper for the three feed builders (GMC,
 * Meta Catalog, TikTok Shop). All three feeds answer the same
 * underlying question (give me every published product plus its top
 * substitutes and top accessories from the latest mining job), they
 * just serialize the answer differently. Keeping the iteration logic
 * in one place means a product-data fix lands on all three feeds.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Feed;

use MarketBasketAnalysis\WooCommerce\Repository\SubstitutionRepository;

defined( 'ABSPATH' ) || exit;

final class FeedItemBuilder {

	/**
	 * Top-K limit per surface. GMC documents Substitutes / Compatible
	 * accessories as ranked supplementary blocks; 3 each keeps the row
	 * within the validator's "supplementary data" budget. Meta and
	 * TikTok use the same K to keep the CSV column widths sane.
	 */
	public const TOP_K = 3;

	/**
	 * Cap on how many products we walk per feed render. GMC's
	 * documented soft cap is 10k items per feed file; the other two
	 * platforms allow more but their schedulers throttle fetches that
	 * take too long. Matching GMC's number keeps the feed render
	 * bounded across all three platforms.
	 */
	public const MAX_ITEMS = 10000;

	public function __construct(
		private readonly \wpdb $wpdb
	) {}

	/**
	 * Pick the id of the most recent completed mining job, or 0 if
	 * none exists. Feed builders short-circuit to an empty payload
	 * when this returns 0 so initial-install merchants get a
	 * well-formed feed instead of an HTTP error.
	 */
	public function latest_done_job_id(): int {
		$table = $this->wpdb->prefix . 'mbawoo_jobs';
		$id    = $this->wpdb->get_var(
			"SELECT job_id FROM {$table} WHERE status = 'done' ORDER BY finished_at DESC LIMIT 1"
		);
		return $id === null ? 0 : (int) $id;
	}

	/**
	 * Build the canonical feed-item array used by every renderer.
	 * Each entry is a plain associative array (no value object) so
	 * the renderers can pull only the keys they emit without an
	 * intermediate adapter layer.
	 *
	 * @return array<int, array{
	 *   product_id:int,
	 *   sku:string,
	 *   title:string,
	 *   description:string,
	 *   link:string,
	 *   image_link:string,
	 *   additional_image_links:string[],
	 *   availability:string,
	 *   price_amount:string,
	 *   currency:string,
	 *   brand:string,
	 *   condition:string,
	 *   product_type:string,
	 *   substitutes:array<int, array{id:string, title:string, score:float}>,
	 *   accessories:array<int, array{id:string, title:string, confidence:float}>
	 * }>
	 */
	public function build_items( int $job_id ): array {
		if ( $job_id <= 0 ) {
			return array();
		}
		if ( ! function_exists( 'wc_get_products' ) || ! function_exists( 'wc_get_product' ) ) {
			return array();
		}

		// Pull only published, visible products. WC has hundreds of
		// edge cases (drafts, hidden, password-protected) we don't
		// want polluting a public feed.
		$product_ids = wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => self::MAX_ITEMS,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'return'  => 'ids',
			)
		);
		if ( ! is_array( $product_ids ) || $product_ids === array() ) {
			return array();
		}

		$product_ids = array_map( 'intval', $product_ids );

		$substitutions   = new SubstitutionRepository( $this->wpdb );
		$accessories_map = $this->accessories_by_product( $job_id );

		// Batch the substitute lookup: one query for ALL products
		// instead of one per product inside build_one() (was an N+1 on
		// the substitutions table). Keyed by source product_id; rows
		// match what TOP_K individual top_for_product() calls returned.
		$substitutes_map = $substitutions->top_for_products( $job_id, $product_ids, self::TOP_K );

		// Prime WooCommerce's product + post/meta/term caches for every
		// product this render will touch — the published set plus the
		// substitute and accessory targets referenced from the mining
		// tables — in batched queries up front. Without this, each
		// wc_get_product() / get_post_meta() / get_the_terms() in the
		// loop is a separate round-trip (the N+1). After priming, those
		// calls are served from the object cache and return the same
		// objects, so the feed payload is byte-identical, just faster.
		$referenced_ids = $product_ids;
		foreach ( $substitutes_map as $subs ) {
			foreach ( $subs as $row ) {
				$referenced_ids[] = (int) $row['substitute_product_id'];
			}
		}
		foreach ( $accessories_map as $accs ) {
			foreach ( $accs as $row ) {
				$referenced_ids[] = (int) $row['id'];
			}
		}
		$this->prime_product_caches( $referenced_ids );

		$items = array();
		foreach ( $product_ids as $product_id ) {
			$pid = (int) $product_id;
			$p   = wc_get_product( $pid );
			if ( ! $p ) {
				continue;
			}
			$items[] = $this->build_one(
				$p,
				$pid,
				$substitutes_map[ $pid ] ?? array(),
				$accessories_map
			);
		}
		return $items;
	}

	/**
	 * Warm the post, postmeta, term, and WooCommerce product-object
	 * caches for a set of product ids in batched queries, so the
	 * per-product hydration in the build loop hits cache instead of
	 * issuing one round-trip each.
	 *
	 * _prime_post_caches() pulls the posts + their meta + term
	 * relationships in a handful of IN() queries. wc_get_products() with
	 * include= then instantiates the WC_Product objects in one batch so
	 * the later wc_get_product() calls resolve from WC's runtime cache.
	 * Both are no-ops for ids already cached, so calling this with the
	 * union of referenced ids is safe and idempotent.
	 *
	 * @param int[] $product_ids
	 */
	private function prime_product_caches( array $product_ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ), static fn ( $id ) => $id > 0 ) ) );
		if ( $ids === array() ) {
			return;
		}

		// Post + meta + term-relationship caches (covers get_post_meta
		// for brand resolution and get_the_terms for product_cat /
		// product_brand). update_meta_cache=true, update_term_cache=true.
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, true, true );
		}

		// Instantiate the WC_Product objects in one batch so subsequent
		// wc_get_product() calls in the loop are served from WC's
		// in-request object registry rather than re-reading the store.
		if ( function_exists( 'wc_get_products' ) ) {
			wc_get_products(
				array(
					'include' => $ids,
					'limit'   => -1,
					'return'  => 'objects',
				)
			);
		}
	}

	/**
	 * @param array<int, array{
	 *   substitute_product_id:int, score:float, reason:string,
	 *   context_overlap:float, co_occurrence:float, same_category:bool
	 * }> $subs_raw  pre-loaded top-k substitutes for this product
	 * @param array<int, array<int, array{id:int, confidence:float}>> $accessories_map
	 */
	private function build_one(
		\WC_Product $p,
		int $product_id,
		array $subs_raw,
		array $accessories_map
	): array {
		$title       = (string) $p->get_name();
		$description = wp_strip_all_tags( (string) $p->get_short_description() );
		if ( $description === '' ) {
			$description = wp_strip_all_tags( (string) $p->get_description() );
		}
		if ( $description === '' ) {
			$description = $title;
		}
		$link = (string) $p->get_permalink();
		$sku  = (string) $p->get_sku();
		// Identifier: prefer SKU (merchant-meaningful, stable across
		// product re-saves), fall back to product id.
		$id     = $sku !== '' ? $sku : (string) $product_id;
		$image  = self::primary_image_url( $p );
		$extras = self::additional_image_urls( $p );

		// Availability mapping. GMC + Meta + TikTok diverge on the
		// allowed token strings; we emit the canonical GMC value here
		// and let each builder translate as needed.
		$availability = $p->is_in_stock() ? 'in_stock' : 'out_of_stock';

		$price_amount = self::price_amount( $p );
		$currency     = function_exists( 'get_woocommerce_currency' )
			? (string) get_woocommerce_currency()
			: 'USD';

		// Brand: WC has no native brand. Try the common meta keys
		// merchants set; fall back to the site name so the required
		// `g:brand` tag is always populated with something Google
		// won't reject as empty.
		$brand = self::resolve_brand( $product_id );

		$product_type = self::resolve_product_type( $p );

		// Substitutes (top 3 by score) from the latest mining job,
		// pre-loaded in a single batched query by build_items() and
		// passed in here to avoid a per-product SELECT (N+1).
		$subs = array();
		foreach ( $subs_raw as $row ) {
			$target = wc_get_product( (int) $row['substitute_product_id'] );
			if ( ! $target ) {
				continue;
			}
			$sub_sku = (string) $target->get_sku();
			$subs[]  = array(
				'id'    => $sub_sku !== '' ? $sub_sku : (string) (int) $row['substitute_product_id'],
				'title' => (string) $target->get_name(),
				'score' => (float) $row['score'],
			);
		}

		// Compatible accessories (top 3) from the rules table. The
		// map was built once per render to avoid an N+1.
		$acc_rows = $accessories_map[ $product_id ] ?? array();
		$accs     = array();
		foreach ( $acc_rows as $row ) {
			$target = wc_get_product( (int) $row['id'] );
			if ( ! $target ) {
				continue;
			}
			// De-dup vs substitutes: a product shouldn't appear as
			// both a substitute and an accessory for the same parent
			// (the semantics are mutually exclusive).
			$dup_sku   = (string) $target->get_sku();
			$candidate = $dup_sku !== '' ? $dup_sku : (string) (int) $row['id'];
			$is_dupe   = false;
			foreach ( $subs as $s ) {
				if ( $s['id'] === $candidate ) {
					$is_dupe = true;
					break;
				}
			}
			if ( $is_dupe ) {
				continue;
			}
			$accs[] = array(
				'id'         => $candidate,
				'title'      => (string) $target->get_name(),
				'confidence' => (float) $row['confidence'],
			);
		}

		return array(
			'product_id'             => $product_id,
			'sku'                    => $sku,
			'title'                  => $title,
			'description'            => $description,
			'link'                   => $link,
			'image_link'             => $image,
			'additional_image_links' => $extras,
			'availability'           => $availability,
			'price_amount'           => $price_amount,
			'currency'               => $currency,
			'brand'                  => $brand,
			'condition'              => 'new',
			'product_type'           => $product_type,
			'substitutes'            => $subs,
			'accessories'            => $accs,
			'id'                     => $id,
		);
	}

	/**
	 * Build a product_id => [top 3 accessory rules] map by scanning
	 * the rules table once. Only single-item antecedents are used so
	 * the resulting list reads as "if a shopper buys product P, here
	 * are the top 3 things they also buy" — multi-item baskets don't
	 * map cleanly to a "this product's accessories" framing.
	 *
	 * @return array<int, array<int, array{id:int, confidence:float}>>
	 */
	private function accessories_by_product( int $job_id ): array {
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';
		// Scan in confidence-DESC order so we can stop after K hits
		// per antecedent during the in-PHP fan-out.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT antecedent_json, consequent_id, confidence
				 FROM {$rules_table}
				 WHERE job_id = %d
				 ORDER BY confidence DESC, lift DESC",
				$job_id
			),
			ARRAY_A
		);
		$map  = array();
		foreach ( (array) $rows as $row ) {
			$ante = json_decode( (string) $row['antecedent_json'], true );
			if ( ! is_array( $ante ) || count( $ante ) !== 1 ) {
				continue;
			}
			$ant_id = (int) $ante[0];
			if ( $ant_id <= 0 ) {
				continue;
			}
			$current = $map[ $ant_id ] ?? array();
			if ( count( $current ) >= self::TOP_K ) {
				continue;
			}
			$cons_id = (int) $row['consequent_id'];
			// De-dup within the per-product list. Different rules can
			// share the same consequent if the engine emitted both a
			// {A} → C and {A,B} → C row but we pre-filtered to
			// single-item antecedents so this is mostly defensive.
			$exists = false;
			foreach ( $current as $existing ) {
				if ( $existing['id'] === $cons_id ) {
					$exists = true;
					break;
				}
			}
			if ( $exists ) {
				continue;
			}
			$current[]      = array(
				'id'         => $cons_id,
				'confidence' => (float) $row['confidence'],
			);
			$map[ $ant_id ] = $current;
		}
		return $map;
	}

	private static function primary_image_url( \WC_Product $p ): string {
		$image_id = (int) $p->get_image_id();
		if ( $image_id > 0 ) {
			$src = wp_get_attachment_image_url( $image_id, 'full' );
			if ( is_string( $src ) && $src !== '' ) {
				return $src;
			}
		}
		// wc_placeholder_img_src() returns a public URL the merchant
		// could see in their browser; safer than emitting an empty
		// string that Google rejects.
		if ( function_exists( 'wc_placeholder_img_src' ) ) {
			$ph = wc_placeholder_img_src();
			if ( is_string( $ph ) && $ph !== '' ) {
				return $ph;
			}
		}
		return (string) $p->get_permalink();
	}

	/**
	 * @return string[]
	 */
	private static function additional_image_urls( \WC_Product $p ): array {
		$out     = array();
		$gallery = (array) $p->get_gallery_image_ids();
		foreach ( $gallery as $att_id ) {
			$src = wp_get_attachment_image_url( (int) $att_id, 'full' );
			if ( is_string( $src ) && $src !== '' ) {
				$out[] = $src;
			}
		}
		return $out;
	}

	private static function price_amount( \WC_Product $p ): string {
		$price = $p->get_price();
		if ( $price === '' || $price === null ) {
			return '0.00';
		}
		// WC stores prices as decimal strings; emit with two
		// fractional digits so GMC's "<amount> <currency>" parser is
		// happy.
		return number_format( (float) $price, 2, '.', '' );
	}

	private static function resolve_brand( int $product_id ): string {
		// Common meta keys merchants set for brand. We don't take a
		// dependency on a specific Brand plugin so we look broadly.
		foreach ( array( '_brand', 'brand', '_yoast_wpseo_company_or_person_name' ) as $key ) {
			$value = get_post_meta( $product_id, $key, true );
			if ( is_string( $value ) && $value !== '' ) {
				return $value;
			}
		}
		// Perfect Woo Brands stores brands as a taxonomy.
		$terms = get_the_terms( $product_id, 'product_brand' );
		if ( is_array( $terms ) && isset( $terms[0] ) && isset( $terms[0]->name ) ) {
			return (string) $terms[0]->name;
		}
		$site = (string) get_bloginfo( 'name' );
		return $site !== '' ? $site : 'Store';
	}

	private static function resolve_product_type( \WC_Product $p ): string {
		// WC ships product_cat; emit the first term's name. GMC also
		// accepts the literal product type from the merchant taxonomy.
		$terms = get_the_terms( (int) $p->get_id(), 'product_cat' );
		if ( is_array( $terms ) && isset( $terms[0] ) && isset( $terms[0]->name ) ) {
			return (string) $terms[0]->name;
		}
		return '';
	}
}
