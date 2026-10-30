<?php
/**
 * OAuth state-token helpers.
 *
 * Each connector's "Connect" button mints a short-lived nonce stored in
 * a WordPress transient (15 minute TTL). The `state` query param shipped
 * to the provider is the transient key; the callback re-reads the
 * transient, validates the nonce + payload, and deletes it (one-shot).
 *
 * For PKCE-supporting providers (Slack, Salesforce) the payload also
 * carries the code_verifier so the callback can present it on token
 * exchange. We deliberately do NOT round-trip the verifier through
 * `state` itself the way the Shopify TS port does — WP gives us a
 * proper server-side store via transients, so we use it.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Integrations;

defined( 'ABSPATH' ) || exit;

final class OAuthState {

	/** TTL for the in-flight OAuth state — long enough for slow IDPs. */
	private const TTL_SECONDS = 900;

	private const TRANSIENT_PREFIX = 'mbawoo_reports_oauth_state_';

	/**
	 * Mint a fresh state token and persist its payload in a transient.
	 * Returns the opaque state string the caller passes to the IDP.
	 *
	 * @param string              $provider one of ConnectionRepository::PROVIDER_*
	 * @param array<string,mixed> $payload  arbitrary callback-time hints
	 */
	public static function mint( string $provider, array $payload = array() ): string {
		$nonce = bin2hex( random_bytes( 16 ) );
		$state = $provider . '.' . $nonce;
		$data  = array(
			'provider'   => $provider,
			'nonce'      => $nonce,
			'payload'    => $payload,
			'created_at' => time(),
		);
		set_transient( self::TRANSIENT_PREFIX . $state, $data, self::TTL_SECONDS );
		return $state;
	}

	/**
	 * Validate + consume a state token. Returns the original payload
	 * on success, or null when the token is unknown, expired, or for a
	 * different provider.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function consume( string $provider, string $state ): ?array {
		if ( $state === '' ) {
			return null;
		}
		$key  = self::TRANSIENT_PREFIX . $state;
		$data = get_transient( $key );
		if ( ! is_array( $data ) ) {
			return null;
		}
		delete_transient( $key );
		if ( ( $data['provider'] ?? null ) !== $provider ) {
			return null;
		}
		$payload = $data['payload'] ?? array();
		return is_array( $payload ) ? $payload : array();
	}

	/**
	 * Non-consuming check: true when $state names an outstanding (not yet
	 * consumed, not expired) state token minted for $provider. The REST
	 * permission callbacks use this to reject a callback with an unknown
	 * state before the handler runs; the handler still calls consume() so
	 * each token works exactly once.
	 */
	public static function exists( string $provider, string $state ): bool {
		if ( $state === '' || $provider === '' ) {
			return false;
		}
		// The state format is "<provider>.<32 hex chars>" (see mint()).
		if ( 1 !== preg_match( '/^[a-z]+\.[0-9a-f]{32}$/', $state ) ) {
			return false;
		}
		$data = get_transient( self::TRANSIENT_PREFIX . $state );
		if ( ! is_array( $data ) ) {
			return false;
		}
		return ( $data['provider'] ?? null ) === $provider;
	}

	/**
	 * Shared REST permission_callback body for the OAuth callback routes:
	 * true when the request's `state` is outstanding for $provider, else a
	 * 403 WP_Error. Non-consuming (see exists()).
	 */
	public static function check_callback_state( string $provider, string $state ): bool|\WP_Error {
		if ( self::exists( $provider, $state ) ) {
			return true;
		}
		return new \WP_Error(
			'mbawoo_invalid_oauth_state',
			'Unknown or expired OAuth state. Start the connection again from the plugin settings.',
			array( 'status' => 403 )
		);
	}

	/**
	 * Constant-time compare of two strings. Wraps hash_equals for the
	 * common nonce-vs-nonce pattern.
	 */
	public static function equals( string $a, string $b ): bool {
		if ( $a === '' || $b === '' ) {
			return false;
		}
		return hash_equals( $a, $b );
	}

	/**
	 * Generate a PKCE (code_verifier, code_challenge) pair (S256).
	 *
	 * @return array{0:string,1:string} [code_verifier, code_challenge]
	 */
	public static function pkce_pair(): array {
		$verifier  = self::base64url( random_bytes( 32 ) );
		$challenge = self::base64url( hash( 'sha256', $verifier, true ) );
		return array( $verifier, $challenge );
	}

	private static function base64url( string $bin ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE (RFC 7636) base64url encoding of the code challenge, not obfuscation.
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
	}
}
