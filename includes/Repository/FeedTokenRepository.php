<?php
/**
 * Repository for the mbawoo_feed_tokens table.
 *
 * Mirrors the Shopify backend's `feedToken.server.ts` shape but in
 * PHP/wpdb. Tokens are stored as SHA-256 hashes; the plaintext is
 * shown once at creation and never recoverable.
 *
 * Token format: `<feed_type>_<32 random bytes encoded as base62>`. The
 * prefix mirrors the common provider token format so the role
 * of any leaked token is obvious in logs and git-greps. Three feed
 * types share one table here (vs the two-tables split on Shopify)
 * because WP merchants tend to manage all three feeds from one admin
 * page and the prefix already disambiguates the row.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Repository;

defined( 'ABSPATH' ) || exit;

final class FeedTokenRepository {

	public const FEED_GMC    = 'gmc';
	public const FEED_META   = 'meta';
	public const FEED_TIKTOK = 'tiktok';

	/**
	 * Whitelist of feed-type slugs accepted by mint/resolve/revoke.
	 * Keeps SQL injection surface minimal: an unknown slug bounces
	 * before we even look at the database.
	 *
	 * @var string[]
	 */
	public const ALLOWED_FEED_TYPES = array(
		self::FEED_GMC,
		self::FEED_META,
		self::FEED_TIKTOK,
	);

	private const TOKEN_RANDOM_BYTES = 32;
	private const PREFIX_DISPLAY_LEN = 13;

	public function __construct(
		private readonly \wpdb $wpdb
	) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_feed_tokens';
	}

	public static function is_valid_feed_type( string $feed_type ): bool {
		return in_array( $feed_type, self::ALLOWED_FEED_TYPES, true );
	}

	/**
	 * Mint a new token for the given feed type. Revokes any currently
	 * active token for the same feed type first, so the UNIQUE
	 * (feed_type, revoked_at IS NULL) invariant is preserved without
	 * needing the caller to coordinate.
	 *
	 * Returns the plaintext token + display prefix. The plaintext is
	 * NEVER persisted; the caller MUST surface it to the merchant
	 * immediately. Subsequent admin page loads can show only the
	 * prefix.
	 *
	 * @return array{plaintext: string, prefix: string, token_id: int}|null
	 *         Null on failure (e.g. invalid feed_type, db error).
	 */
	public function mint( string $feed_type ): ?array {
		if ( ! self::is_valid_feed_type( $feed_type ) ) {
			return null;
		}

		// Revoke any currently active row first so the unique index
		// holds. Best-effort: even if no active row exists, the update
		// is a no-op.
		$this->revoke_active( $feed_type );

		$random    = function_exists( 'random_bytes' )
			? random_bytes( self::TOKEN_RANDOM_BYTES )
			: openssl_random_pseudo_bytes( self::TOKEN_RANDOM_BYTES );
		$body      = self::to_base62( $random );
		$plaintext = $feed_type . '_' . $body;
		$hash      = hash( 'sha256', $plaintext );
		$prefix    = substr( $plaintext, 0, self::PREFIX_DISPLAY_LEN );

		$inserted = $this->wpdb->insert(
			$this->table(),
			array(
				'feed_type'       => $feed_type,
				'token_hash'      => $hash,
				'token_prefix'    => $prefix,
				'last_fetched_at' => null,
				'revoked_at'      => null,
				'created_at'      => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( $inserted === false ) {
			return null;
		}

		return array(
			'plaintext' => $plaintext,
			'prefix'    => $prefix,
			'token_id'  => (int) $this->wpdb->insert_id,
		);
	}

	/**
	 * Validate a plaintext token. Returns the row's token_id on
	 * success, or null on bad/missing/revoked token. Stamps
	 * last_fetched_at on hit so the admin heartbeat is accurate.
	 *
	 * The feed_type prefix check (e.g. "gmc_...") is enforced so a
	 * token minted for Meta can't pull the GMC feed and vice versa.
	 */
	public function resolve( string $plaintext, string $expected_feed_type ): ?int {
		if ( ! self::is_valid_feed_type( $expected_feed_type ) ) {
			return null;
		}
		if ( strncmp( $plaintext, $expected_feed_type . '_', strlen( $expected_feed_type ) + 1 ) !== 0 ) {
			return null;
		}

		$hash = hash( 'sha256', $plaintext );
		$row  = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT token_id, feed_type, revoked_at
				 FROM {$this->table()}
				 WHERE token_hash = %s
				 LIMIT 1",
				$hash
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		if ( $row['revoked_at'] !== null ) {
			return null;
		}
		if ( (string) $row['feed_type'] !== $expected_feed_type ) {
			return null;
		}

		// Heartbeat: best-effort. A failed update is a UX
		// inconvenience, not a security failure.
		$this->wpdb->update(
			$this->table(),
			array( 'last_fetched_at' => current_time( 'mysql', true ) ),
			array( 'token_id' => (int) $row['token_id'] ),
			array( '%s' ),
			array( '%d' )
		);

		return (int) $row['token_id'];
	}

	/**
	 * Revoke a specific token by id. No-op if the token is already
	 * revoked or does not exist.
	 */
	public function revoke_by_id( int $token_id ): bool {
		$now    = current_time( 'mysql', true );
		$result = $this->wpdb->update(
			$this->table(),
			array( 'revoked_at' => $now ),
			array(
				'token_id'   => $token_id,
				'revoked_at' => null,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		return is_int( $result ) && $result > 0;
	}

	/**
	 * Revoke the currently active row for the given feed type, if any.
	 * Used internally by mint() to preserve the unique index.
	 */
	public function revoke_active( string $feed_type ): bool {
		if ( ! self::is_valid_feed_type( $feed_type ) ) {
			return false;
		}
		$now    = current_time( 'mysql', true );
		$result = $this->wpdb->update(
			$this->table(),
			array( 'revoked_at' => $now ),
			array(
				'feed_type'  => $feed_type,
				'revoked_at' => null,
			),
			array( '%s' ),
			array( '%s', '%s' )
		);
		return is_int( $result ) && $result > 0;
	}

	/**
	 * Snapshot of the current active token per feed type for the
	 * admin grid. Returns one row per feed type that has an active
	 * token, plus null entries for feed types that have never been
	 * minted (so the admin can render all three rows consistently).
	 *
	 * @return array<string, array{token_id:int, feed_type:string, token_prefix:string, last_fetched_at:?string, created_at:string}|null>
	 */
	public function active_by_feed_type(): array {
		$rows = $this->wpdb->get_results(
			"SELECT token_id, feed_type, token_prefix, last_fetched_at, created_at
			 FROM {$this->table()}
			 WHERE revoked_at IS NULL",
			ARRAY_A
		);
		$out  = array_fill_keys( self::ALLOWED_FEED_TYPES, null );
		foreach ( (array) $rows as $row ) {
			$ft = (string) $row['feed_type'];
			if ( ! self::is_valid_feed_type( $ft ) ) {
				continue;
			}
			$out[ $ft ] = array(
				'token_id'        => (int) $row['token_id'],
				'feed_type'       => $ft,
				'token_prefix'    => (string) $row['token_prefix'],
				'last_fetched_at' => $row['last_fetched_at'] === null
					? null
					: (string) $row['last_fetched_at'],
				'created_at'      => (string) $row['created_at'],
			);
		}
		return $out;
	}

	/**
	 * Base62-encode a binary buffer. Same alphabet as the Shopify
	 * backend (`A-Za-z0-9`) so the token format is identical across
	 * platforms.
	 */
	private static function to_base62( string $buf ): string {
		$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		// gmp is the cleanest path; fall back to bcmath if gmp isn't
		// available. WordPress doesn't require either, but shared
		// hosts typically have at least one.
		$hex = bin2hex( $buf );
		if ( $hex === '' ) {
			return $alphabet[0];
		}
		if ( function_exists( 'gmp_init' ) ) {
			$n    = gmp_init( $hex, 16 );
			$out  = '';
			$base = gmp_init( 62 );
			while ( gmp_cmp( $n, 0 ) > 0 ) {
				$rem  = (int) gmp_intval( gmp_mod( $n, $base ) );
				$out .= $alphabet[ $rem ];
				$n    = gmp_div_q( $n, $base );
			}
			return strrev( $out );
		}
		if ( function_exists( 'bcadd' ) ) {
			// Convert hex to decimal via bcmath. Slower but available
			// on more hosts than gmp.
			$dec = '0';
			$len = strlen( $hex );
			for ( $i = 0; $i < $len; $i++ ) {
				$dec = bcadd( bcmul( $dec, '16' ), (string) hexdec( $hex[ $i ] ) );
			}
			$out = '';
			while ( bccomp( $dec, '0' ) > 0 ) {
				$rem  = (int) bcmod( $dec, '62' );
				$out .= $alphabet[ $rem ];
				$dec  = bcdiv( $dec, '62', 0 );
			}
			return strrev( $out );
		}
		// Final fallback: hex-encode. Loses density but keeps the
		// token unique + URL-safe.
		return $hex;
	}
}
