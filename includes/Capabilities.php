<?php
/**
 * Build-variant capability probes.
 *
 * One source tree produces two builds. The WordPress.org build ships
 * only code that runs for everyone; tools/build-zip.sh removes the
 * separately distributed parts (see docs/plans/wporg-build-variant.md).
 * has() lets Plugin::boot() skip a class that a build does not include
 * instead of fataling.
 *
 * @package MBA
 */

namespace MarketBasketAnalysis\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Capabilities {


	/**
	 * True when this store is connected to MBA Plus: a licence key is
	 * entered and the MBA licence server accepts it (or the site holds a
	 * paid plan recorded by the full build's billing).
	 *
	 * Ships in BOTH builds, and gates HOSTED SERVICES ONLY: work done on
	 * MBA's servers (managed AI, hosted mining) that a store pays for as a
	 * service. It never gates a feature that runs on the merchant's own
	 * server. In the WordPress.org build that is the whole of what a
	 * licence does (directory guidelines 5 and 6): every local feature,
	 * the profit figure on every row included, works without one.
	 *
	 * False when no key is stored, without contacting any server.
	 */
	public static function plus_connected(): bool {
		if ( ! class_exists( '\\MarketBasketAnalysis\\WooCommerce\\Pro\\LicenseGate' ) ) {
			return false;
		}
		try {
			return ( new \MarketBasketAnalysis\WooCommerce\Pro\LicenseGate() )->is_active();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Boot-time registration probe for optional classes, so
	 * Plugin::boot() degrades instead of fataling when a build variant
	 * omits a file. See the PersonalizationPage incident note in
	 * Plugin.php for why eager registration must never assume a class.
	 */
	public static function has( string $class_name ): bool {
		return class_exists( $class_name );
	}
}
