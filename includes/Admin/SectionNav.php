<?php
/**
 * Shared "jump to section" navigation for the MBA admin screens.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Several MBA admin pages stack multiple distinct sections (a budget
 * meter then a generate form, OAuth config then connection status, and
 * so on). On a long page the merchant has to scroll past everything to
 * reach the part they want. This helper renders one standardized header
 * control, a labelled row of in-page anchor links, so every multi-section
 * page gets the same fast section-to-section navigation with one
 * consistent look and behaviour.
 *
 * It is the single source of truth for the jump-nav: the markup lives
 * here and the styling and progressive-enhancement script live in
 * assets/css/admin.css and assets/js/admin-section-nav.js, so the
 * settings page, the connector pages, the catalog enrichment page, and
 * any future multi-section page share identical appearance and keyboard
 * behaviour rather than each shipping a slightly different ad-hoc copy.
 *
 * Accessibility + behaviour:
 *   - Renders a <nav aria-label> wrapping a real list of keyboard-focusable
 *     <a href="#id"> anchors, so it works with no JavaScript (the browser
 *     jumps natively) and is announced as a navigation landmark.
 *   - A small enqueued script upgrades the anchors to smooth-scroll and moves
 *     keyboard focus onto the target heading (so the next Tab continues
 *     from there). It honours prefers-reduced-motion by falling back to an
 *     instant jump.
 *   - The shared CSS gives every scroll target a scroll-margin-top so an
 *     anchored heading is not jammed against the top of the viewport.
 *
 * Usage (echo-style render methods, escaped late with wp_kses):
 *   echo wp_kses( SectionNav::render( array(
 *       array( 'id' => 'mbawoo-section-budget',   'label' => __( 'Budget',   'marketbasketanalysis' ) ),
 *       array( 'id' => 'mbawoo-section-generate', 'label' => __( 'Generate', 'marketbasketanalysis' ) ),
 *   ) ), Kses::allowed() );
 *   ...
 *   echo '<h2 id="mbawoo-section-budget" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">...</h2>';
 *
 * The id on each heading must match the id passed to render(). Callers can
 * add the TARGET_CLASS to any heading so it picks up the shared
 * scroll-margin even when it is not the first element of the section.
 */
final class SectionNav {

	/**
	 * CSS class applied to the jump-nav wrapper and to every scroll target.
	 * Targets are matched by an attribute selector on the id prefix too, so
	 * adding the class to a heading is optional, but explicit is clearer.
	 */
	public const TARGET_CLASS = 'mbawoo-section-target';

	/**
	 * Shared id prefix for jump-nav scroll targets. Heading ids that begin
	 * with this prefix automatically pick up the scroll-margin from the
	 * shared stylesheet, so callers do not have to add a class by hand.
	 */
	public const ID_PREFIX = 'mbawoo-section-';

	/**
	 * Whether the shared CSS + JS have already been enqueued this request.
	 * The assets are identical on every page, so they are enqueued once even
	 * if render() is called more than once (e.g. a tabbed page).
	 */
	private static bool $assets_enqueued = false;

	/**
	 * Build the jump-nav markup for a list of sections and (once per
	 * request) enqueue the shared CSS + JS that style and enhance it.
	 *
	 * Returns the markup as a string; callers echo it through
	 * wp_kses( ..., Kses::allowed() ). A nav with fewer than two valid
	 * sections is pointless (there is nothing to jump between), so an
	 * empty string is returned in that case and callers can echo it
	 * unconditionally.
	 *
	 * @param array<int, array<string, mixed>> $sections Ordered list of sections,
	 *     each with a DOM id (the scroll target) under 'id' and a visible label
	 *     under 'label'. Entries with an empty id or label are dropped.
	 * @param array{label?:string,aria_label?:string} $args Optional overrides:
	 *     - label:      the inline "Jump to:" lead-in (default localized "Jump to:").
	 *     - aria_label: the <nav> accessible name (default localized
	 *                   "Jump to section").
	 * @return string Nav HTML with every value escaped (empty when fewer than two
	 *     valid sections are supplied).
	 */
	public static function render( array $sections, array $args = array() ): string {
		$valid = array();
		foreach ( $sections as $section ) {
			$id    = isset( $section['id'] ) ? (string) $section['id'] : '';
			$label = isset( $section['label'] ) ? (string) $section['label'] : '';
			if ( $id === '' || $label === '' ) {
				continue;
			}
			$valid[] = array(
				'id'    => $id,
				'label' => $label,
			);
		}

		// One or zero jump targets is not worth a nav row.
		if ( count( $valid ) < 2 ) {
			return '';
		}

		$lead       = isset( $args['label'] ) && $args['label'] !== ''
			? (string) $args['label']
			: __( 'Jump to:', 'marketbasketanalysis' );
		$aria_label = isset( $args['aria_label'] ) && $args['aria_label'] !== ''
			? (string) $args['aria_label']
			: __( 'Jump to section', 'marketbasketanalysis' );

		$html  = '<nav class="mbawoo-section-nav" aria-label="' . esc_attr( $aria_label ) . '">';
		$html .= '<span class="mbawoo-section-nav__label">' . esc_html( $lead ) . '</span> ';
		$html .= '<ul class="mbawoo-section-nav__list">';
		foreach ( $valid as $section ) {
			$html .= sprintf(
				'<li class="mbawoo-section-nav__item"><a class="mbawoo-section-nav__link" href="#%1$s">%2$s</a></li>',
				esc_attr( $section['id'] ),
				esc_html( $section['label'] )
			);
		}
		$html .= '</ul>';
		$html .= '</nav>';

		self::enqueue_assets();

		return $html;
	}

	/**
	 * Enqueue the shared stylesheet and the progressive-enhancement script,
	 * once per request. Both are real files (assets/css/admin.css and
	 * assets/js/admin-section-nav.js) loaded through the WordPress
	 * dependency API; the script loads in the footer, after the nav markup
	 * it enhances is in the DOM.
	 *
	 * The CSS renders the nav as a single row of distinct chips and gives
	 * every scroll target a scroll-margin so anchored headings clear the WP
	 * admin bar. The JS intercepts the in-page anchors to scroll smoothly and
	 * move keyboard focus onto the target; with JS off the links jump
	 * natively. Both honour prefers-reduced-motion.
	 */
	private static function enqueue_assets(): void {
		if ( self::$assets_enqueued ) {
			return;
		}
		self::$assets_enqueued = true;

		AdminAssets::enqueue_style();
		AdminAssets::enqueue_script( AdminAssets::SCRIPT_SECTION_NAV );
	}

	/**
	 * Reset the once-per-request asset guard. Test-only seam so each test
	 * case that exercises render() starts from a known state.
	 */
	public static function reset_assets_for_tests(): void {
		self::$assets_enqueued = false;
	}
}
