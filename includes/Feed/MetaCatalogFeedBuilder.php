<?php
/**
 * Meta Commerce Manager (Facebook Catalog + Instagram Shopping)
 * feed builder. Emits CSV in the column order documented at
 * https://www.facebook.com/business/help/120325381656392.
 *
 * Why CSV: Meta also accepts TSV and RSS, but CSV is the format
 * Meta's own catalog templates default to and the one Commerce
 * Manager + Ads Manager + Instagram Shopping ingest without
 * surface-specific gotchas. Required columns: id, title,
 * description, availability, condition, price, link, image_link,
 * brand. We also emit google_product_category, item_group_id,
 * additional_image_link, and custom_label_0..1 (where our enriched
 * MBA signals live, since Meta has no native "substitutes" /
 * "compatible_accessories" columns).
 *
 * Substitutes go in `custom_label_0` and accessories in
 * `custom_label_1` so ad-manager rule-based catalog sets like "show
 * this product in retargeting sets where custom_label_0 mentions
 * <accessory name>" become possible.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Feed;

defined( 'ABSPATH' ) || exit;

final class MetaCatalogFeedBuilder {

	private const TITLE_MAX_LEN        = 150;
	private const DESCRIPTION_MAX_LEN  = 5000;
	private const BRAND_MAX_LEN        = 70;
	private const CUSTOM_LABEL_MAX_LEN = 100;

	/**
	 * Documented Meta column order. Stable across renders so the
	 * merchant can diff feed-to-feed without column-reorder noise.
	 *
	 * @var string[]
	 */
	private const COLUMNS = array(
		'id',
		'title',
		'description',
		'availability',
		'condition',
		'price',
		'link',
		'image_link',
		'brand',
		'google_product_category',
		'item_group_id',
		'additional_image_link',
		'custom_label_0',
		'custom_label_1',
	);

	public function __construct(
		private readonly FeedItemBuilder $items_builder
	) {}

	public function build(): string {
		$job_id = $this->items_builder->latest_done_job_id();
		$items  = $this->items_builder->build_items( $job_id );

		// UTF-8 BOM so Excel / Sheets open the file cleanly; Meta's
		// parser ignores the BOM.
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

		// Accessory label: prefixed so the merchant can target rules
		// off the field. Truncated to Meta's documented limit.
		$acc_label = '';
		if ( $accs !== array() ) {
			$labels = array();
			foreach ( $accs as $a ) {
				$labels[] = (string) ( $a['title'] ?? $a['id'] ?? '' );
			}
			$labels    = array_filter( $labels, static fn( $v ) => $v !== '' );
			$acc_label = self::truncate( 'Top accessories: ' . implode( ' | ', $labels ), self::CUSTOM_LABEL_MAX_LEN );
		}
		$sub_label = '';
		if ( $subs !== array() ) {
			$labels = array();
			foreach ( $subs as $s ) {
				$labels[] = (string) ( $s['title'] ?? $s['id'] ?? '' );
			}
			$labels    = array_filter( $labels, static fn( $v ) => $v !== '' );
			$sub_label = self::truncate( 'Substitutes: ' . implode( ' | ', $labels ), self::CUSTOM_LABEL_MAX_LEN );
		}

		// Meta availability vocabulary diverges from GMC's: space-
		// separated, not underscored.
		$availability_map = array(
			'in_stock'     => 'in stock',
			'out_of_stock' => 'out of stock',
			'preorder'     => 'preorder',
		);
		$availability_raw = (string) ( $item['availability'] ?? 'in_stock' );
		$availability     = $availability_map[ $availability_raw ] ?? 'in stock';

		$row = array(
			'id'                      => (string) ( $item['id'] ?? '' ),
			'title'                   => self::truncate( (string) $item['title'], self::TITLE_MAX_LEN ),
			'description'             => self::truncate( (string) $item['description'], self::DESCRIPTION_MAX_LEN ),
			'availability'            => $availability,
			'condition'               => (string) $item['condition'],
			'price'                   => (string) $item['price_amount'] . ' ' . (string) $item['currency'],
			'link'                    => (string) $item['link'],
			'image_link'              => (string) $item['image_link'],
			'brand'                   => self::truncate( (string) $item['brand'], self::BRAND_MAX_LEN ),
			'google_product_category' => (string) ( $item['product_type'] ?? '' ),
			// Variants roll up to one tile via item_group_id. WC
			// stores parent_id on variations; for variations
			// wc_get_product()->get_parent_id() returns the parent.
			// We fall back to the product id itself when there's no
			// parent (i.e. simple products), which Meta accepts.
			'item_group_id'           => (string) ( $item['product_id'] ?? '' ),
			'additional_image_link'   => implode( '|', array_slice( (array) ( $item['additional_image_links'] ?? array() ), 0, 20 ) ),
			'custom_label_0'          => $acc_label,
			'custom_label_1'          => $sub_label,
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
	 * (Excel, Sheets, LibreOffice) treats it as literal text instead
	 * of evaluating it as a formula. Merchant- and product-controlled
	 * fields (title, description, brand, the MBA labels) flow through
	 * here, so a product titled `=HYPERLINK(...)` can't become a live
	 * formula when the merchant opens the feed in a spreadsheet.
	 *
	 * Then applies RFC 4180 quoting: wraps in double-quotes when the
	 * value contains a comma, double-quote, CR, or LF, doubling up
	 * internal double-quotes. The neutralizing apostrophe is added
	 * before quoting so it lands inside the quoted field.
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
	 * (TAB \t or CR \r) that some parsers strip before re-evaluating
	 * the trigger char that follows.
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
