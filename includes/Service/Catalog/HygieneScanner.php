<?php
/**
 * Catalog hygiene scanner (Tier C) - WooCommerce port of the Shopify
 * app/services/catalog/hygieneScanner.server.ts.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Catalog;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor\AdjustInventoryThresholdExecutor;

/**
 * Detects four classes of low-grade catalog problems that produce
 * visible merchant pain and surfaces them on the Catalog hygiene admin
 * page. The scan is read-only: it never mutates a product. Fixes are
 * applied only when the merchant confirms an action on the page (which
 * reuses the existing archive_dead_sku / merge_duplicate /
 * set_inventory_threshold executors under includes/Service/Assistant/Executor).
 *
 * Issue taxonomy (each issue array carries a `kind` discriminator and a
 * numeric `severity`, higher = surfaced sooner):
 *   - dead_sku          0 sales in the last 90 days AND inventory > 0.
 *   - duplicate_listing two products that share a SKU root or whose
 *                       titles are >= 0.85 Jaccard-similar.
 *   - missing_threshold inventory < 10 AND no reorder override for the
 *                       product in mbawoo_inventory_threshold_overrides.
 *   - mis_categorized   product's categories do not overlap the dominant
 *                       categories of its co-purchase neighbourhood.
 *
 * Data sources (single aggregate query each, so the scan stays cheap on
 * shared hosting): wp_posts / wp_postmeta for the catalog, the
 * wc_order_product_lookup analytics table for sales-in-window + last
 * sale, wp_term_relationships for categories, the mbawoo_rules table for
 * the co-purchase neighbourhood, and the
 * mbawoo_inventory_threshold_overrides option for existing reorder points.
 *
 * The detection helpers are static + pure (they take normalized arrays,
 * not WordPress objects) so they unit-test without a live store, matching
 * the exported TypeScript functions on the Shopify side.
 */
final class HygieneScanner {

	/** Default number of ranked issues returned. */
	public const DEFAULT_TOP_N = 50;

	/** Stale window in days; SKUs with no sale in this window count as dead. */
	public const DEAD_SKU_DAYS = 90;

	/** Minimum token-similarity to flag two listings as duplicates. */
	public const DUPLICATE_SIMILARITY_THRESHOLD = 0.85;

	/** Inventory level below which we suggest setting a reorder threshold. */
	public const LOW_STOCK_THRESHOLD = 10;

	/** Sample size below which we skip mis-categorization (too few peers). */
	public const MIN_PEERS_FOR_MISCATEGORIZED = 3;

	/** Co-occurrence orders below which a pair is too noisy to compare. */
	public const MIN_PAIR_COOCCURRENCE = 2;

	/** Hard cap on the number of products scanned, to bound the O(N^2) pass. */
	private const PRODUCT_SCAN_CAP = 500;

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Scan the catalog and return at most `$limit` ranked issues across
	 * all four arms. Degrades to an empty array on any read failure.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function scan( int $limit = self::DEFAULT_TOP_N ): array {
		if ( $limit <= 0 ) {
			$limit = self::DEFAULT_TOP_N;
		}

		$products  = $this->load_products();
		$pairs     = $this->load_copurchase_pairs();
		$overrides = $this->load_threshold_overrides();

		$now    = time();
		$issues = array();

		foreach ( $products as $p ) {
			$dead = self::detect_dead_sku( $p, $now );
			if ( $dead !== null ) {
				$issues[] = $dead;
			}
			$missing = self::detect_missing_threshold( $p, $overrides );
			if ( $missing !== null ) {
				$issues[] = $missing;
			}
		}

		foreach ( self::detect_duplicate_listings( $products ) as $dup ) {
			$issues[] = $dup;
		}
		foreach ( self::detect_mis_categorized( $products, $pairs ) as $miscat ) {
			$issues[] = $miscat;
		}

		// Rank by severity desc, then by a stable sort key.
		usort(
			$issues,
			static function ( array $a, array $b ): int {
				$sa = (float) ( $a['severity'] ?? 0 );
				$sb = (float) ( $b['severity'] ?? 0 );
				if ( $sa !== $sb ) {
					return $sb <=> $sa;
				}
				return self::sort_key( $a ) <=> self::sort_key( $b );
			}
		);

		return array_slice( $issues, 0, $limit );
	}

	/**
	 * @param array<string, mixed> $issue
	 */
	private static function sort_key( array $issue ): string {
		if ( ( $issue['kind'] ?? '' ) === 'duplicate_listing' ) {
			return (string) ( $issue['primaryProductId'] ?? '' ) . '::' . (string) ( $issue['duplicateProductId'] ?? '' );
		}
		return (string) ( $issue['productId'] ?? '' );
	}

	/* ─── Dead-SKU detection ──────────────────────────────────────── */

	/**
	 * @param array<string, mixed> $p
	 * @return array<string, mixed>|null
	 */
	public static function detect_dead_sku( array $p, int $now ): ?array {
		$inventory = (int) ( $p['inventory_units'] ?? 0 );
		if ( $inventory <= 0 ) {
			return null;
		}
		if ( (int) ( $p['sales_in_window'] ?? 0 ) > 0 ) {
			return null;
		}
		$last_sale = $p['last_sale_at'] ?? null;
		$days      = ( is_int( $last_sale ) && $last_sale > 0 )
			? (int) floor( ( $now - $last_sale ) / 86400 )
			: self::DEAD_SKU_DAYS * 2; // never-sold: treat as "very dead".
		if ( $days < self::DEAD_SKU_DAYS ) {
			return null;
		}
		$cost    = ( $p['unit_cost_usd'] ?? null );
		$cost    = is_numeric( $cost ) ? (float) $cost : 0.0;
		$capital = $cost * $inventory;
		return array(
			'kind'            => 'dead_sku',
			'productId'       => (string) ( $p['product_id'] ?? '' ),
			'daysWithoutSale' => $days,
			'inventoryUnits'  => $inventory,
			'capitalSunkUsd'  => $capital,
			'severity'        => $capital + $inventory,
		);
	}

	/* ─── Missing-threshold detection ─────────────────────────────── */

	/**
	 * @param array<string, mixed>   $p
	 * @param array<string, float>   $overrides product_id => threshold
	 * @return array<string, mixed>|null
	 */
	public static function detect_missing_threshold( array $p, array $overrides ): ?array {
		$inventory = (int) ( $p['inventory_units'] ?? 0 );
		if ( $inventory >= self::LOW_STOCK_THRESHOLD ) {
			return null;
		}
		$pid = (string) ( $p['product_id'] ?? '' );
		if ( array_key_exists( $pid, $overrides ) ) {
			return null;
		}
		$projected = (int) round( ( (int) ( $p['sales_in_window'] ?? 0 ) / self::DEAD_SKU_DAYS ) * 30 );
		$suggested = max( self::LOW_STOCK_THRESHOLD, $projected * 2 );
		return array(
			'kind'               => 'missing_threshold',
			'productId'          => $pid,
			'inventoryUnits'     => $inventory,
			'suggestedThreshold' => $suggested,
			'projectedDemand'    => $projected,
			'severity'           => $projected * 10 + ( self::LOW_STOCK_THRESHOLD - $inventory ),
		);
	}

	/* ─── Duplicate-listing detection ─────────────────────────────── */

	/** Tokenize a title into lowercase alphanumeric words of length > 1. */
	private static function tokenize( string $s ): array {
		$s     = strtolower( $s );
		$s     = preg_replace( '/[^a-z0-9\s]/', ' ', $s ) ?? '';
		$parts = preg_split( '/\s+/', $s ) ?: array();
		return array_values(
			array_filter(
				$parts,
				static fn ( string $t ): bool => strlen( $t ) > 1
			)
		);
	}

	/** Jaccard similarity between two title token sets. Range [0, 1]. */
	public static function token_similarity( string $a, string $b ): float {
		$ta = array_unique( self::tokenize( $a ) );
		$tb = array_unique( self::tokenize( $b ) );
		if ( $ta === array() && $tb === array() ) {
			return 0.0;
		}
		$set_b = array_fill_keys( $tb, true );
		$inter = 0;
		foreach ( $ta as $t ) {
			if ( isset( $set_b[ $t ] ) ) {
				++$inter;
			}
		}
		$union = count( $ta ) + count( $tb ) - $inter;
		if ( $union === 0 ) {
			return 0.0;
		}
		return $inter / $union;
	}

	/** SKU root: drop a trailing size/colour suffix like "-XL" or "-RED". */
	public static function sku_root( ?string $sku ): ?string {
		if ( $sku === null ) {
			return null;
		}
		$trimmed = trim( $sku );
		if ( $trimmed === '' ) {
			return null;
		}
		$parts = preg_split( '/[-_]/', $trimmed ) ?: array();
		if ( count( $parts ) < 2 ) {
			return $trimmed;
		}
		$last = (string) $parts[ count( $parts ) - 1 ];
		if ( strlen( $last ) <= 4 ) {
			return implode( '-', array_slice( $parts, 0, -1 ) );
		}
		return $trimmed;
	}

	/**
	 * @param array<int, array<string, mixed>> $products
	 * @return array<int, array<string, mixed>>
	 */
	public static function detect_duplicate_listings( array $products ): array {
		$out = array();

		// SKU-root bucket pass: O(N).
		$by_root = array();
		foreach ( $products as $p ) {
			$root = self::sku_root( isset( $p['sku'] ) ? (string) $p['sku'] : null );
			if ( $root === null || $root === '' ) {
				continue;
			}
			$by_root[ $root ][] = $p;
		}
		foreach ( $by_root as $arr ) {
			if ( count( $arr ) < 2 ) {
				continue;
			}
			$primary = $arr[0];
			$count   = count( $arr );
			for ( $i = 1; $i < $count; $i++ ) {
				$out[] = array(
					'kind'               => 'duplicate_listing',
					'primaryProductId'   => (string) ( $primary['product_id'] ?? '' ),
					'duplicateProductId' => (string) ( $arr[ $i ]['product_id'] ?? '' ),
					'similarity'         => 1.0,
					'severity'           => 100,
				);
			}
		}

		// Title-similarity pass: capped O(N^2) on a 500-product window.
		$cap  = min( count( $products ), self::PRODUCT_SCAN_CAP );
		$seen = array();
		foreach ( $out as $issue ) {
			$seen[ $issue['primaryProductId'] . '::' . $issue['duplicateProductId'] ] = true;
			$seen[ $issue['duplicateProductId'] . '::' . $issue['primaryProductId'] ] = true;
		}
		for ( $i = 0; $i < $cap; $i++ ) {
			$a = $products[ $i ];
			for ( $j = $i + 1; $j < $cap; $j++ ) {
				$b   = $products[ $j ];
				$key = (string) ( $a['product_id'] ?? '' ) . '::' . (string) ( $b['product_id'] ?? '' );
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$sim = self::token_similarity(
					(string) ( $a['title'] ?? '' ),
					(string) ( $b['title'] ?? '' )
				);
				if ( $sim < self::DUPLICATE_SIMILARITY_THRESHOLD ) {
					continue;
				}
				$out[]        = array(
					'kind'               => 'duplicate_listing',
					'primaryProductId'   => (string) ( $a['product_id'] ?? '' ),
					'duplicateProductId' => (string) ( $b['product_id'] ?? '' ),
					'similarity'         => $sim,
					'severity'           => (int) round( $sim * 100 ),
				);
				$seen[ $key ] = true;
			}
		}
		return $out;
	}

	/* ─── Mis-categorization detection ────────────────────────────── */

	/**
	 * @param array<int, array<string, mixed>> $products
	 * @param array<int, array<string, mixed>> $pairs each { productAId, productBId, coOrders }
	 * @return array<int, array<string, mixed>>
	 */
	public static function detect_mis_categorized( array $products, array $pairs ): array {
		$out   = array();
		$by_id = array();
		foreach ( $products as $p ) {
			$by_id[ (string) ( $p['product_id'] ?? '' ) ] = $p;
		}

		// Build a neighbourhood map: productId => [ [id, weight], ... ].
		$neighbors = array();
		foreach ( $pairs as $pair ) {
			if ( (int) ( $pair['coOrders'] ?? 0 ) < self::MIN_PAIR_COOCCURRENCE ) {
				continue;
			}
			$a = (string) ( $pair['productAId'] ?? '' );
			$b = (string) ( $pair['productBId'] ?? '' );
			$w = (int) $pair['coOrders'];
			if ( $a === '' || $b === '' ) {
				continue;
			}
			$neighbors[ $a ][] = array( $b, $w );
			$neighbors[ $b ][] = array( $a, $w );
		}

		foreach ( $products as $p ) {
			$pid  = (string) ( $p['product_id'] ?? '' );
			$nbrs = $neighbors[ $pid ] ?? array();
			if ( count( $nbrs ) < self::MIN_PEERS_FOR_MISCATEGORIZED ) {
				continue;
			}
			$tag_votes    = array();
			$total_weight = 0;
			foreach ( $nbrs as $n ) {
				$total_weight += (int) $n[1];
				$peer          = $by_id[ (string) $n[0] ] ?? null;
				if ( $peer === null ) {
					continue;
				}
				foreach ( ( $peer['tags'] ?? array() ) as $t ) {
					$tag_votes[ (string) $t ] = ( $tag_votes[ (string) $t ] ?? 0 ) + (int) $n[1];
				}
			}
			$dominant = array();
			foreach ( $tag_votes as $tag => $votes ) {
				if ( $total_weight > 0 && $votes >= $total_weight / 2 ) {
					$dominant[] = (string) $tag;
				}
			}
			if ( $dominant === array() ) {
				continue;
			}
			$my_tags = array_fill_keys( array_map( 'strval', $p['tags'] ?? array() ), true );
			$missing = array_values(
				array_filter(
					$dominant,
					static fn ( string $t ): bool => ! isset( $my_tags[ $t ] )
				)
			);
			if ( $missing === array() ) {
				continue;
			}
			$out[] = array(
				'kind'        => 'mis_categorized',
				'productId'   => $pid,
				'productTags' => array_values( array_map( 'strval', $p['tags'] ?? array() ) ),
				'missingTags' => $missing,
				'severity'    => count( $missing ),
			);
		}
		return $out;
	}

	/* ─── WooCommerce-backed data loaders ─────────────────────────── */

	/**
	 * Load the catalog as normalized product arrays. Bounds every field
	 * to a handful of aggregate queries so the scan is cheap.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function load_products(): array {
		$prefix    = $this->wpdb->prefix;
		$posts     = "{$prefix}posts";
		$base_rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT ID, post_title FROM %i
				 WHERE post_type = %s AND post_status = %s
				 ORDER BY ID ASC LIMIT %d',
				$posts,
				'product',
				'publish',
				self::PRODUCT_SCAN_CAP
			),
			ARRAY_A
		);
		if ( ! is_array( $base_rows ) || $base_rows === array() ) {
			return array();
		}

		$ids = array();
		foreach ( $base_rows as $row ) {
			$ids[] = (int) $row['ID'];
		}

		$meta     = $this->load_meta( $ids );
		$cats     = $this->load_categories( $ids );
		$sales    = $this->load_sales( $ids );
		$cost_key = $this->cost_meta_key();

		$products = array();
		foreach ( $base_rows as $row ) {
			$id         = (int) $row['ID'];
			$m          = $meta[ $id ] ?? array();
			$sale       = $sales[ $id ] ?? array();
			$cost       = ( $cost_key !== '' && isset( $m[ $cost_key ] ) && is_numeric( $m[ $cost_key ] ) )
				? (float) $m[ $cost_key ]
				: null;
			$products[] = array(
				'product_id'      => $id,
				'title'           => (string) $row['post_title'],
				'sku'             => isset( $m['_sku'] ) && $m['_sku'] !== '' ? (string) $m['_sku'] : null,
				'tags'            => $cats[ $id ] ?? array(),
				'inventory_units' => isset( $m['_stock'] ) && is_numeric( $m['_stock'] ) ? (int) $m['_stock'] : 0,
				'unit_cost_usd'   => $cost,
				'last_sale_at'    => isset( $sale['last_sale_at'] ) ? (int) $sale['last_sale_at'] : null,
				'sales_in_window' => isset( $sale['sales_in_window'] ) ? (int) $sale['sales_in_window'] : 0,
			);
		}
		return $products;
	}

	/**
	 * @param int[] $ids
	 * @return array<int, array<string, string>> post_id => meta_key => value
	 */
	private function load_meta( array $ids ): array {
		if ( $ids === array() ) {
			return array();
		}
		$prefix   = $this->wpdb->prefix;
		$table    = "{$prefix}postmeta";
		$cost_key = $this->cost_meta_key();
		$keys     = array( '_sku', '_stock' );
		if ( $cost_key !== '' ) {
			$keys[] = $cost_key;
		}

		$id_ph  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$key_ph = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$sql    = "SELECT post_id, meta_key, meta_value FROM %i
			 WHERE post_id IN ({$id_ph}) AND meta_key IN ({$key_ph})";
		$rows   = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, $table, ...array_merge( $ids, $keys ) ),
			ARRAY_A
		);
		$out    = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$out[ (int) $row['post_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
			}
		}
		return $out;
	}

	/**
	 * @param int[] $ids
	 * @return array<int, array<int, string>> product_id => category slugs
	 */
	private function load_categories( array $ids ): array {
		if ( $ids === array() ) {
			return array();
		}
		$prefix = $this->wpdb->prefix;
		$id_ph  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql    = "SELECT tr.object_id AS product_id, t.slug AS slug
			 FROM {$prefix}term_relationships tr
			 INNER JOIN {$prefix}term_taxonomy tt
				 ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
			 INNER JOIN {$prefix}terms t ON t.term_id = tt.term_id
			 WHERE tr.object_id IN ({$id_ph})";
		$rows   = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, 'product_cat', ...$ids ),
			ARRAY_A
		);
		$out    = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$out[ (int) $row['product_id'] ][] = (string) $row['slug'];
			}
		}
		return $out;
	}

	/**
	 * Per-product sales-in-window (last 90d) + all-time last sale from the
	 * WC analytics lookup table. Returns an empty map when the table is
	 * absent (fresh store / analytics disabled).
	 *
	 * @param int[] $ids
	 * @return array<int, array{sales_in_window: int, last_sale_at: int}>
	 */
	private function load_sales( array $ids ): array {
		if ( $ids === array() ) {
			return array();
		}
		$prefix = $this->wpdb->prefix;
		$table  = "{$prefix}wc_order_product_lookup";
		$exists = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->wpdb->esc_like( $table ) )
		);
		if ( $exists === null || $exists === '' ) {
			return array();
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::DEAD_SKU_DAYS * 86400 );
		$id_ph  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql    = "SELECT product_id,
				SUM(CASE WHEN date_created >= %s AND product_qty > 0 THEN product_qty ELSE 0 END) AS sales_in_window,
				MAX(CASE WHEN product_qty > 0 THEN date_created ELSE NULL END) AS last_sale_at
			 FROM %i
			 WHERE product_id IN ({$id_ph})
			 GROUP BY product_id";
		$rows   = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, $cutoff, $table, ...$ids ),
			ARRAY_A
		);
		$out    = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$last                            = $row['last_sale_at'] ?? null;
				$last_ts                         = ( is_string( $last ) && $last !== '' ) ? (int) strtotime( $last ) : 0;
				$out[ (int) $row['product_id'] ] = array(
					'sales_in_window' => (int) ( $row['sales_in_window'] ?? 0 ),
					'last_sale_at'    => $last_ts,
				);
			}
		}
		return $out;
	}

	/**
	 * Co-purchase pairs derived from the latest completed mining job's
	 * rules. Each rule (antecedent items -> consequent) yields one pair
	 * per antecedent item, weighted by the estimated co-occurrence order
	 * count (support * transactions analyzed, floored at 1).
	 *
	 * @return array<int, array{productAId: string, productBId: string, coOrders: int}>
	 */
	private function load_copurchase_pairs(): array {
		$prefix = $this->wpdb->prefix;

		$job = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT job_id, transactions_analyzed FROM %i
				 WHERE status = %s ORDER BY created_at DESC LIMIT 1',
				"{$prefix}mbawoo_jobs",
				'done'
			),
			ARRAY_A
		);
		if ( ! is_array( $job ) ) {
			return array();
		}
		$job_id       = (int) $job['job_id'];
		$transactions = (int) ( $job['transactions_analyzed'] ?? 0 );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT antecedent_json, consequent_id, support FROM %i
				 WHERE job_id = %d LIMIT 1000',
				"{$prefix}mbawoo_rules",
				$job_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$pairs = array();
		foreach ( $rows as $row ) {
			$decoded = json_decode( (string) $row['antecedent_json'], true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}
			$support    = (float) ( $row['support'] ?? 0 );
			$co_orders  = $transactions > 0 ? (int) max( 1, round( $support * $transactions ) ) : 1;
			$consequent = (string) (int) $row['consequent_id'];
			foreach ( $decoded as $ant ) {
				if ( ! is_numeric( $ant ) ) {
					continue;
				}
				$pairs[] = array(
					'productAId' => (string) (int) $ant,
					'productBId' => $consequent,
					'coOrders'   => $co_orders,
				);
			}
		}
		return $pairs;
	}

	/**
	 * Existing per-product reorder overrides, so a product that already
	 * has a threshold is not re-flagged as missing one. Reads the same
	 * option the SetInventoryThresholdExecutor writes.
	 *
	 * @return array<string, float>
	 */
	private function load_threshold_overrides(): array {
		$raw = function_exists( 'get_option' )
			? get_option( AdjustInventoryThresholdExecutor::OPTION, array() )
			: array();
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $product_id => $value ) {
			if ( is_numeric( $value ) ) {
				$out[ (string) $product_id ] = (float) $value;
			} elseif ( is_array( $value ) && isset( $value['threshold'] ) && is_numeric( $value['threshold'] ) ) {
				$out[ (string) $product_id ] = (float) $value['threshold'];
			}
		}
		return $out;
	}

	/** The configured cost meta key (WooCommerce Cost of Goods etc.). */
	private function cost_meta_key(): string {
		$key = function_exists( 'get_option' ) ? get_option( 'mbawoo_cost_meta_key', '_wc_cog_cost' ) : '_wc_cog_cost';
		return is_string( $key ) ? trim( $key ) : '';
	}

	/**
	 * One-line human summary for an issue row, mirroring the Shopify
	 * route's summarize(). Present tense, no em dashes.
	 *
	 * @param array<string, mixed> $issue
	 */
	public static function summarize( array $issue ): string {
		$kind = (string) ( $issue['kind'] ?? '' );
		switch ( $kind ) {
			case 'dead_sku':
				return sprintf(
					'Product %s has %d units and 0 sales in %dd (capital sunk %s).',
					(string) ( $issue['productId'] ?? '' ),
					(int) ( $issue['inventoryUnits'] ?? 0 ),
					(int) ( $issue['daysWithoutSale'] ?? 0 ),
					number_format( (float) ( $issue['capitalSunkUsd'] ?? 0 ), 2 )
				);
			case 'duplicate_listing':
				return sprintf(
					'Listing %s duplicates %s (similarity %s).',
					(string) ( $issue['duplicateProductId'] ?? '' ),
					(string) ( $issue['primaryProductId'] ?? '' ),
					number_format( (float) ( $issue['similarity'] ?? 0 ), 2 )
				);
			case 'missing_threshold':
				return sprintf(
					'Product %s has %d units and no reorder threshold (projected demand %d/30d).',
					(string) ( $issue['productId'] ?? '' ),
					(int) ( $issue['inventoryUnits'] ?? 0 ),
					(int) ( $issue['projectedDemand'] ?? 0 )
				);
			case 'mis_categorized':
				$missing = array_slice( (array) ( $issue['missingTags'] ?? array() ), 0, 3 );
				return sprintf(
					'Product %s is missing peer categories: %s.',
					(string) ( $issue['productId'] ?? '' ),
					implode( ', ', array_map( 'strval', $missing ) )
				);
			default:
				return '';
		}
	}
}
