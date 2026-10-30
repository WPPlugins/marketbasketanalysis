<?php
/**
 * Shared page-level layout for the MBA admin screens.
 *
 * Every MBA admin page wraps its content in the standard WP-admin
 * `<div class="wrap">`. Left to WP defaults those wraps run the full
 * width of the admin canvas, which made our pages line up inconsistently
 * (tables, settings forms, and connector cards each stretched to a
 * different effective width depending on their inner content). This
 * helper is the single source of truth for the page-level container
 * width so every MBA page lines up at the same edge and none can drift.
 *
 * It only governs the TOP-LEVEL page wrapper: the max width, the centred
 * horizontal margin, and a consistent page padding. Inner elements
 * (form fields, list tables, cards, the connector header band) keep
 * their own widths; this just sets the outer column they sit in.
 *
 * Usage (echo-style render methods), escaped at the point of output:
 *   echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
 *   ... page content ...
 *   echo '</div>';
 *
 * Usage (HTML/template render methods):
 *   <div class="wrap" style="<?php echo esc_attr( AdminLayout::wrap_style() ); ?>">
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

final class AdminLayout {

	/**
	 * Unified max width (in px) for every MBA admin page's top-level
	 * content container. One constant so the pages cannot drift to
	 * different widths again; change it here and every page follows.
	 */
	public const PAGE_MAX_WIDTH = 1200;

	/**
	 * Inline style for the page-level `.wrap` container: cap the width,
	 * centre it, and apply a consistent page padding. Margin is `0 auto`
	 * (with a small top margin to match WP's default wrap spacing) so the
	 * column stays centred on wide screens. Returns a raw style string;
	 * callers pass it through esc_attr() when emitting it into an attribute.
	 */
	public static function wrap_style(): string {
		return sprintf(
			'max-width:%dpx;margin:10px auto 0;padding-right:20px;',
			self::PAGE_MAX_WIDTH
		);
	}

	/**
	 * Neutral "not available" screen for an archived (feature-flagged)
	 * page. When one of the BigCommerce-parity surfaces is off, its page
	 * class no longer registers a submenu row, but a merchant who lands on
	 * the old URL directly still reaches the page's render(). Rather than
	 * fatal or leak the dormant page body, the render() shows this screen:
	 * a short heading, a plain-language line, and a link back to the MBA
	 * dashboard. Copy stays present tense with no em dashes.
	 */
	public static function render_unavailable(): void {
		echo '<div class="wrap" style="' . esc_attr( self::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'Feature not available', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'This feature is not available on your store.', 'marketbasketanalysis' ) . '</p>';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG_ROOT ) ) . '">'
			. esc_html__( 'Back to the MBA dashboard', 'marketbasketanalysis' ) . '</a></p>';
		echo '</div>';
	}
}
