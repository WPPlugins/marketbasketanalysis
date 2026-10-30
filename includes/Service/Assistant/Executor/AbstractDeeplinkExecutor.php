<?php
/**
 * Shared "draft a deeplink, never mutate" base class.
 *
 * Every Wave-2 executor in this directory follows the same shape:
 *   - validate the payload (returns a WP_Error-style fail if missing);
 *   - build a wp-admin deeplink with the payload encoded as query args;
 *   - return { ok, summary, url, detail }.
 *
 * Sharing this base keeps the per-arm files short + ensures the
 * payload validation / deeplink encoding is consistent across arms.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

abstract class AbstractDeeplinkExecutor implements ActionExecutorInterface {

	/**
	 * Build a wp-admin deeplink for this executor's action.
	 *
	 * @param string               $page  Admin page slug (e.g. mbawoo-pricing).
	 * @param array<string,string> $args  Pre-stringified query args.
	 */
	final protected function admin_link( string $page, array $args = array() ): string {
		$base = admin_url( 'admin.php?page=' . rawurlencode( $page ) );
		if ( $args === array() ) {
			return $base;
		}
		$pairs = array();
		foreach ( $args as $k => $v ) {
			$pairs[] = rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
		}
		return $base . '&' . implode( '&', $pairs );
	}

	/**
	 * Ergonomic failure return value. Keeps the call-site one-liner.
	 *
	 * @return array{ok:false, summary:string, error:string}
	 */
	final protected function fail( string $message ): array {
		return array(
			'ok'      => false,
			'summary' => $message,
			'error'   => $message,
		);
	}

	/**
	 * Validate that every required key is present + non-empty in the
	 * payload. Returns the missing-key error message, or null when the
	 * payload is well-formed.
	 *
	 * @param array<string,mixed> $params
	 * @param string[]            $required
	 */
	final protected function missing_required( array $params, array $required ): ?string {
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $params ) ) {
				return sprintf( 'Missing required action_params.%s', $key );
			}
			$value = $params[ $key ];
			if ( is_string( $value ) && trim( $value ) === '' ) {
				return sprintf( 'Empty action_params.%s', $key );
			}
			if ( $value === null ) {
				return sprintf( 'Null action_params.%s', $key );
			}
		}
		return null;
	}
}
