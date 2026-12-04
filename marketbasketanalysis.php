<?php
/**
 * Plugin Name:       MarketBasketAnalysis for WooCommerce
 * Plugin URI:        https://www.marketbasketanalysis.com/platforms/woocommerce
 * Description:       Profit-aware bundle intelligence. Mine real co-purchase patterns from your order history, score opportunities by margin, and ship recommendations to the storefront, all without a SaaS dependency.
 * Version:           0.18.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            MarketBasketAnalysis
 * Author URI:        https://www.marketbasketanalysis.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       marketbasketanalysis
 *
 * WC requires at least: 8.0
 * WC tested up to:      9.4
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Single source of truth for version + paths. Every other file reads
// from these constants; never hardcode version strings in subpackages.
define( 'MBAWOO_VERSION', '0.18.0' );
define( 'MBAWOO_PLUGIN_FILE', __FILE__ );
define( 'MBAWOO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MBAWOO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MBAWOO_PLUGIN_BASE', plugin_basename( __FILE__ ) );

// PSR-4-style autoloader for the MarketBasketAnalysis\WooCommerce\ namespace. WP doesn't ship one;
// Composer would be overkill for a WP.org plugin (forbidden in some
// review guidelines) and adds an `npm install`-style trap for users
// installing via the Zip route.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix   = 'MarketBasketAnalysis\\WooCommerce\\';
		$base_dir = MBAWOO_PLUGIN_DIR . 'includes/';

		if ( strncmp( $prefix, $class_name, strlen( $prefix ) ) !== 0 ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = $base_dir . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

// Activation / deactivation / uninstall hooks. These are registered
// against this file (not a class method) so WP's activation hook
// system can find them by file path during the activation transaction.
register_activation_hook( __FILE__, array( 'MarketBasketAnalysis\\WooCommerce\\Setup\\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'MarketBasketAnalysis\\WooCommerce\\Setup\\Deactivator', 'deactivate' ) );

// HPOS (High-Performance Order Storage) compatibility — plugin uses dual-path order queries.
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				__FILE__,
				true
			);
		}
	}
);

// Boot the plugin on `plugins_loaded` so WooCommerce, WP_Query, and
// the user/options API are all available. We do NOT boot at file-load
// time — that order is fragile when other plugins try to hook our
// classes.
add_action(
	'plugins_loaded',
	static function (): void {
		// Hard requirement: WooCommerce must be active. Surface a
		// dismissible admin notice rather than fataling.
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>';
					echo esc_html__(
						'Market Basket Analysis requires WooCommerce to be installed and activated.',
						'marketbasketanalysis'
					);
					echo '</p></div>';
				}
			);
			return;
		}

		// Runtime schema upgrade: cheap version check that calls
		// dbDelta only when MBAWOO_VERSION moved forward. Picks up new
		// columns added between releases without requiring a manual
		// deactivate/reactivate cycle.
		MarketBasketAnalysis\WooCommerce\Setup\Activator::maybe_upgrade();
		// Additive schema and stored-value changes keyed on their own
		// revision option, so they apply without a version bump.
		MarketBasketAnalysis\WooCommerce\Setup\Activator::maybe_migrate();

		// One-time restatement of stored profit figures as estimated profit
		// per month. On admin_init because it reads product prices, which
		// WooCommerce serves only after init.
		add_action( 'admin_init', array( MarketBasketAnalysis\WooCommerce\Setup\Activator::class, 'maybe_restate_profit' ) );

		// Sentry error forwarding. No-ops when neither MBAWOO_SENTRY_DSN
		// constant nor mbawoo_sentry_dsn option is set. Hooks shutdown +
		// exception handlers; safe for production by default.
		MarketBasketAnalysis\WooCommerce\Observability\Sentry::init();

		MarketBasketAnalysis\WooCommerce\Plugin::instance()->boot();
	},
	20
);
