<?php
/**
 * Connecting this plugin to MBA Plus, and the one "Get Plus" link.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * MBA Plus is a hosted service this plugin connects to. There is no second
 * download: a merchant who buys Plus pastes the licence key into Settings,
 * "Connect MBA Plus", and the same plugin starts using the hosted services
 * (managed AI, hosted mining).
 *
 * Ships in BOTH builds. In the WordPress.org build the licence connects
 * hosted services only; it locks and unlocks nothing that runs on the
 * merchant's server (directory guidelines 5 and 6).
 *
 * Nothing here contacts a server. The licence is validated by
 * Pro\LicenseGate when the merchant saves a key, and only then.
 */
final class PlusConnection {

	/** The option that holds the licence key. Empty until the merchant enters one. */
	public const OPT_LICENSE_KEY = 'mbawoo_pro_license_key';

	/**
	 * Where a merchant gets Plus. A page on our own site, opened in a new
	 * tab; the plugin sends nothing to it.
	 */
	public const GET_PLUS_URL = 'https://www.marketbasketanalysis.com/install?platform=woocommerce&plan=plus';

	/** The host the licence check and the hosted services run on. */
	public const SERVICE_HOST = 'app.marketbasketanalysis.com';

	public static function get_plus_url(): string {
		return self::GET_PLUS_URL;
	}

	/** True when a licence key is stored (whether or not it is valid). */
	public static function has_key(): bool {
		return trim( (string) get_option( self::OPT_LICENSE_KEY, '' ) ) !== '';
	}

	/** True when the stored licence is accepted, so hosted services are on. */
	public static function is_connected(): bool {
		return Capabilities::plus_connected();
	}

	/**
	 * What a settings screen may show for the stored licence key: a mask
	 * and the last four characters, never the key. '' when none is stored.
	 */
	public static function masked_key(): string {
		$key = trim( (string) get_option( self::OPT_LICENSE_KEY, '' ) );
		if ( $key === '' ) {
			return '';
		}
		return str_repeat( '*', 8 ) . ( strlen( $key ) > 8 ? substr( $key, -4 ) : '' );
	}

	/**
	 * The "Get Plus" link: opens the Plus page in a new tab. Shown only
	 * while no licence is connected; '' once one is.
	 */
	public static function get_plus_link(): string {
		if ( self::is_connected() ) {
			return '';
		}
		return sprintf(
			'<a class="button" href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( self::GET_PLUS_URL ),
			esc_html__( 'Get Plus', 'marketbasketanalysis' )
		);
	}
}
