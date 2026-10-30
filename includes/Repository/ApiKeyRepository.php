<?php
/**
 * Repository for the mbawoo_api_keys table.
 *
 * Bearer credentials for the agent / MCP REST surface
 * (/recommendations, /substitutions, /customers/.../reorder-predictions).
 * Distinct from mbawoo_feed_tokens (scheduled-fetcher URL tokens) — see
 * FeedTokenRepository for why the two stay separated.
 *
 * Keys are stored as SHA-256 hashes; the plaintext is shown once at
 * creation and never recoverable. Key format mirrors the Shopify
 * backend: `mba_live_<base62(random)>` so the role of any leaked token
 * is obvious in logs and git-greps.
 *
 * SCOPES
 * ------
 * `scopes` is a comma-separated capability list stored on the row. The
 * privileged customer-PII routes (customers/*) require the
 * `customer_data` scope; a key without it is rejected with 403. This is
 * the fix for the IDOR over customer purchase history: a plain
 * store-level key can no longer enumerate customer_id=1,2,3,...
 *
 * Fail-safe default: newly minted keys get NO scopes unless explicitly
 * requested, and keys that existed before the scopes column was added
 * (dbDelta backfills them to '') have NO scopes. Admins must
 * deliberately grant `customer_data` via
 * `wp mbawoo api-key grant-scope <id> customer_data`.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Repository;

defined( 'ABSPATH' ) || exit;

final class ApiKeyRepository {

	/**
	 * Privileged scope guarding the per-customer PII routes. A key must
	 * carry this scope to read another account's reorder predictions /
	 * purchase history.
	 */
	public const SCOPE_CUSTOMER_DATA = 'customer_data';

	/**
	 * Whitelist of grantable scope slugs. Anything outside this list is
	 * rejected at mint / grant time so we never persist a typo'd scope
	 * that would silently never match.
	 *
	 * @var string[]
	 */
	public const ALLOWED_SCOPES = array(
		self::SCOPE_CUSTOMER_DATA,
	);

	private const KEY_RANDOM_BYTES   = 32;
	private const KEY_PREFIX_PLAIN   = 'mba_live_';
	private const PREFIX_DISPLAY_LEN = 16;

	public function __construct(
		private readonly \wpdb $wpdb
	) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_api_keys';
	}

	public static function is_valid_scope( string $scope ): bool {
		return in_array( $scope, self::ALLOWED_SCOPES, true );
	}

	/**
	 * Normalize an arbitrary scope list to the canonical stored form:
	 * a deduped, validated, comma-separated string with no whitespace.
	 * Unknown scopes are dropped (fail-safe — never persist a scope we
	 * don't enforce).
	 *
	 * @param string[] $scopes
	 */
	public static function normalize_scopes( array $scopes ): string {
		$clean = array();
		foreach ( $scopes as $scope ) {
			$scope = strtolower( trim( (string) $scope ) );
			if ( $scope !== '' && self::is_valid_scope( $scope ) && ! in_array( $scope, $clean, true ) ) {
				$clean[] = $scope;
			}
		}
		return implode( ',', $clean );
	}

	/**
	 * Parse a stored scopes string back into a list.
	 *
	 * @return string[]
	 */
	public static function parse_scopes( string $stored ): array {
		if ( trim( $stored ) === '' ) {
			return array();
		}
		$out = array();
		foreach ( explode( ',', $stored ) as $scope ) {
			$scope = strtolower( trim( $scope ) );
			if ( $scope !== '' ) {
				$out[] = $scope;
			}
		}
		return $out;
	}

	/**
	 * Mint a new API key.
	 *
	 * @param string   $label  Human-friendly label for the admin grid.
	 * @param string[] $scopes Optional scopes to grant at creation.
	 *                         Defaults to none (fail-safe).
	 *
	 * @return array{plaintext: string, prefix: string, key_id: int, scopes: string}|null
	 *         Null on db failure. The plaintext is NEVER persisted; the
	 *         caller MUST surface it immediately.
	 */
	public function mint( string $label, array $scopes = array() ): ?array {
		$random    = function_exists( 'random_bytes' )
			? random_bytes( self::KEY_RANDOM_BYTES )
			: openssl_random_pseudo_bytes( self::KEY_RANDOM_BYTES );
		$body      = self::to_base62( $random );
		$plaintext = self::KEY_PREFIX_PLAIN . $body;
		$hash      = hash( 'sha256', $plaintext );
		$prefix    = substr( $plaintext, 0, self::PREFIX_DISPLAY_LEN );
		$scope_str = self::normalize_scopes( $scopes );

		$inserted = $this->wpdb->insert(
			$this->table(),
			array(
				'label'        => $label !== '' ? $label : 'unnamed-key',
				'key_hash'     => $hash,
				'key_prefix'   => $prefix,
				'scopes'       => $scope_str,
				'last_used_at' => null,
				'revoked_at'   => null,
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( $inserted === false ) {
			return null;
		}

		return array(
			'plaintext' => $plaintext,
			'prefix'    => $prefix,
			'key_id'    => (int) $this->wpdb->insert_id,
			'scopes'    => $scope_str,
		);
	}

	/**
	 * Resolve a plaintext bearer token to its (non-revoked) row.
	 * Returns the row as an assoc array — including `scopes` so the
	 * caller can enforce per-route capability — or null on
	 * bad/missing/revoked key. Touches last_used_at on hit.
	 *
	 * @return array{key_id:int, scopes:string}|null
	 */
	public function resolve( string $plaintext ): ?array {
		if ( $plaintext === '' ) {
			return null;
		}
		$hash = hash( 'sha256', $plaintext );
		$row  = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT key_id, scopes FROM {$this->table()} WHERE key_hash = %s AND revoked_at IS NULL LIMIT 1",
				$hash
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}

		// Touch last_used_at. Best-effort, ignore failures.
		$this->wpdb->update(
			$this->table(),
			array( 'last_used_at' => current_time( 'mysql', true ) ),
			array( 'key_id' => (int) $row['key_id'] ),
			array( '%s' ),
			array( '%d' )
		);

		return array(
			'key_id' => (int) $row['key_id'],
			'scopes' => (string) ( $row['scopes'] ?? '' ),
		);
	}

	/**
	 * Whether a resolved key row carries the given scope.
	 *
	 * @param array{scopes?:string} $key_row
	 */
	public static function row_has_scope( array $key_row, string $scope ): bool {
		return in_array( $scope, self::parse_scopes( (string) ( $key_row['scopes'] ?? '' ) ), true );
	}

	/**
	 * Grant a scope to an existing key. No-op-safe: re-granting a scope
	 * the key already has just rewrites the same string. Returns the new
	 * normalized scope string, or null if the key is missing/revoked or
	 * the scope is invalid.
	 */
	public function grant_scope( int $key_id, string $scope ): ?string {
		if ( ! self::is_valid_scope( $scope ) ) {
			return null;
		}
		$current = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT scopes FROM {$this->table()} WHERE key_id = %d AND revoked_at IS NULL LIMIT 1",
				$key_id
			)
		);
		if ( $current === null ) {
			return null;
		}
		$scopes   = self::parse_scopes( (string) $current );
		$scopes[] = $scope;
		$next     = self::normalize_scopes( $scopes );

		$updated = $this->wpdb->update(
			$this->table(),
			array( 'scopes' => $next ),
			array( 'key_id' => $key_id ),
			array( '%s' ),
			array( '%d' )
		);
		if ( $updated === false ) {
			return null;
		}
		return $next;
	}

	/**
	 * Revoke a scope from an existing key. Returns the new normalized
	 * scope string, or null on a missing/revoked key.
	 */
	public function revoke_scope( int $key_id, string $scope ): ?string {
		$current = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT scopes FROM {$this->table()} WHERE key_id = %d AND revoked_at IS NULL LIMIT 1",
				$key_id
			)
		);
		if ( $current === null ) {
			return null;
		}
		$scopes = array_values(
			array_filter(
				self::parse_scopes( (string) $current ),
				static fn( string $s ): bool => $s !== $scope
			)
		);
		$next   = self::normalize_scopes( $scopes );

		$updated = $this->wpdb->update(
			$this->table(),
			array( 'scopes' => $next ),
			array( 'key_id' => $key_id ),
			array( '%s' ),
			array( '%d' )
		);
		if ( $updated === false ) {
			return null;
		}
		return $next;
	}

	/**
	 * Revoke a key entirely. No-op if already revoked / missing.
	 */
	public function revoke_by_id( int $key_id ): bool {
		$result = $this->wpdb->update(
			$this->table(),
			array( 'revoked_at' => current_time( 'mysql', true ) ),
			array(
				'key_id'     => $key_id,
				'revoked_at' => null,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		return is_int( $result ) && $result > 0;
	}

	/**
	 * List all keys for the admin grid / CLI. Plaintext is never
	 * available here — only the display prefix + metadata.
	 *
	 * @return array<int, array{key_id:int, label:string, key_prefix:string, scopes:string, last_used_at:?string, revoked_at:?string, created_at:string}>
	 */
	public function list_all(): array {
		$rows = $this->wpdb->get_results(
			"SELECT key_id, label, key_prefix, scopes, last_used_at, revoked_at, created_at
			 FROM {$this->table()}
			 ORDER BY created_at DESC",
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'key_id'       => (int) $row['key_id'],
				'label'        => (string) $row['label'],
				'key_prefix'   => (string) $row['key_prefix'],
				'scopes'       => (string) ( $row['scopes'] ?? '' ),
				'last_used_at' => $row['last_used_at'] === null ? null : (string) $row['last_used_at'],
				'revoked_at'   => $row['revoked_at'] === null ? null : (string) $row['revoked_at'],
				'created_at'   => (string) $row['created_at'],
			);
		}
		return $out;
	}

	/**
	 * Base62-encode a binary buffer. Same alphabet + fallbacks as
	 * FeedTokenRepository::to_base62 so the two token formats stay
	 * consistent across the plugin.
	 */
	private static function to_base62( string $buf ): string {
		$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		$hex      = bin2hex( $buf );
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
		return $hex;
	}
}
