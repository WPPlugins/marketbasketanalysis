<?php
/**
 * Homepage recommendations engine for the personalization REST surface.
 *
 * Ported from packages/shopify/app/services/personalization/
 * homepageRec.server.ts. Picks the top-N rec list to render above the
 * fold given a customer context (segment + recently-viewed product
 * ids).
 *
 * Ranking signals (weighted sum, normalized to [0,1]):
 *   - confidence_base    underlying rule confidence
 *   - segment_boost      VIP customers see higher-margin items first
 *   - recency_boost      items sharing categories with recently-viewed
 *   - seasonal_boost     Q4 boosts gift-tagged items
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Personalization;

defined( 'ABSPATH' ) || exit;

final class HomepageRecommender {

	public const DEFAULT_LIMIT = 12;
	public const MAX_LIMIT     = 24;
	private const POOL_FACTOR  = 3;
	private const POOL_MAX     = 100;

	/** @var \wpdb */
	private $wpdb;

	public function __construct( $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * @param array<int,int> $recently_viewed product ids
	 * @return array<int,array<string,mixed>>
	 */
	public function recommend( string $segment, array $recently_viewed, int $limit ): array {
		$limit = max( 1, min( self::MAX_LIMIT, $limit ) );
		$pool  = min( self::POOL_MAX, $limit * self::POOL_FACTOR );

		$job_id = $this->latest_done_job_id();
		if ( $job_id === 0 ) {
			return array();
		}

		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';
		$rows        = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT consequent_id, confidence, lift
                 FROM {$rules_table}
                 WHERE job_id = %d
                 ORDER BY confidence DESC, lift DESC
                 LIMIT %d",
				$job_id,
				$pool
			),
			ARRAY_A
		);

		$seen         = array();
		$recently_set = array_flip( array_map( 'intval', $recently_viewed ) );
		$recent_cats  = $this->categories_for_products( array_keys( $recently_set ) );
		$is_q4        = (int) gmdate( 'n' ) >= 10;

		$scored = array();
		foreach ( (array) $rows as $row ) {
			$pid = (int) $row['consequent_id'];
			if ( isset( $seen[ $pid ] ) ) {
				continue;
			}
			$seen[ $pid ] = true;
			$product      = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
			if ( ! $product ) {
				continue;
			}

			$confidence_base = (float) $row['confidence'];
			$segment_boost   = 0.0;
			switch ( $segment ) {
				case 'vip':
					$segment_boost = 0.20;
					break;
				case 'returning':
					$segment_boost = 0.10;
					break;
				case 'at_risk':
					$segment_boost = 0.05;
					break;
				default:
					$segment_boost = 0.0;
			}

			$pid_cats      = $this->categories_for_products( array( $pid ) );
			$cat_overlap   = array_intersect( $pid_cats[ $pid ] ?? array(), $this->flatten_cat_list( $recent_cats ) );
			$recency_boost = $cat_overlap !== array() ? 0.15 : 0.0;

			$seasonal_boost = 0.0;
			if ( $is_q4 && ! empty( array_intersect( array( 'gift', 'holiday', 'seasonal' ), $pid_cats[ $pid ] ?? array() ) ) ) {
				$seasonal_boost = 0.10;
			}

			$score = min( 1.0, $confidence_base + $segment_boost + $recency_boost + $seasonal_boost );

			$explanation = match ( true ) {
				$recency_boost > 0   => 'Pairs with items you recently viewed',
				$segment === 'vip'   => 'Hand-picked for our top customers',
				$seasonal_boost > 0  => 'Trending this season',
				default              => 'Popular with shoppers like you',
			};

			$scored[] = array(
				'productId'   => $pid,
				'sku'         => (string) $product->get_sku(),
				'title'       => (string) $product->get_name(),
				'vendor'      => null,
				'productType' => (string) $product->get_type(),
				'score'       => round( $score, 3 ),
				'explanation' => $explanation,
			);
		}

		usort( $scored, static fn( $a, $b ) => $b['score'] <=> $a['score'] );
		return array_slice( $scored, 0, $limit );
	}

	private function latest_done_job_id(): int {
		$jobs = $this->wpdb->prefix . 'mbawoo_jobs';
		$id   = $this->wpdb->get_var( "SELECT job_id FROM {$jobs} WHERE status = 'done' ORDER BY finished_at DESC LIMIT 1" );
		return $id === null ? 0 : (int) $id;
	}

	/**
	 * @param array<int,int> $product_ids
	 * @return array<int,array<int,string>> product_id => [cat_slug,...]
	 */
	private function categories_for_products( array $product_ids ): array {
		$out = array();
		foreach ( $product_ids as $pid ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
			if ( ! $product ) {
				continue;
			}
			$names = array();
			foreach ( (array) $product->get_category_ids() as $cid ) {
				$term = get_term( (int) $cid, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$names[] = (string) $term->slug;
				}
			}
			$out[ $pid ] = $names;
		}
		return $out;
	}

	/**
	 * @param array<int,array<int,string>> $cat_map
	 * @return array<int,string>
	 */
	private function flatten_cat_list( array $cat_map ): array {
		$out = array();
		foreach ( $cat_map as $list ) {
			foreach ( $list as $name ) {
				$out[] = $name;
			}
		}
		return $out;
	}
}
