<?php
/**
 * Lightweight Sentry forwarder for the MBA WooCommerce plugin.
 *
 * Uses wp_remote_post() to send error events directly to Sentry's
 * Store API endpoint. No composer dependency, no vendor/ bloat to
 * the .zip, no SDK upgrade churn. Trade-off: missing some
 * sophisticated SDK features (auto-breadcrumbs, transactions,
 * release-tracked source maps). Fine for v0.1; can be swapped for
 * the official sentry/sentry SDK later if we get a composer
 * autoloader story.
 *
 * Opt-in via the SENTRY_DSN constant set in wp-config.php OR the
 * mbawoo_sentry_dsn wp_option. No-ops when neither is set, so the
 * plugin ships with monitoring "off" by default.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Observability;

defined( 'ABSPATH' ) || exit;

final class Sentry {

	private static ?array $parsed_dsn = null;
	private static bool $hooked       = false;

	/**
	 * The exception handler that was installed before us, captured at
	 * init() so we can chain to it (Sentry/New Relic/Bugsnag/etc.). A
	 * value of false means "no flag set yet"; null means "there was no
	 * previous handler". We re-invoke it after capturing so other APMs
	 * keep working instead of being silently displaced.
	 *
	 * @var callable|null|false
	 */
	private static $previous_exception_handler = false;

	/**
	 * Initialize. Reads the DSN, parses it once, installs shutdown +
	 * exception handlers. Idempotent against repeated calls.
	 */
	public static function init(): void {
		if ( self::$hooked ) {
			return;
		}
		$dsn = self::read_dsn();
		if ( $dsn === '' ) {
			return;
		}
		$parsed = self::parse_dsn( $dsn );
		if ( $parsed === null ) {
			return;
		}
		self::$parsed_dsn = $parsed;

		// Catch uncaught exceptions thrown by request handlers + cron
		// callbacks. WP catches fatals at the shutdown step; we
		// intercept on register_shutdown_function so we see those too.
		//
		// set_exception_handler() returns the handler it replaced. We
		// capture it and re-invoke it from handle_exception() so we
		// chain rather than displace any APM (New Relic, Bugsnag, the
		// official Sentry SDK, …) that registered before us. PHP only
		// keeps ONE active exception handler, so without this the prior
		// one would stop firing entirely.
		self::$previous_exception_handler = set_exception_handler( array( self::class, 'handle_exception' ) );
		register_shutdown_function( array( self::class, 'handle_shutdown' ) );

		self::$hooked = true;
	}

	/**
	 * Reads the DSN. Defined-constant takes precedence over wp_option
	 * so an operator can override at the deploy level without UI.
	 *
	 * Accepts both `MBAWOO_REPORTS_SENTRY_DSN` (the cross-package standard
	 * also used by the Magento module) and the legacy `MBAWOO_SENTRY_DSN`.
	 */
	private static function read_dsn(): string {
		if ( defined( 'MBAWOO_REPORTS_SENTRY_DSN' ) && is_string( MBAWOO_REPORTS_SENTRY_DSN ) ) {
			return trim( (string) MBAWOO_REPORTS_SENTRY_DSN );
		}
		if ( defined( 'MBAWOO_SENTRY_DSN' ) && is_string( MBAWOO_SENTRY_DSN ) ) {
			return trim( (string) MBAWOO_SENTRY_DSN );
		}
		$opt = get_option( 'mbawoo_sentry_dsn', '' );
		return is_string( $opt ) ? trim( $opt ) : '';
	}

	/**
	 * Parses a Sentry DSN of the form:
	 *   https://<public_key>@oXXXXX.ingest.sentry.io/<project_id>
	 * into the ingest URL + auth header components we need.
	 */
	private static function parse_dsn( string $dsn ): ?array {
		$parts = wp_parse_url( $dsn );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['user'] ) || empty( $parts['path'] ) ) {
			return null;
		}
		$project_id = ltrim( (string) $parts['path'], '/' );
		if ( $project_id === '' ) {
			return null;
		}
		$scheme         = $parts['scheme'] ?? 'https';
		$host           = $parts['host'];
		$port           = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$store_endpoint = sprintf( '%s://%s%s/api/%s/store/', $scheme, $host, $port, $project_id );
		return array(
			'public_key' => $parts['user'],
			'project_id' => $project_id,
			'endpoint'   => $store_endpoint,
		);
	}

	public static function handle_exception( \Throwable $e ): void {
		self::capture_exception( $e, array() );

		// Chain to whatever exception handler we replaced so other APMs
		// (and PHP's default last-resort logging, if there was no prior
		// handler) still run. Guard the call so a broken upstream
		// handler can't turn our capture into a fatal of its own.
		if ( is_callable( self::$previous_exception_handler ) ) {
			try {
				call_user_func( self::$previous_exception_handler, $e );
			} catch ( \Throwable $chained ) {
				// Swallow: we already captured the original; a failure in
				// the chained handler must not mask it.
				unset( $chained );
			}
		} elseif ( self::$previous_exception_handler === null ) {
			// There was no prior handler. PHP would normally log the
			// uncaught exception and exit non-zero; preserve that
			// observable behavior by re-throwing is unsafe inside a
			// handler, so emit the same error_log line PHP would.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- last-resort uncaught-exception handler; mirrors PHP's own fatal logging, not debug output.
			error_log( 'Uncaught ' . get_class( $e ) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
		}
	}

	public static function handle_shutdown(): void {
		$err = error_get_last();
		if ( ! is_array( $err ) ) {
			return;
		}
		$fatal_types = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
		if ( ( (int) ( $err['type'] ?? 0 ) & $fatal_types ) === 0 ) {
			return;
		}
		// Synthesize a Throwable-shaped payload for the Sentry event.
		self::send_event(
			array(
				'exception' => array(
					'values' => array(
						array(
							'type'       => 'FatalError',
							'value'      => (string) ( $err['message'] ?? 'fatal error' ),
							'stacktrace' => array(
								'frames' => array(
									array(
										'filename' => (string) ( $err['file'] ?? 'unknown' ),
										'lineno'   => (int) ( $err['line'] ?? 0 ),
									),
								),
							),
						),
					),
				),
				'level'     => 'fatal',
			),
			array()
		);
	}

	/**
	 * Public entry: capture an exception with optional tags + extra
	 * context. Tags are simple key/value strings filterable in the
	 * Sentry UI; extras are larger structured blobs.
	 */
	public static function capture_exception( \Throwable $e, array $context = array() ): void {
		if ( self::$parsed_dsn === null ) {
			return;
		}
		$frames = array();
		foreach ( $e->getTrace() as $frame ) {
			$frames[] = array(
				'filename' => (string) ( $frame['file'] ?? 'unknown' ),
				'lineno'   => (int) ( $frame['line'] ?? 0 ),
				'function' => (string) ( $frame['function'] ?? '' ),
				'in_app'   => isset( $frame['file'] ) && str_contains( (string) $frame['file'], '/marketbasketanalysis' ),
			);
		}
		// Sentry expects oldest-first frames; PHP gives newest-first.
		$frames = array_reverse( $frames );

		self::send_event(
			array(
				'exception' => array(
					'values' => array(
						array(
							'type'       => ( new \ReflectionClass( $e ) )->getShortName(),
							'value'      => $e->getMessage(),
							'stacktrace' => array( 'frames' => $frames ),
						),
					),
				),
				'level'     => 'error',
			),
			$context
		);
	}

	/**
	 * Common event-shaping path used by both fatal + caught paths.
	 */
	private static function send_event( array $core, array $context ): void {
		if ( self::$parsed_dsn === null ) {
			return;
		}
		$event = array_merge(
			array(
				'event_id'    => bin2hex( random_bytes( 16 ) ),
				'timestamp'   => time(),
				'platform'    => 'php',
				'logger'      => 'marketbasketanalysis',
				'server_name' => function_exists( 'gethostname' ) ? (string) gethostname() : 'unknown',
				'tags'        => array_merge(
					array(
						'plugin'  => 'marketbasketanalysis-woocommerce',
						'version' => defined( 'MBAWOO_VERSION' ) ? MBAWOO_VERSION : 'unknown',
						'wp'      => defined( 'WP_VERSION' ) ? WP_VERSION : ( $GLOBALS['wp_version'] ?? 'unknown' ),
					),
					$context['tags'] ?? array()
				),
				'extra'       => $context['extra'] ?? array(),
			),
			$core
		);

		$body = wp_json_encode( $event );
		if ( ! is_string( $body ) ) {
			return;
		}

		$auth_header = sprintf(
			'Sentry sentry_version=7, sentry_client=mbawoo-php-lite/0.1, sentry_key=%s',
			self::$parsed_dsn['public_key']
		);

		// Non-blocking so a Sentry outage doesn't slow the merchant's
		// admin response. Fire-and-forget is acceptable for error
		// telemetry; the worst case is a lost event during an
		// outage.
		wp_remote_post(
			self::$parsed_dsn['endpoint'],
			array(
				'method'   => 'POST',
				'body'     => $body,
				'headers'  => array(
					'Content-Type'  => 'application/json',
					'X-Sentry-Auth' => $auth_header,
				),
				'timeout'  => 2,
				'blocking' => false,
			)
		);
	}
}
