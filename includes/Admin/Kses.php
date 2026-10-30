<?php
/**
 * The plugin's wp_kses() allow list for admin markup.
 *
 * Every admin screen escapes late: a helper that builds HTML (a help link,
 * the section jump-nav, an integration logo, a settings field tooltip, a
 * form row) returns a string, and the caller runs that string through
 * wp_kses( $html, Kses::allowed() ) at the point of the echo. The helpers
 * also escape their own dynamic values as they build the markup, so the
 * late wp_kses() pass is the second, independent line of defense the
 * WordPress.org review guidelines ask for.
 *
 * wp_kses_allowed_html( 'post' ) is the base. It does not carry the form
 * controls, SVG icons, or several ARIA attributes the admin screens render,
 * so this class merges those in. It never allows on* event handler
 * attributes or script/style/iframe tags: confirm prompts ride on a
 * data-mbawoo-confirm attribute that assets/js/admin-confirm.js reads.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

final class Kses {

	/**
	 * ARIA attributes the admin markup uses. wp_kses() has no aria-*
	 * wildcard (only data-*), so each one is listed explicitly.
	 */
	private const ARIA = array(
		'aria-atomic',
		'aria-busy',
		'aria-checked',
		'aria-controls',
		'aria-current',
		'aria-describedby',
		'aria-details',
		'aria-disabled',
		'aria-expanded',
		'aria-haspopup',
		'aria-hidden',
		'aria-invalid',
		'aria-label',
		'aria-labelledby',
		'aria-live',
		'aria-modal',
		'aria-pressed',
		'aria-readonly',
		'aria-relevant',
		'aria-required',
		'aria-selected',
		'aria-sort',
		'aria-valuemax',
		'aria-valuemin',
		'aria-valuenow',
		'aria-valuetext',
	);

	/**
	 * Attributes allowed on every tag in the list.
	 */
	private const GLOBAL_ATTRIBUTES = array(
		'class',
		'data-*',
		'dir',
		'hidden',
		'id',
		'lang',
		'role',
		'style',
		'tabindex',
		'title',
	);

	/**
	 * CSS properties the admin inline styles use that WordPress core's
	 * safecss_filter_attr() does not allow by default. Without them the
	 * late wp_kses() pass would strip layout rules (display:flex, and so on)
	 * from the helper markup.
	 */
	private const EXTRA_CSS = array(
		'box-sizing',
		'break-inside',
		'display',
		'list-style',
		'overflow-wrap',
		'overflow-x',
		'overflow-y',
		'resize',
		'transition',
		'user-select',
		'white-space',
		'word-break',
	);

	/**
	 * Per-request cache of the merged allow list.
	 *
	 * @var array<string, array<string, bool>>|null
	 */
	private static ?array $allowed = null;

	/**
	 * The allowed HTML for wp_kses() on the plugin's admin screens.
	 *
	 * @return array<string, array<string, bool>> Tag name => allowed attributes.
	 */
	public static function allowed(): array {
		if ( self::$allowed !== null ) {
			return self::$allowed;
		}

		self::register_css_filter();

		$tags = function_exists( 'wp_kses_allowed_html' ) ? wp_kses_allowed_html( 'post' ) : array();
		if ( ! is_array( $tags ) ) {
			$tags = array();
		}

		foreach ( self::extra_tags() as $tag => $attributes ) {
			$existing     = isset( $tags[ $tag ] ) && is_array( $tags[ $tag ] ) ? $tags[ $tag ] : array();
			$tags[ $tag ] = array_merge( $existing, $attributes );
		}

		$global = array_fill_keys( array_merge( self::GLOBAL_ATTRIBUTES, self::ARIA ), true );
		foreach ( $tags as $tag => $attributes ) {
			$tags[ $tag ] = array_merge( is_array( $attributes ) ? $attributes : array(), $global );
		}

		self::$allowed = $tags;
		return self::$allowed;
	}

	/**
	 * The allowed HTML for a standalone document the plugin sends as a
	 * download (the print-friendly report export): the admin list plus the
	 * document-level html, head, meta, and body elements. The doctype line
	 * is not markup kses can carry, so the caller prints it as a literal.
	 *
	 * @return array<string, array<string, bool>> Tag name => allowed attributes.
	 */
	public static function document_allowed(): array {
		$tags         = self::allowed();
		$global       = array_fill_keys( array_merge( self::GLOBAL_ATTRIBUTES, self::ARIA ), true );
		$tags['html'] = array_merge( $global, array( 'lang' => true ) );
		$tags['head'] = array();
		$tags['meta'] = array(
			'charset' => true,
			'name'    => true,
			'content' => true,
		);
		$tags['body'] = $global;
		return $tags;
	}

	/**
	 * safe_style_css filter: add the CSS properties the admin inline styles
	 * rely on (see EXTRA_CSS). Additive only.
	 *
	 * @param mixed $properties Allowed CSS property names.
	 * @return array<int, string>
	 */
	public static function safe_style_css( $properties ): array {
		$properties = is_array( $properties ) ? $properties : array();
		return array_values( array_unique( array_merge( $properties, self::EXTRA_CSS ) ) );
	}

	/**
	 * Clear the per-request cache. Test-only seam.
	 */
	public static function reset_for_tests(): void {
		self::$allowed = null;
	}

	/**
	 * Register the safe_style_css filter once per request.
	 */
	private static function register_css_filter(): void {
		if ( ! function_exists( 'add_filter' ) || ! function_exists( 'has_filter' ) ) {
			return;
		}
		$callback = array( self::class, 'safe_style_css' );
		if ( has_filter( 'safe_style_css', $callback ) === false ) {
			add_filter( 'safe_style_css', $callback );
		}
	}

	/**
	 * Tags (and their tag-specific attributes) merged on top of the 'post'
	 * context: form controls, SVG icons, and link targets.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function extra_tags(): array {
		$attrs = static function ( array $names ): array {
			return array_fill_keys( $names, true );
		};

		return array(
			'a'        => $attrs( array( 'href', 'target', 'rel', 'download', 'hreflang', 'name', 'type' ) ),
			'form'     => $attrs( array( 'action', 'method', 'name', 'target', 'rel', 'enctype', 'accept-charset', 'autocomplete', 'novalidate' ) ),
			'input'    => $attrs(
				array(
					'type',
					'name',
					'value',
					'checked',
					'disabled',
					'placeholder',
					'min',
					'max',
					'step',
					'readonly',
					'required',
					'size',
					'maxlength',
					'minlength',
					'pattern',
					'autocomplete',
					'inputmode',
					'spellcheck',
					'list',
					'form',
				)
			),
			'select'   => $attrs( array( 'name', 'multiple', 'disabled', 'required', 'size', 'autocomplete', 'form' ) ),
			'option'   => $attrs( array( 'value', 'selected', 'disabled', 'label' ) ),
			'optgroup' => $attrs( array( 'label', 'disabled' ) ),
			'label'    => $attrs( array( 'for' ) ),
			'button'   => $attrs( array( 'type', 'name', 'value', 'disabled', 'form' ) ),
			'textarea' => $attrs( array( 'name', 'rows', 'cols', 'placeholder', 'readonly', 'disabled', 'required', 'maxlength', 'spellcheck', 'wrap', 'form' ) ),
			'details'  => $attrs( array( 'open' ) ),
			// Responsive image attributes wp_get_attachment_image() emits.
			'img'      => $attrs( array( 'srcset', 'sizes', 'decoding', 'fetchpriority', 'loading' ) ),
			// WooCommerce price HTML wraps amounts in <bdi>.
			'bdi'      => array(),
			'svg'      => $attrs( array( 'xmlns', 'viewbox', 'width', 'height', 'fill', 'focusable', 'preserveaspectratio', 'stroke', 'stroke-width' ) ),
			'path'     => $attrs( array( 'd', 'fill', 'fill-rule', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin' ) ),
			'g'        => $attrs( array( 'fill', 'stroke', 'transform' ) ),
			'title'    => array(),
		);
	}
}
