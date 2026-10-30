<?php
/**
 * Per-pair LLM rationale cache.
 *
 * Ported from packages/shopify/app/services/rationale/cache.server.ts.
 * One row per (product_a_id, product_b_id) in the table created by
 * MarketBasketAnalysis\WooCommerce\Setup\Activator (table name: <prefix>mbawoo_rationale_cache). The
 * pair is ordered as given; we do NOT alphabetise A and B because the
 * rationale is directional ("buyers of A also buy B"), so A<->B is a
 * different sentence the REST controller is responsible for keying
 * correctly.
 *
 * TTL: 30 days. expires_at is materialised at write time (not derived
 * from created_at) so a future TTL change applies only to new rows,
 * not retroactively. The read path is read-only, expired rows are
 * left in place and overwritten by the next write through put().
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Rationale;

defined( 'ABSPATH' ) || exit;

final class Cache {

	/** Mirrors RATIONALE_TTL_MS in the TS port (30 days, in seconds). */
	public const TTL_SECONDS = 30 * 24 * 60 * 60;

	public function __construct(
		private readonly \wpdb $wpdb
	) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_rationale_cache';
	}

	/**
	 * Relative-delta threshold for cache invalidation on rule shift
	 * (#12 Phase 2A parity). Either confidence or lift moving by more
	 * than this ratio (relative to the cached snapshot) triggers a
	 * regen.
	 */
	public const INVALIDATION_DELTA_RATIO = 0.15;

	/**
	 * Should the cached rationale be regenerated because the rule has
	 * shifted? Pure function -- safe to call inside the 300ms budget.
	 *
	 * @param array{rule_confidence_at_cache: ?float, rule_lift_at_cache: ?float, is_merchant_override: bool} $cached
	 */
	public static function should_invalidate(
		array $cached,
		float $current_confidence,
		float $current_lift,
		?float $threshold = null
	): bool {
		if ( $cached['is_merchant_override'] ) {
			return false; // Merchant edits are never auto-overwritten.
		}
		$threshold = $threshold ?? self::INVALIDATION_DELTA_RATIO;
		if ( null === $cached['rule_confidence_at_cache'] || null === $cached['rule_lift_at_cache'] ) {
			return false;
		}
		return self::exceeds_relative_delta( $cached['rule_confidence_at_cache'], $current_confidence, $threshold )
			|| self::exceeds_relative_delta( $cached['rule_lift_at_cache'], $current_lift, $threshold );
	}

	private static function exceeds_relative_delta( float $base, float $current, float $threshold ): bool {
		if ( 0.0 === $base ) {
			return 0.0 !== $current; // any non-zero current is an infinite shift
		}
		$delta = abs( $current - $base ) / abs( $base );
		return $delta > $threshold;
	}

	/**
	 * Cache lookup. Returns null on miss or when the row is past
	 * expiry. Expired rows are not deleted here, the next put()
	 * overwrites them via insert-or-update.
	 *
	 * Phase 2A/2B parity additions:
	 *   - $locale parameter so a pair can hold multi-locale rows.
	 *   - Returns the merchant override sentence when set.
	 *   - Returns rule_confidence_at_cache / rule_lift_at_cache so
	 *     the caller can run should_invalidate().
	 *   - merchant_blocked surfaced so the controller can short-
	 *     circuit to the fallback library without LLM round-trip.
	 *
	 * @return array{
	 *   sentence: string,
	 *   was_fallback: bool,
	 *   created_at: string,
	 *   expires_at: string,
	 *   is_merchant_override: bool,
	 *   merchant_blocked: bool,
	 *   rule_confidence_at_cache: ?float,
	 *   rule_lift_at_cache: ?float
	 * }|null
	 */
	public function get( int $product_a_id, int $product_b_id, string $locale = 'en', ?int $now_ts = null ): ?array {
		$now_ts = $now_ts ?? time();
		$now    = gmdate( 'Y-m-d H:i:s', $now_ts );

		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT sentence, was_fallback, created_at, expires_at,
				        merchant_override_sentence, merchant_blocked,
				        rule_confidence_at_cache, rule_lift_at_cache
				 FROM {$this->table()}
				 WHERE product_a_id = %d
				   AND product_b_id = %d
				   AND locale = %s
				 LIMIT 1",
				$product_a_id,
				$product_b_id,
				$locale
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		if ( strcmp( (string) $row['expires_at'], $now ) <= 0 ) {
			return null;
		}
		$override = isset( $row['merchant_override_sentence'] ) ? trim( (string) $row['merchant_override_sentence'] ) : '';
		return array(
			'sentence'                 => '' !== $override ? $override : (string) $row['sentence'],
			'was_fallback'             => (bool) (int) $row['was_fallback'],
			'created_at'               => (string) $row['created_at'],
			'expires_at'               => (string) $row['expires_at'],
			'is_merchant_override'     => '' !== $override,
			'merchant_blocked'         => (bool) (int) ( $row['merchant_blocked'] ?? 0 ),
			'rule_confidence_at_cache' => isset( $row['rule_confidence_at_cache'] ) ? (float) $row['rule_confidence_at_cache'] : null,
			'rule_lift_at_cache'       => isset( $row['rule_lift_at_cache'] ) ? (float) $row['rule_lift_at_cache'] : null,
		);
	}

	/**
	 * Cache write. Insert-or-update against the (product_a_id,
	 * product_b_id) composite primary key, overwriting any existing
	 * (possibly expired) row.
	 *
	 * was_fallback is persisted so dashboards / future debugging can
	 * distinguish "we asked the LLM and it returned this" from "we
	 * short-circuited to the fallback string" without re-running the
	 * generator.
	 *
	 * @return array{
	 *   sentence: string,
	 *   was_fallback: bool,
	 *   created_at: string,
	 *   expires_at: string
	 * }
	 */
	public function put(
		int $product_a_id,
		int $product_b_id,
		string $sentence,
		bool $was_fallback,
		string $locale = 'en',
		?float $rule_confidence = null,
		?float $rule_lift = null,
		?int $now_ts = null
	): array {
		$now_ts     = $now_ts ?? time();
		$created_at = gmdate( 'Y-m-d H:i:s', $now_ts );
		$expires_at = gmdate( 'Y-m-d H:i:s', $now_ts + self::TTL_SECONDS );

		// INSERT ... ON DUPLICATE KEY UPDATE keeps the upsert atomic
		// in a single round-trip. wpdb's insert + update split would
		// race against concurrent renders of the same PDP under load.
		//
		// Merchant flags are NEVER touched on upsert -- they are
		// managed exclusively by the admin queue page, so a public
		// regen must not clear a Block or an Edit.
		$this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$this->table()}
					(product_a_id, product_b_id, locale, sentence, was_fallback,
					 rule_confidence_at_cache, rule_lift_at_cache,
					 created_at, expires_at)
				 VALUES (%d, %d, %s, %s, %d, %s, %s, %s, %s)
				 ON DUPLICATE KEY UPDATE
					sentence                 = VALUES(sentence),
					was_fallback             = VALUES(was_fallback),
					rule_confidence_at_cache = VALUES(rule_confidence_at_cache),
					rule_lift_at_cache       = VALUES(rule_lift_at_cache),
					created_at               = VALUES(created_at),
					expires_at               = VALUES(expires_at)",
				$product_a_id,
				$product_b_id,
				$locale,
				$sentence,
				$was_fallback ? 1 : 0,
				null === $rule_confidence ? null : (string) $rule_confidence,
				null === $rule_lift ? null : (string) $rule_lift,
				$created_at,
				$expires_at
			)
		);

		return array(
			'sentence'                 => $sentence,
			'was_fallback'             => $was_fallback,
			'created_at'               => $created_at,
			'expires_at'               => $expires_at,
			'is_merchant_override'     => false,
			'merchant_blocked'         => false,
			'rule_confidence_at_cache' => $rule_confidence,
			'rule_lift_at_cache'       => $rule_lift,
		);
	}

	/**
	 * Merchant queue actions. Block, edit, and approve all run via
	 * direct UPDATE rather than the public put() so the merchant
	 * flags never get cleared by a public regen.
	 */
	public function set_merchant_blocked( int $product_a_id, int $product_b_id, string $locale, bool $blocked ): void {
		$this->wpdb->update(
			$this->table(),
			array( 'merchant_blocked' => $blocked ? 1 : 0 ),
			array(
				'product_a_id' => $product_a_id,
				'product_b_id' => $product_b_id,
				'locale'       => $locale,
			),
			array( '%d' ),
			array( '%d', '%d', '%s' )
		);
	}

	public function set_merchant_override( int $product_a_id, int $product_b_id, string $locale, ?string $sentence ): void {
		$this->wpdb->update(
			$this->table(),
			array( 'merchant_override_sentence' => $sentence ),
			array(
				'product_a_id' => $product_a_id,
				'product_b_id' => $product_b_id,
				'locale'       => $locale,
			),
			array( '%s' ),
			array( '%d', '%d', '%s' )
		);
	}
}
