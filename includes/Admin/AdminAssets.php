<?php
/**
 * Registers and enqueues the plugin's admin CSS and JavaScript.
 *
 * Every admin style and script ships as a real file under assets/ and
 * loads through wp_register_*() / wp_enqueue_*(). Nothing in the admin
 * prints a raw style or script tag. The few per-request values a
 * script or stylesheet needs (translated labels) ride on the registered
 * handle through wp_add_inline_style() / wp_add_inline_script(), which is
 * the WordPress-sanctioned way to attach dynamic data to an enqueued asset.
 *
 * Scope, so nothing loads where it is not used:
 *   - mbawoo-admin (CSS) is enqueued on the plugin's own screens at
 *     admin_enqueue_scripts time, so it lands in <head>. Components that
 *     can also render elsewhere call enqueue_style() themselves; WordPress
 *     then prints the stylesheet in the footer as a late style.
 *   - mbawoo-admin-confirm (JS) is enqueued on the plugin's own screens; it
 *     turns data-mbawoo-confirm attributes into confirm prompts, so no
 *     markup carries an inline on* handler. Components that render a
 *     confirm outside those screens enqueue it themselves.
 *   - mbawoo-section-nav and mbawoo-admin-settings (JS) are enqueued on demand
 *     by the component that renders the markup they enhance, in the footer.
 *   - The admin menu assets are handled by AdminMenu, because they style
 *     the plugin's rows in the WooCommerce submenu on every admin screen.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

final class AdminAssets {

	/** Shared admin stylesheet (section nav, settings headings, field tips, badges). */
	public const STYLE_ADMIN = 'mbawoo-admin';

	/** Section jump-nav progressive enhancement (smooth scroll, focus, trailing space). */
	public const SCRIPT_SECTION_NAV = 'mbawoo-section-nav';

	/** Settings screen behavior (AI provider row toggle). */
	public const SCRIPT_SETTINGS = 'mbawoo-admin-settings';

	/** Confirm prompts for forms and buttons carrying data-mbawoo-confirm. */
	public const SCRIPT_CONFIRM = 'mbawoo-admin-confirm';

	/**
	 * Every plugin admin page slug starts with this prefix, so the screen
	 * hook suffix (for example "woocommerce_page_mbawoo-settings") carries it.
	 */
	private const PAGE_PREFIX = 'mbawoo-';

	/** Whether the handles have been registered this request. */
	private static bool $registered = false;

	public function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_for_screen' ) );
	}

	/**
	 * admin_enqueue_scripts callback: register every handle, then enqueue
	 * the shared stylesheet on the plugin's own screens only.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 */
	public function enqueue_for_screen( $hook_suffix = '' ): void {
		self::register();
		if ( self::is_plugin_screen( (string) $hook_suffix ) ) {
			wp_enqueue_style( self::STYLE_ADMIN );
			wp_enqueue_script( self::SCRIPT_CONFIRM );
		}
	}

	/**
	 * Register the admin handles once per request. Safe to call from any
	 * component; later calls are no-ops.
	 */
	public static function register(): void {
		if ( self::$registered || ! function_exists( 'wp_register_style' ) ) {
			return;
		}
		self::$registered = true;

		$version = defined( 'MBAWOO_VERSION' ) ? (string) MBAWOO_VERSION : false;

		wp_register_style(
			self::STYLE_ADMIN,
			self::url( 'assets/css/admin.css' ),
			array(),
			$version
		);
		wp_register_script(
			self::SCRIPT_SECTION_NAV,
			self::url( 'assets/js/admin-section-nav.js' ),
			array(),
			$version,
			true
		);
		wp_register_script(
			self::SCRIPT_SETTINGS,
			self::url( 'assets/js/admin-settings.js' ),
			array(),
			$version,
			true
		);
		wp_register_script(
			self::SCRIPT_CONFIRM,
			self::url( 'assets/js/admin-confirm.js' ),
			array(),
			$version,
			true
		);
	}

	/**
	 * Enqueue the shared admin stylesheet. Called by components that render
	 * styled markup, so the style is present even on a screen that the
	 * admin_enqueue_scripts pass did not recognize.
	 */
	public static function enqueue_style(): void {
		if ( ! function_exists( 'wp_enqueue_style' ) ) {
			return;
		}
		self::register();
		wp_enqueue_style( self::STYLE_ADMIN );
	}

	/**
	 * Enqueue one of the registered admin scripts (footer).
	 *
	 * @param string $handle One of the SCRIPT_* constants.
	 */
	public static function enqueue_script( string $handle ): void {
		if ( ! function_exists( 'wp_enqueue_script' ) ) {
			return;
		}
		self::register();
		wp_enqueue_script( $handle );
	}

	/**
	 * Whether a screen hook suffix belongs to one of the plugin's pages.
	 *
	 * @param string $hook_suffix Admin screen hook suffix.
	 */
	public static function is_plugin_screen( string $hook_suffix ): bool {
		if ( str_contains( $hook_suffix, self::PAGE_PREFIX ) ) {
			return true;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen !== null && str_contains( (string) $screen->id, self::PAGE_PREFIX );
	}

	/**
	 * Reset the once-per-request registration guard. Test-only seam.
	 */
	public static function reset_for_tests(): void {
		self::$registered = false;
	}

	/**
	 * Public URL of a file under the plugin root.
	 *
	 * @param string $path Path relative to the plugin root.
	 */
	private static function url( string $path ): string {
		$main = defined( 'MBAWOO_PLUGIN_FILE' ) ? (string) MBAWOO_PLUGIN_FILE : dirname( __DIR__, 2 ) . '/marketbasketanalysis.php';
		return plugins_url( $path, $main );
	}
}
