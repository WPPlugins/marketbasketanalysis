<?php
/**
 * TikTok Shop product-feed builder.
 *
 * Output: CSV (UTF-8 with BOM) per the column set documented at
 * https://business.tiktokshop.com/help/article/product-data-feed.
 *
 * Spec divergences from Meta / Google we honor here:
 *   - Primary identifier column is `sku_id` (not `id`); using `id`
 *     causes TikTok's importer to flag the column as a foreign-key
 *     reference to a TikTok-internal id and reject the row.
 *   - `availability` is underscored (`in_stock`, `out_of_stock`,
 *     etc.), not space-separated like Meta. Cross-feed copy-paste
 *     produces silent validation drops.
 *   - `price` is the numeric amount only; `currency` is a separate
 *     column.
 *   - TikTok has no `custom_label_*` family. We surface our enriched
 *     MBA signals through `product_tags`, the closest TikTok
 *     equivalent (a comma-or-pipe-separated free-form taxonomy the
 *     discovery algorithm consumes as a soft ranking signal).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Feed;

defined( 'ABSPATH' ) || exit;

final class TiktokShopFeedBuilder {

	private const TITLE_MAX_LEN        = 150;
	private const DESCRIPTION_MAX_LEN  = 5000;
	private const BRAND_MAX_LEN        = 70;
	private const PRODUCT_TAGS_MAX_LEN = 500;

	/**
	 * Documented TikTok column order; matches the TikTok importer
	 * template so a merchant can drop the file in without re-mapping
	 * columns.
	 *
	 * @var string[]
	 */
	private const COLUMNS = array(
		'sku_id',
		'title',
		'description',
		'availability',
		'condition',
		'price',
		'currency',
		'link',
		'image_link',
		'brand',
		'google_product_category',
		'product_type',
		'item_group_id',
		'video_link',
		'additional_image_link',
		'product_tags',
	);

	public function __construct(
		private readonly FeedItemBuilder $items_builder
	) {}

	public function build(): string {
		$job_id = $this->items_builder->latest_done_job_id();
		$items  = $this->items_builder->build_items( $job_id );

		$out = "\xEF\xBB\xBF" . implode( ',', self::COLUMNS ) . "\n";
		foreach ( $items as $item ) {
			$out .= $this->render_row( $item ) . "\n";
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private function render_row( array $item ): string {
		$subs = (array) ( $item['substitutes'] ?? array() );
		$accs = (array) ( $item['accessories'] ?? array() );

		// product_tags = "substitute:<title>|accessory:<title>" so a
		// merchant grepping the file can disambiguate the two signal
		// types. Pipe is the documented separator for product_tags.
		$tags = array();
		foreach ( $subs as $s ) {
			$label = trim( (string) ( $s['title'] ?? $s['id'] ?? '' ) );
			if ( $label !== '' ) {
				$tags[] = 'substitute:' . $label;
			}
		}
		foreach ( $accs as $a ) {
			$label = trim( (string) ( $a['title'] ?? $a['id'] ?? '' ) );
			if ( $label !== '' ) {
				$tags[] = 'accessory:' . $label;
			}
		}
		$product_tags = self::truncate( implode( '|', $tags ), self::PRODUCT_TAGS_MAX_LEN );

		$row = array(
			'sku_id'                  => (string) ( $item['id'] ?? '' ),
			'title'                   => self::truncate( (string) $item['title'], self::TITLE_MAX_LEN ),
			'description'             => self::truncate( (string) $item['description'], self::DESCRIPTION_MAX_LEN ),
			'availability'            => (string) $item['availability'],
			'condition'               => (string) $item['condition'],
			'price'                   => (string) $item['price_amount'],
			'currency'                => (string) $item['currency'],
			'link'                    => (string) $item['link'],
			'image_link'              => (string) $item['image_link'],
			'brand'                   => self::truncate( (string) $item['brand'], self::BRAND_MAX_LEN ),
			'google_product_category' => (string) ( $item['product_type'] ?? '' ),
			'product_type'            => (string) ( $item['product_type'] ?? '' ),
			'item_group_id'           => (string) ( $item['product_id'] ?? '' ),
			// WooCommerce doesn't expose a hosted video URL through
			// the catalog API; leave blank. Merchants who host videos
			// can wire a meta key here in a future iteration.
			'video_link'              => '',
			'additional_image_link'   => implode( '|', array_slice( (array) ( $item['additional_image_links'] ?? array() ), 0, 10 ) ),
			'product_tags'            => $product_tags,
		);

		$cells = array();
		foreach ( self::COLUMNS as $col ) {
			$cells[] = self::csv_escape( (string) ( $row[ $col ] ?? '' ) );
		}
		return implode( ',', $cells );
	}

	/**
	 * RFC 4180 CSV escape plus CSV formula-injection mitigation.
	 *
	 * First applies the OWASP CSV-injection defense: any cell whose
	 * first character is one of `= + - @` or a control char (TAB / CR)
	 * is prefixed with a leading apostrophe so spreadsheet software
	 * treats it as literal text instead of a formula. Merchant- and
	 * product-controlled fields (title, description, brand, the MBA
	 * product_tags) flow through here. Then applies RFC 4180 quoting.
	 */
	private static function csv_escape( string $v ): string {
		if ( $v === '' ) {
			return '';
		}
		$v = self::neutralize_formula( $v );
		if ( preg_match( '/[",\r\n]/', $v ) === 1 ) {
			return '"' . str_replace( '"', '""', $v ) . '"';
		}
		return $v;
	}

	/**
	 * OWASP CSV-injection mitigation. Prefix a leading apostrophe when
	 * the cell begins with a character a spreadsheet would interpret as
	 * the start of a formula (`= + - @`) or with a control character
	 * (TAB \t or CR \r).
	 */
	private static function neutralize_formula( string $v ): string {
		if ( $v === '' ) {
			return $v;
		}
		$first = $v[0];
		if ( $first === '=' || $first === '+' || $first === '-' || $first === '@'
			|| $first === "\t" || $first === "\r" ) {
			return "'" . $v;
		}
		return $v;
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
