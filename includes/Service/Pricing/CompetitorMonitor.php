<?php
/**
 * Operator-driven competitor price monitor (Tier C: Pricing
 * Intelligence). Ported from
 * packages/shopify/app/services/pricing/competitorMonitor.server.ts.
 *
 * v1 scope: the merchant manually logs competitor prices through the
 * admin Pricing Intelligence page. Each observation is appended to
 * wp_mbawoo_reports_pricing_observation (no upsert; multiple obs per day are a
 * feature: the median dedupes implicitly per competitor).
 *
 * Reads:
 *   - record(product_sku, competitor, price, observed_at, recorded_by)
 *   - get_delta(product_sku, your_price)
 *   - list_recent(product_sku, limit)
 *
 * 24h in-process cache for get_delta keyed on product_sku so the
 * Engine's batch call doesn't hit the DB N times per analyze.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Pricing;

defined( 'ABSPATH' ) || exit;

final class CompetitorMonitor {

	public const CACHE_TTL_SECONDS = 86400;

	/** @var array<string, array{result:array<string,mixed>, stored_at:int}> */
	private array $cache = array();

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Record a competitor observation. Validation throws on bad input;
	 * the admin REST handler is expected to validate up front.
	 *
	 * @return int Inserted row id.
	 */
	public function record(
		string $product_sku,
		string $competitor,
		float $price_usd,
		?int $observed_at_ts = null,
		?string $recorded_by = null
	): int {
		$product_sku = trim( $product_sku );
		$competitor  = trim( $competitor );
		if ( $product_sku === '' ) {
			throw new \InvalidArgumentException( 'product_sku is required' );
		}
		if ( $competitor === '' ) {
			throw new \InvalidArgumentException( 'competitor is required' );
		}
		if ( ! is_finite( $price_usd ) || $price_usd <= 0 ) {
			throw new \InvalidArgumentException( 'price_usd must be > 0' );
		}
		$observed_at_ts = $observed_at_ts ?? time();

		$table = $this->wpdb->prefix . 'mbawoo_reports_pricing_observation';
		$ok    = $this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$table}
					(product_sku, competitor, price_usd, observed_at, recorded_by)
				 VALUES (%s, %s, %f, %s, %s)",
				$product_sku,
				$competitor,
				$price_usd,
				gmdate( 'Y-m-d H:i:s', $observed_at_ts ),
				$recorded_by === null ? '0' : $recorded_by
			)
		);
		if ( $ok === false ) {
			throw new \RuntimeException( 'DB insert failed: ' . esc_html( (string) $this->wpdb->last_error ) );
		}
		// Invalidate the cache entry for this SKU.
		unset( $this->cache[ $product_sku ] );
		return (int) $this->wpdb->insert_id;
	}

	/**
	 * Read the competitor delta for a SKU. The merchant's own price
	 * is supplied by the caller (we don't infer it from postmeta here
	 * because the Engine already has it as part of the product
	 * snapshot).
	 *
	 * @return array{
	 *   yourPrice: ?float,
	 *   lowestCompetitorPrice: ?float,
	 *   highestCompetitorPrice: ?float,
	 *   medianCompetitorPrice: ?float,
	 *   sampleCount: int
	 * }
	 */
	public function get_delta( string $product_sku, ?float $your_price = null ): array {
		if ( isset( $this->cache[ $product_sku ] ) ) {
			$entry = $this->cache[ $product_sku ];
			if ( time() - $entry['stored_at'] < self::CACHE_TTL_SECONDS ) {
				// Re-stamp yourPrice in case the caller passed a fresh one.
				/** @var array<string,mixed> $cached */
				$cached              = $entry['result'];
				$cached['yourPrice'] = $your_price;
				/** @var array{yourPrice:?float, lowestCompetitorPrice:?float, highestCompetitorPrice:?float, medianCompetitorPrice:?float, sampleCount:int} $cached */
				return $cached;
			}
		}

		$table = $this->wpdb->prefix . 'mbawoo_reports_pricing_observation';
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT competitor, price_usd
				 FROM {$table}
				 WHERE product_sku = %s
				 ORDER BY observed_at DESC",
				$product_sku
			),
			ARRAY_A
		);
		$rows  = is_array( $rows ) ? $rows : array();

		// Latest-per-competitor de-dup so logging the same name 5 times
		// doesn't drag the median.
		$latest_per_competitor = array();
		foreach ( $rows as $r ) {
			$name = (string) $r['competitor'];
			if ( ! isset( $latest_per_competitor[ $name ] ) ) {
				$latest_per_competitor[ $name ] = (float) $r['price_usd'];
			}
		}
		$prices = array_filter(
			array_values( $latest_per_competitor ),
			static fn( $v ) => is_finite( $v ) && $v > 0
		);

		$result = array(
			'yourPrice'              => $your_price,
			'lowestCompetitorPrice'  => $prices === array() ? null : min( $prices ),
			'highestCompetitorPrice' => $prices === array() ? null : max( $prices ),
			'medianCompetitorPrice'  => $prices === array() ? null : self::median( array_values( $prices ) ),
			'sampleCount'            => count( $prices ),
		);

		$this->cache[ $product_sku ] = array(
			'result'    => $result,
			'stored_at' => time(),
		);
		return $result;
	}

	/**
	 * Return the most recent observations for the admin history panel.
	 *
	 * @return array<int, array{id:int, competitor:string, price_usd:float, observed_at:string, recorded_by:string}>
	 */
	public function list_recent( string $product_sku, int $limit = 50 ): array {
		$limit = max( 1, min( 200, $limit ) );
		$table = $this->wpdb->prefix . 'mbawoo_reports_pricing_observation';
		$rows  = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, competitor, price_usd, observed_at, recorded_by
				 FROM {$table}
				 WHERE product_sku = %s
				 ORDER BY observed_at DESC
				 LIMIT %d",
				$product_sku,
				$limit
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'id'          => (int) $r['id'],
				'competitor'  => (string) $r['competitor'],
				'price_usd'   => (float) $r['price_usd'],
				'observed_at' => (string) $r['observed_at'],
				'recorded_by' => (string) $r['recorded_by'],
			);
		}
		return $out;
	}

	/** Test hook. */
	public function reset_cache(): void {
		$this->cache = array();
	}

	/**
	 * @param float[] $values
	 */
	private static function median( array $values ): float {
		sort( $values );
		$n = count( $values );
		if ( $n === 0 ) {
			return 0.0;
		}
		$mid = (int) floor( $n / 2 );
		if ( $n % 2 === 0 ) {
			return ( $values[ $mid - 1 ] + $values[ $mid ] ) / 2.0;
		}
		return $values[ $mid ];
	}
}
