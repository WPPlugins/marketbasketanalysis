<?php
/**
 * HTTP wrapper around the MBA hosted backend.
 *
 * Single-purpose POST helper used by the hosted mining/scoring clients
 * (HostedHuiClient and friends). Reads the merchant's MBA license key
 * from the same wp_options slot LicenseGate validates against
 * (`mbawoo_pro_license_key`) and sends it as a Bearer token so the
 * backend can rate-limit + audit per-shop.
 *
 * Why a separate class rather than inlining wp_remote_post in
 * HostedHuiClient: every future hosted endpoint (ATC predictions,
 * shopper-level recos, etc.) wants the same auth header + base URL +
 * tolerant failure mode. Centralizing it here keeps the call sites
 * thin and matches the orocommerce package's HostedClient/
 * HostedHuiClient split — same pattern, ported file-for-file.
 *
 * Failure mode: every error returns null. Callers fall back to
 * whatever default they had before (in HostedHuiClient's case, that
 * means returning null so the JobRunner can fall back to the local
 * FpGrowthEngine). The plugin should never 5xx a merchant request
 * because the MBA backend was briefly unreachable.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Mining;

defined( 'ABSPATH' ) || exit;

/**
 * Not declared `final` so the manual-runner test suite
 * (tests/Mining/HostedHuiClientTest.php) can subclass it for a network-
 * free stub. The orocommerce port is `final` but uses PHPUnit's mock
 * generator (which bypasses `final` via reflection); the WC plugin
 * tests don't pull in PHPUnit, so subclassing is the cheap escape.
 */
class HostedClient {

	/**
	 * Default backend base URL. Overridable via the
	 * `mbawoo_hosted_api_base_url` filter so staging / self-hosted
	 * installs can point at their own backend without code changes.
	 * Mirrors the override hook on LicenseGate::endpoint().
	 */
	private const DEFAULT_BASE_URL = 'https://app.marketbasketanalysis.com';

	private const REQUEST_TIMEOUT_SECONDS = 30;

	/**
	 * POST a JSON payload to a hosted endpoint and return the decoded
	 * response. Returns null on any failure (missing key, transport
	 * error, non-2xx, malformed JSON) — callers must treat null as
	 * "no data, fall back".
	 *
	 * @param string               $path    Path under the API base, e.g. "api/v1/hosted/hui-mine".
	 * @param array<string, mixed> $payload JSON body to send.
	 *
	 * @return array<string, mixed>|null
	 */
	public function post( string $path, array $payload ): ?array {
		$key = $this->resolve_license_key();
		if ( $key === '' ) {
			// No license key configured — caller will fall back to
			// the local engine. Don't log: this is the normal free-
			// tier path and would generate noise on every cron tick.
			return null;
		}

		$url = $this->endpoint( $path );

		try {
			$body = wp_json_encode( $payload, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			$this->log_warning( 'MBA hosted POST: payload encode failed', $path, $e->getMessage() );
			return null;
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => self::REQUEST_TIMEOUT_SECONDS,
				'headers' => array(
					'Authorization'  => 'Bearer ' . $key,
					'Content-Type'   => 'application/json',
					'Accept'         => 'application/json',
					'X-MBA-Plugin'   => 'marketbasketanalysis-woocommerce/' . ( defined( 'MBAWOO_VERSION' ) ? MBAWOO_VERSION : '0.0.0' ),
					'X-MBA-Site-URL' => site_url(),
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log_warning( 'MBA hosted POST: transport error', $path, $response->get_error_message() );
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			$this->log_warning( 'MBA hosted POST: non-2xx', $path, 'HTTP ' . $code );
			return null;
		}

		$raw = (string) wp_remote_retrieve_body( $response );
		try {
			$decoded = json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			$this->log_warning( 'MBA hosted POST: malformed JSON', $path, $e->getMessage() );
			return null;
		}

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Send one request to a hosted endpoint and return its HTTP status and
	 * decoded body, whatever the status. post() hides everything that is
	 * not a 2xx; the managed AI endpoints answer 402, 429 and 503 with a
	 * JSON body the caller has to read, so they use this.
	 *
	 * Sends nothing and returns status 0 when no licence key is stored:
	 * a store that has not connected MBA Plus never contacts the backend.
	 *
	 * @param string                    $method  GET or POST.
	 * @param string                    $path    Path under the API base, e.g. "api/v1/ai/usage".
	 * @param array<string, mixed>|null $payload JSON body for a POST.
	 *
	 * @return array{status:int, body:array<string, mixed>|null}
	 */
	public function request( string $method, string $path, ?array $payload = null ): array {
		$none = array(
			'status' => 0,
			'body'   => null,
		);
		$key  = $this->resolve_license_key();
		if ( $key === '' ) {
			return $none;
		}

		$args = array(
			'method'  => 'GET' === strtoupper( $method ) ? 'GET' : 'POST',
			'timeout' => self::REQUEST_TIMEOUT_SECONDS,
			'headers' => array(
				'Authorization'  => 'Bearer ' . $key,
				'Content-Type'   => 'application/json',
				'Accept'         => 'application/json',
				'X-MBA-Plugin'   => 'marketbasketanalysis-woocommerce/' . ( defined( 'MBAWOO_VERSION' ) ? MBAWOO_VERSION : '0.0.0' ),
				'X-MBA-Site-URL' => site_url(),
			),
		);
		if ( 'POST' === $args['method'] ) {
			try {
				$args['body'] = wp_json_encode( $payload ?? array(), JSON_THROW_ON_ERROR );
			} catch ( \JsonException $e ) {
				$this->log_warning( 'MBA hosted request: payload encode failed', $path, $e->getMessage() );
				return $none;
			}
		}

		$response = wp_remote_request( $this->endpoint( $path ), $args );
		if ( is_wp_error( $response ) ) {
			$this->log_warning( 'MBA hosted request: transport error', $path, $response->get_error_message() );
			return $none;
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			$this->log_warning( 'MBA hosted request: non-2xx', $path, 'HTTP ' . $code );
		}
		return array(
			'status' => $code,
			'body'   => is_array( $decoded ) ? $decoded : null,
		);
	}

	/** True when a licence key is stored, so a request can be sent at all. */
	public function has_key(): bool {
		return $this->resolve_license_key() !== '';
	}

	/**
	 * Read the merchant's MBA license key. Filterable for tests +
	 * advanced setups that want to source the key from a constant
	 * rather than wp_options. Mirrors the LicenseGate read path.
	 */
	private function resolve_license_key(): string {
		$key = trim( (string) get_option( 'mbawoo_pro_license_key', '' ) );
		return (string) apply_filters( 'mbawoo_hosted_api_key', $key );
	}

	/**
	 * Build the full endpoint URL. The base URL is filterable; the
	 * path is appended verbatim, so callers should pass the full
	 * `api/v1/...` path (matching the orocommerce/shopify convention).
	 */
	private function endpoint( string $path ): string {
		$base = (string) apply_filters( 'mbawoo_hosted_api_base_url', self::DEFAULT_BASE_URL );
		return rtrim( $base, '/' ) . '/' . ltrim( $path, '/' );
	}

	/**
	 * Best-effort warning log. The WC plugin doesn't carry a PSR
	 * logger through this layer (mining services are plain classes
	 * autoloaded by the spl_autoload), so we fall back to WC's logger
	 * when WooCommerce is active and silently drop otherwise. Better
	 * than `error_log` (banned in CLAUDE.md) and keeps prod noise off
	 * the PHP error log.
	 */
	private function log_warning( string $message, string $path, string $detail ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		try {
			wc_get_logger()->warning(
				$message . ' (' . $path . '): ' . $detail,
				array( 'source' => 'mbawoo-hosted' )
			);
		} catch ( \Throwable $e ) {
			// Logger isn't a hard dependency; swallow any failure
			// here so a broken logger never breaks a mining job.
			unset( $e );
		}
	}
}
