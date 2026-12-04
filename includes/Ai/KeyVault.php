<?php
/**
 * Encryption at rest for the merchant's own AI provider keys.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * The Anthropic and OpenAI keys a merchant enters are stored in wp_options.
 * They are stored encrypted, so a database dump or an options export does
 * not hand out a working provider key.
 *
 * The encryption key is derived from this site's WordPress salts
 * (wp_salt), which live in wp-config.php and not in the database. A stored
 * value is one of:
 *
 *   mbawoo:v1:s:<hex>  libsodium secretbox (XSalsa20-Poly1305), nonce first.
 *                      Available on every supported WordPress, which ships
 *                      a sodium polyfill.
 *   mbawoo:v1:o:<hex>  OpenSSL AES-256-GCM (iv, tag, ciphertext), used only
 *                      when the sodium functions are missing.
 *   anything else      a legacy plain value from before encryption existed.
 *                      It still reads, and Setup\Activator rewrites it
 *                      encrypted on upgrade.
 *
 * When neither library exists the value is stored as it was entered: there
 * is nothing safe to encrypt it with, and losing the key would be worse.
 *
 * A value that no longer decrypts (the site's salts were rotated, or the
 * database moved to a site with different salts) reads as empty, so the AI
 * feature reports "no key" and the merchant enters the key again.
 *
 * Hex, not base64, on purpose: it needs no decoding function that the
 * WordPress.org scanners flag.
 */
final class KeyVault {

	private const PREFIX         = 'mbawoo:v1:';
	private const PREFIX_SODIUM  = 'mbawoo:v1:s:';
	private const PREFIX_OPENSSL = 'mbawoo:v1:o:';
	private const OPENSSL_CIPHER = 'aes-256-gcm';

	/** The option names that hold a provider key. */
	public const KEY_OPTIONS = array(
		'mbawoo_ai_anthropic_api_key',
		'mbawoo_ai_openai_api_key',
	);

	/** True when the stored value is already in an encrypted form. */
	public static function is_encrypted( string $stored ): bool {
		return str_starts_with( $stored, self::PREFIX );
	}

	/**
	 * Encrypt a plain key for storage. An empty value stays empty and a
	 * value that is already encrypted is returned as is, so encrypting
	 * twice is harmless.
	 */
	public static function encrypt( string $plain ): string {
		$plain = trim( $plain );
		if ( $plain === '' || self::is_encrypted( $plain ) ) {
			return $plain;
		}
		try {
			if ( function_exists( 'sodium_crypto_secretbox' ) ) {
				$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				return self::PREFIX_SODIUM . bin2hex( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::secret() ) );
			}
			if ( function_exists( 'openssl_encrypt' ) ) {
				$iv     = random_bytes( 12 );
				$tag    = '';
				$cipher = openssl_encrypt( $plain, self::OPENSSL_CIPHER, self::secret(), OPENSSL_RAW_DATA, $iv, $tag );
				if ( is_string( $cipher ) && strlen( (string) $tag ) === 16 ) {
					return self::PREFIX_OPENSSL . bin2hex( $iv . $tag . $cipher );
				}
			}
		} catch ( \Throwable $e ) {
			return $plain;
		}
		return $plain;
	}

	/**
	 * The plain key behind a stored value: the decrypted key, the value
	 * itself when it is a legacy plain value, or '' when it cannot be
	 * decrypted.
	 */
	public static function decrypt( string $stored ): string {
		$stored = trim( $stored );
		if ( $stored === '' || ! self::is_encrypted( $stored ) ) {
			return $stored;
		}
		try {
			if ( str_starts_with( $stored, self::PREFIX_SODIUM ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
				$raw = self::unhex( substr( $stored, strlen( self::PREFIX_SODIUM ) ) );
				if ( strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
					return '';
				}
				$plain = sodium_crypto_secretbox_open(
					substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
					substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
					self::secret()
				);
				return is_string( $plain ) ? $plain : '';
			}
			if ( str_starts_with( $stored, self::PREFIX_OPENSSL ) && function_exists( 'openssl_decrypt' ) ) {
				$raw = self::unhex( substr( $stored, strlen( self::PREFIX_OPENSSL ) ) );
				if ( strlen( $raw ) <= 28 ) {
					return '';
				}
				$plain = openssl_decrypt( substr( $raw, 28 ), self::OPENSSL_CIPHER, self::secret(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
				return is_string( $plain ) ? $plain : '';
			}
		} catch ( \Throwable $e ) {
			return '';
		}
		return '';
	}

	/** The plain key stored in one option, or '' when there is none. */
	public static function read( string $option ): string {
		return self::decrypt( (string) get_option( $option, '' ) );
	}

	/**
	 * What a settings screen may show for a stored key: bullets and the
	 * last four characters, never the key. '' when no key is stored.
	 */
	public static function masked( string $option ): string {
		$plain = self::read( $option );
		if ( $plain === '' ) {
			return '';
		}
		$tail = strlen( $plain ) > 8 ? substr( $plain, -4 ) : '';
		return str_repeat( '*', 8 ) . $tail;
	}

	/**
	 * Rewrite every legacy plain key as an encrypted value. Returns how
	 * many options were rewritten. Safe to run more than once.
	 */
	public static function migrate_stored_keys(): int {
		$migrated = 0;
		foreach ( self::KEY_OPTIONS as $option ) {
			$stored = trim( (string) get_option( $option, '' ) );
			if ( $stored === '' || self::is_encrypted( $stored ) ) {
				continue;
			}
			$encrypted = self::encrypt( $stored );
			if ( $encrypted !== $stored && self::decrypt( $encrypted ) === $stored ) {
				update_option( $option, $encrypted );
				++$migrated;
			}
		}
		return $migrated;
	}

	/** 32 bytes derived from this site's salts. */
	private static function secret(): string {
		$salt = function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : '';
		return hash( 'sha256', 'mbawoo-ai-key-vault|' . $salt, true );
	}

	/** Decode hex without warnings; '' for anything that is not hex. */
	private static function unhex( string $hex ): string {
		if ( $hex === '' || strlen( $hex ) % 2 !== 0 || ! ctype_xdigit( $hex ) ) {
			return '';
		}
		$raw = hex2bin( $hex );
		return is_string( $raw ) ? $raw : '';
	}
}
