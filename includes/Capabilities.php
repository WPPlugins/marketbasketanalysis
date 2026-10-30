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
	 * Boot-time registration probe for optional classes, so
	 * Plugin::boot() degrades instead of fataling when a build variant
	 * omits a file. See the PersonalizationPage incident note in
	 * Plugin.php for why eager registration must never assume a class.
	 */
	public static function has( string $class_name ): bool {
		return class_exists( $class_name );
	}
}
