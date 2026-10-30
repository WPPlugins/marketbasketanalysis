<?php
/**
 * Tiny injectable logger that wraps `wc_get_logger()`.
 *
 * Why this exists:
 *
 *   The plugin's coding standards (and the WP.org review pattern in
 *   `tools/wporg-compliance.sh`) forbid `error_log()`, `var_dump()`,
 *   `print_r()`, and bare `echo` outside templates. WooCommerce's
 *   own `wc_get_logger()` is the canonical replacement — it routes
 *   to wp-content/uploads/wc-logs/, respects WP_DEBUG, and lets
 *   merchants page log output from WC > Status > Logs. But calling
 *   `wc_get_logger()` directly from every class:
 *     - assumes WC is loaded (breaks unit tests bootstrapped
 *       without a full WC fixture)
 *     - is awkward to stub when asserting "we logged this error"
 *     - leaks the "marketbasketanalysis" source string everywhere
 *
 * This class fixes all three: inject it via the constructor, mock
 * it in tests, and call `error()` / `warning()` / `info()` with the
 * source already bound. Sentry forwarding (Observability\Sentry)
 * stays untouched — it's an event-capture channel, not a log
 * destination, and is configured independently.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Observability;

defined( 'ABSPATH' ) || exit;

final class Logger {

	private const SOURCE = 'marketbasketanalysis';

	public function error( string $message, array $context = array() ): void {
		$this->log( 'error', $message, $context );
	}

	public function warning( string $message, array $context = array() ): void {
		$this->log( 'warning', $message, $context );
	}

	public function info( string $message, array $context = array() ): void {
		$this->log( 'info', $message, $context );
	}

	public function debug( string $message, array $context = array() ): void {
		$this->log( 'debug', $message, $context );
	}

	private function log( string $level, string $message, array $context ): void {
		// Tests + early-boot paths don't have WC loaded. Bail
		// silently rather than crash. This matches the guard that
		// was duplicated across every previous call site.
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		\wc_get_logger()->log(
			$level,
			$message,
			array_merge( array( 'source' => self::SOURCE ), $context )
		);
	}
}
