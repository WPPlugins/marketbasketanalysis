<?php
/**
 * Per-site monthly LLM token budget for the rationale generator.
 *
 * Ported from packages/shopify/app/services/rationale/budget.server.ts
 * (#12 Phase 2A, multi-platform parity).
 *
 * Caps unbounded LLM spend by summing token usage in the current UTC
 * calendar month across rationale_usage_event rows and short-circuiting
 * to the fallback library once the month's usage reaches the budget.
 *
 * The budget protects the merchant's own AI provider bill (rationales are
 * generated with their own Anthropic / OpenAI key). The merchant sets it
 * under MBA Settings, AI (OPT_MONTHLY_TOKEN_BUDGET); 0 means no monthly
 * limit.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Rationale;

use MarketBasketAnalysis\WooCommerce\Observability\Logger;

defined( 'ABSPATH' ) || exit;

final class Budget {

	/** Merchant-set monthly token budget for storefront rationales (0 = no limit). */
	public const OPT_MONTHLY_TOKEN_BUDGET = 'mbawoo_rationale_monthly_token_budget';

	/** Budget a fresh install starts with. */
	public const DEFAULT_MONTHLY_TOKEN_BUDGET = 100_000;

	private Logger $logger;

	public function __construct(
		private readonly \wpdb $wpdb,
		?Logger $logger = null
	) {
		// Default to a real Logger so existing call sites that did
		// `new Budget( $wpdb )` keep working; tests can inject a stub.
		$this->logger = $logger ?? new Logger();
	}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_rationale_usage_event';
	}

	/**
	 * Sum tokens_in + tokens_out from rows in the current UTC month.
	 * Cache-hit rows record tokens_in/out = 0 so they never inflate.
	 */
	public function get_monthly_token_usage( ?int $now_ts = null ): int {
		$now_ts = $now_ts ?? time();
		$start  = gmdate( 'Y-m-01 00:00:00', $now_ts );

		$total = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COALESCE(SUM(tokens_in) + SUM(tokens_out), 0)
				 FROM {$this->table()}
				 WHERE generated_at >= %s",
				$start
			)
		);
		return (int) ( $total ?? 0 );
	}

	/**
	 * The month's token budget, from the merchant's setting.
	 */
	public function get_monthly_token_cap(): int {
		return self::cap_for_budget( (int) get_option( self::OPT_MONTHLY_TOKEN_BUDGET, self::DEFAULT_MONTHLY_TOKEN_BUDGET ) );
	}

	/**
	 * Pure budget -> cap mapping. A budget of 0 (or less) means no monthly
	 * limit. Exposed for unit tests.
	 */
	public static function cap_for_budget( int $budget ): int {
		return $budget > 0 ? $budget : PHP_INT_MAX;
	}

	/**
	 * Top-level check used by the REST controller before invoking the
	 * LLM. True => generator should fall through to the library.
	 */
	public function is_budget_exceeded( ?int $now_ts = null ): bool {
		$usage = $this->get_monthly_token_usage( $now_ts );
		$cap   = $this->get_monthly_token_cap();
		return $usage >= $cap;
	}

	/**
	 * Persist one usage event row. Failures are swallowed so a usage
	 * write failure never blocks the rationale path.
	 */
	public function record_usage(
		int $product_a_id,
		int $product_b_id,
		int $tokens_in,
		int $tokens_out,
		string $model,
		bool $from_cache
	): void {
		$ok = $this->wpdb->insert(
			$this->table(),
			array(
				'product_a_id' => $product_a_id,
				'product_b_id' => $product_b_id,
				'tokens_in'    => $tokens_in,
				'tokens_out'   => $tokens_out,
				'model'        => $model,
				'from_cache'   => $from_cache ? 1 : 0,
				'generated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%d', '%d', '%s', '%d', '%s' )
		);
		if ( false === $ok ) {
			// WP.org compliance forbids error_log(); route through
			// the injected Logger so the failure surfaces in
			// WC > Status > Logs (source = marketbasketanalysis).
			$this->logger->error(
				'rationale_budget.record_usage_failed',
				array( 'wpdb_error' => (string) $this->wpdb->last_error )
			);
		}
	}

	/**
	 * Cheap token approximation when the LLM client doesn't surface
	 * real counts. ~4 chars per token; ceil so a short string > 0.
	 */
	public static function approximate_tokens( string $text ): int {
		if ( $text === '' ) {
			return 0;
		}
		return (int) ceil( mb_strlen( $text ) / 4 );
	}
}
