<?php
/**
 * Connection persistence + token encryption for the connector subsystem.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Integrations;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Database\IntegrationConnectionTable;

/**
 * Shared by every connector's OAuth, delivery, and webhook classes
 * (the Notion connector in every build; Slack, Linear, HubSpot, and
 * Salesforce in the full build only). This class is the concrete
 * implementation: one row per (store_id, provider), tokens
 * encrypted with AES-256-GCM derived from wp_salt('secure_auth').
 *
 * Why a single repo instead of per-provider repos:
 *   - Every provider shares the same (provider, store_id) PK shape.
 *   - The encrypt/decrypt path is identical (same cipher + key).
 *   - The TS port (packages/shopify/app/services/integrations/) uses
 *     one Prisma model with a `provider` enum column for the same
 *     reason — easier to add a 4th + 5th provider later.
 *
 * Encryption:
 *   key = substr( sha256( wp_salt('secure_auth') ), 0, 32 )
 *   iv  = random_bytes(12)
 *   ct, tag = openssl_encrypt(..., AES-256-GCM)
 *   stored = bin2hex( iv || ct || tag )
 *
 * The 12-byte IV is fixed so the wire format is deterministic. Tag
 * length is the OpenSSL default (16 bytes). The wire envelope is hex
 * rather than base64 so the encoded blob is straightforward raw-byte
 * round-tripping (hex2bin / bin2hex) and the AES-256-GCM authentication
 * tag is what protects integrity — base64 would add no extra safety
 * here and is harder to test for round-trip equality.
 *
 * Wire format change: 0.9.0 ships hex envelopes. There is no legacy
 * production install; if a pre-release dev install holds older rows,
 * they will fail decryption and the merchant will be prompted to
 * re-connect the integration (one OAuth click), which is the same
 * UX path as a salt rotation.
 */
final class ConnectionRepository {

	public const PROVIDER_NOTION     = 'notion';

	private const CIPHER  = 'aes-256-gcm';
	private const IV_LEN  = 12;
	private const TAG_LEN = 16;

	/** @var \wpdb */
	private $wpdb;

	private string $table;

	public function __construct( $wpdb ) {
		$this->wpdb  = $wpdb;
		$this->table = IntegrationConnectionTable::table_name( $wpdb->prefix );
	}

	/**
	 * Upsert an install. Returns the connection_id, or 0 on failure.
	 *
	 * @param array<string,mixed> $metadata
	 */
	public function upsert(
		string $provider,
		int $store_id,
		string $external_account,
		string $access_token,
		?string $refresh_token,
		string $scope,
		?string $expires_at,
		array $metadata
	): int {
		$access_enc   = self::encrypt( $access_token );
		$refresh_enc  = $refresh_token === null ? null : self::encrypt( $refresh_token );
		$metadata_str = (string) wp_json_encode( $metadata );
		$now          = gmdate( 'Y-m-d H:i:s' );

		// Look for an existing row first; if found, update in place
		// (the UNIQUE KEY (provider, store_id) on the table guarantees
		// at most one row per pair).
		$existing_id = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT connection_id FROM {$this->table} WHERE provider = %s AND store_id = %d",
				$provider,
				$store_id
			)
		);
		if ( $existing_id > 0 ) {
			$ok = $this->wpdb->update(
				$this->table,
				array(
					'external_account'  => $external_account,
					'access_token_enc'  => $access_enc,
					'refresh_token_enc' => $refresh_enc,
					'scope'             => $scope,
					'expires_at'        => $expires_at,
					'metadata_json'     => $metadata_str,
					'updated_at'        => $now,
				),
				array( 'connection_id' => $existing_id ),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
			return $ok === false ? 0 : $existing_id;
		}

		$ok = $this->wpdb->insert(
			$this->table,
			array(
				'provider'          => $provider,
				'store_id'          => $store_id,
				'external_account'  => $external_account,
				'access_token_enc'  => $access_enc,
				'refresh_token_enc' => $refresh_enc,
				'scope'             => $scope,
				'expires_at'        => $expires_at,
				'metadata_json'     => $metadata_str,
				'created_at'        => $now,
				'updated_at'        => $now,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( $ok === false ) {
			return 0;
		}
		return (int) $this->wpdb->insert_id;
	}

	/** @return array<string,mixed>|null */
	public function find_by_provider_store( string $provider, int $store_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE provider = %s AND store_id = %d",
				$provider,
				$store_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	public function delete( string $provider, int $store_id ): bool {
		$count = $this->wpdb->delete(
			$this->table,
			array(
				'provider' => $provider,
				'store_id' => $store_id,
			),
			array( '%s', '%d' )
		);
		return $count !== false && (int) $count > 0;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function list_for_admin( int $store_id = 0 ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT connection_id, provider, external_account, scope, created_at, updated_at, expires_at
                 FROM {$this->table} WHERE store_id = %d",
				$store_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public function metadata( array $row ): array {
		$raw = $row['metadata_json'] ?? '';
		if ( ! is_string( $raw ) || $raw === '' ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Decrypt the access token. Returns null if the row is missing the
	 * field or the ciphertext is corrupt.
	 *
	 * @param array<string,mixed> $row
	 */
	public function decrypt_access( array $row ): ?string {
		$ct = isset( $row['access_token_enc'] ) ? (string) $row['access_token_enc'] : '';
		return $ct === '' ? null : self::decrypt( $ct );
	}

	/**
	 * @param array<string,mixed> $row
	 */
	public function decrypt_refresh( array $row ): ?string {
		$ct = $row['refresh_token_enc'] ?? null;
		if ( ! is_string( $ct ) || $ct === '' ) {
			return null;
		}
		return self::decrypt( $ct );
	}

	// --- crypto ---

	public static function encrypt( string $plaintext ): string {
		$key = self::derive_key();
		$iv  = random_bytes( self::IV_LEN );
		$tag = '';
		$ct  = openssl_encrypt( $plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN );
		if ( $ct === false ) {
			// Never raise — if encryption fails we return an empty
			// string so the caller's WP_Error path runs.
			return '';
		}
		return bin2hex( $iv . $ct . $tag );
	}

	public static function decrypt( string $blob ): ?string {
		if ( $blob === '' || ! ctype_xdigit( $blob ) || ( strlen( $blob ) % 2 ) !== 0 ) {
			return null;
		}
		$raw = @hex2bin( $blob );
		if ( $raw === false || strlen( $raw ) < self::IV_LEN + self::TAG_LEN + 1 ) {
			return null;
		}
		$iv  = substr( $raw, 0, self::IV_LEN );
		$tag = substr( $raw, -self::TAG_LEN );
		$ct  = substr( $raw, self::IV_LEN, strlen( $raw ) - self::IV_LEN - self::TAG_LEN );
		$key = self::derive_key();
		$pt  = openssl_decrypt( $ct, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag );
		return $pt === false ? null : $pt;
	}

	private static function derive_key(): string {
		$salt = function_exists( 'wp_salt' ) ? (string) wp_salt( 'secure_auth' ) : 'mbawoo-default-salt';
		if ( $salt === '' ) {
			$salt = defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : 'mbawoo-default-salt';
		}
		return substr( hash( 'sha256', $salt, true ), 0, 32 );
	}
}
