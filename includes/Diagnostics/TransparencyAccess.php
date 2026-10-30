<?php
/**
 * Engine and config transparency: which diagnostic views a site gets.
 *
 * Two levels of access to the diagnostic surface:
 *   basic  the latest run's effective config + a recent-events summary +
 *          the redacted JSON export. Granted to every install.
 *   deep   the full filterable event log (level + category filters) with
 *          per-event redacted detail.
 *
 * Ported from
 * packages/bigcommerce/app/services/diagnostics/transparencyAccess.server.ts.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Diagnostics;

defined( 'ABSPATH' ) || exit;

final class TransparencyAccess {

	/**
	 * Build the access object for this site. Kept as a named constructor
	 * so the admin page stays free of construction details.
	 */
	public static function for_site(): self {
		return new self();
	}

	/** Basic access (effective config + recent events + export): always on. */
	public function basic(): bool {
		return true;
	}

	/**
	 * Deep access (full filterable log + per-event detail).
	 */
	public function deep(): bool {
		$deep = true;
		return $deep;
	}
}
