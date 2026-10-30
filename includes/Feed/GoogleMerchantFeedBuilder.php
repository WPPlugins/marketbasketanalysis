<?php
/**
 * Google Merchant Center feed builder.
 *
 * Output is RSS 2.0 with the `g:` namespace at
 * http://base.google.com/ns/1.0 — the format documented at
 * https://support.google.com/merchants/answer/7052112.
 *
 * Required attributes per Google's spec: id, title, description,
 * link, image_link, availability, price, brand, condition. Optional
 * google_product_category appears only when we have a real value, so
 * Merchant Center never sees an empty tag it would flag as an error.
 *
 * MBA-specific enrichment uses two channels:
 *   1. `<g:product_detail>` blocks — Google's documented attribute
 *      for structured spec/feature data. Surfaces as visible
 *      supplementary data in Merchant Center and is ingested by
 *      Google AI Mode + ChatGPT Shopping when they crawl the feed.
 *   2. A custom `<mba:related_products>` block in our own namespace
 *      that preserves the ranked list with scores for downstream
 *      consumers (e.g. our integration tests, partner platforms that
 *      know the MBA schema). Google's RSS parser ignores unknown
 *      namespaces gracefully.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Feed;

defined( 'ABSPATH' ) || exit;

final class GoogleMerchantFeedBuilder {

	private const TITLE_MAX_LEN       = 150;
	private const DESCRIPTION_MAX_LEN = 4900;
	private const BRAND_MAX_LEN       = 70;

	public function __construct(
		private readonly FeedItemBuilder $items_builder
	) {}

	public function build(): string {
		$job_id = $this->items_builder->latest_done_job_id();
		$items  = $this->items_builder->build_items( $job_id );

		$site_name  = (string) get_bloginfo( 'name' );
		$site_url   = (string) home_url( '/' );
		$feed_title = $site_name !== '' ? $site_name . ' product feed' : 'Product feed';

		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<rss version="2.0"' . "\n";
		$xml .= '     xmlns:g="http://base.google.com/ns/1.0"' . "\n";
		$xml .= '     xmlns:mba="https://marketbasketanalysis.com/ns/feed/1.0">' . "\n";
		$xml .= '  <channel>' . "\n";
		$xml .= '    <title>' . self::esc( $feed_title ) . '</title>' . "\n";
		$xml .= '    <link>' . self::esc( $site_url ) . '</link>' . "\n";
		$xml .= '    <description>' . self::esc( 'MarketBasketAnalysis product feed for ' . $site_name ) . '</description>' . "\n";

		foreach ( $items as $item ) {
			$xml .= $this->render_item( $item );
		}

		$xml .= '  </channel>' . "\n";
		$xml .= '</rss>' . "\n";
		return $xml;
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private function render_item( array $item ): string {
		$id           = (string) ( $item['id'] ?? '' );
		$title        = self::truncate( (string) $item['title'], self::TITLE_MAX_LEN );
		$description  = self::truncate( (string) $item['description'], self::DESCRIPTION_MAX_LEN );
		$link         = (string) $item['link'];
		$image        = (string) $item['image_link'];
		$availability = (string) $item['availability']; // in_stock | out_of_stock
		$price        = (string) $item['price_amount'] . ' ' . (string) $item['currency'];
		$brand        = self::truncate( (string) $item['brand'], self::BRAND_MAX_LEN );
		$condition    = (string) $item['condition'];
		$product_type = (string) ( $item['product_type'] ?? '' );

		$out  = '    <item>' . "\n";
		$out .= '      <g:id>' . self::esc( $id ) . '</g:id>' . "\n";
		$out .= '      <g:title>' . self::esc( $title ) . '</g:title>' . "\n";
		$out .= '      <g:description>' . self::esc( $description ) . '</g:description>' . "\n";
		$out .= '      <g:link>' . self::esc( $link ) . '</g:link>' . "\n";
		$out .= '      <g:image_link>' . self::esc( $image ) . '</g:image_link>' . "\n";
		$out .= '      <g:availability>' . self::esc( $availability ) . '</g:availability>' . "\n";
		$out .= '      <g:price>' . self::esc( $price ) . '</g:price>' . "\n";
		$out .= '      <g:brand>' . self::esc( $brand ) . '</g:brand>' . "\n";
		$out .= '      <g:condition>' . self::esc( $condition ) . '</g:condition>' . "\n";
		if ( $product_type !== '' ) {
			$out .= '      <g:product_type>' . self::esc( $product_type ) . '</g:product_type>' . "\n";
		}

		// Additional image links. GMC accepts up to 10
		// <g:additional_image_link> children per item.
		$extras = (array) ( $item['additional_image_links'] ?? array() );
		$extras = array_slice( $extras, 0, 10 );
		foreach ( $extras as $extra_url ) {
			$extra_url = (string) $extra_url;
			if ( $extra_url === '' ) {
				continue;
			}
			$out .= '      <g:additional_image_link>' . self::esc( $extra_url ) . '</g:additional_image_link>' . "\n";
		}

		$substitutes = (array) ( $item['substitutes'] ?? array() );
		$accessories = (array) ( $item['accessories'] ?? array() );

		// Substitutes rendered as `g:product_detail` blocks. Each one
		// is a documented Google attribute so Merchant Center treats
		// it as structured supplementary data.
		foreach ( $substitutes as $i => $sub ) {
			$out .= '      <g:product_detail>' . "\n";
			$out .= '        <g:section_name>Substitutes</g:section_name>' . "\n";
			$out .= '        <g:attribute_name>Substitute ' . self::esc( (string) ( $i + 1 ) ) . '</g:attribute_name>' . "\n";
			$out .= '        <g:attribute_value>' . self::esc( (string) ( $sub['title'] ?? $sub['id'] ) ) . '</g:attribute_value>' . "\n";
			$out .= '      </g:product_detail>' . "\n";
		}
		foreach ( $accessories as $i => $acc ) {
			$out .= '      <g:product_detail>' . "\n";
			$out .= '        <g:section_name>Compatible accessories</g:section_name>' . "\n";
			$out .= '        <g:attribute_name>Accessory ' . self::esc( (string) ( $i + 1 ) ) . '</g:attribute_name>' . "\n";
			$out .= '        <g:attribute_value>' . self::esc( (string) ( $acc['title'] ?? $acc['id'] ) ) . '</g:attribute_value>' . "\n";
			$out .= '      </g:product_detail>' . "\n";
		}

		// MBA-namespaced raw block: preserves ids + numeric scores
		// for downstream consumers. Google ignores unknown
		// namespaces.
		if ( $substitutes !== array() || $accessories !== array() ) {
			$out .= '      <mba:related_products>' . "\n";
			foreach ( $substitutes as $sub ) {
				$out .= sprintf(
					'        <mba:substitute id="%s" score="%s">%s</mba:substitute>' . "\n",
					self::esc( (string) ( $sub['id'] ?? '' ) ),
					self::esc( number_format( (float) ( $sub['score'] ?? 0.0 ), 3, '.', '' ) ),
					self::esc( (string) ( $sub['title'] ?? '' ) )
				);
			}
			foreach ( $accessories as $acc ) {
				$out .= sprintf(
					'        <mba:accessory id="%s" confidence="%s">%s</mba:accessory>' . "\n",
					self::esc( (string) ( $acc['id'] ?? '' ) ),
					self::esc( number_format( (float) ( $acc['confidence'] ?? 0.0 ), 3, '.', '' ) ),
					self::esc( (string) ( $acc['title'] ?? '' ) )
				);
			}
			$out .= '      </mba:related_products>' . "\n";
		}

		$out .= '    </item>' . "\n";
		return $out;
	}

	private static function esc( string $s ): string {
		// htmlspecialchars in XML mode covers &, <, >, ', " — the
		// full RSS/XML escape set Google's parser requires.
		return htmlspecialchars( $s, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	private static function truncate( string $s, int $max ): string {
		if ( function_exists( 'mb_strlen' ) ) {
			if ( mb_strlen( $s, 'UTF-8' ) <= $max ) {
				return $s;
			}
			return mb_substr( $s, 0, $max - 1, 'UTF-8' ) . '...';
		}
		if ( strlen( $s ) <= $max ) {
			return $s;
		}
		return substr( $s, 0, $max - 1 ) . '...';
	}
}
