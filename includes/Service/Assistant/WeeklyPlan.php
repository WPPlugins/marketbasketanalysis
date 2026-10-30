<?php
/**
 * "What should I do this week?" admin assistant — service layer.
 *
 * Ported from packages/shopify/app/services/assistant/weeklyPlan.server.ts.
 * Three layers in one file (deliberate, the wiring is obvious that way):
 *
 *   1. gather_snapshot(): reads recent mining + opportunity +
 *      substitution data and returns a typed snapshot suitable for
 *      prompt composition. Pure data fetch, no LLM.
 *   2. build_plan(): calls the merchant's configured LlmClient with the
 *      prompt built from the snapshot, parses + validates the JSON
 *      output, retries once with a stricter prompt on failure, falls
 *      back to a hardcoded plan if both attempts fail.
 *   3. get_or_generate(): 24h cache wrapper used by the admin page.
 *      Returns the cached row if fresh, otherwise regenerates and
 *      upserts.
 *
 * Validation is by hand (no Zod-equivalent on the PHP side).
 * parse_plan() rejects: invalid JSON, missing fields, wrong types,
 * action count outside [3, 5], unknown priority, or cta_link not
 * matching the admin URL prefix.
 *
 * Cache key: there is exactly one store per WC install, so the
 * persistence row uses store_id=0 as a singleton key (mirrors how
 * the rationale cache lives keyless on WC).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant;

use MarketBasketAnalysis\WooCommerce\Ai\AiClientFactory;
use MarketBasketAnalysis\WooCommerce\Ai\LlmClientInterface;

defined( 'ABSPATH' ) || exit;

final class WeeklyPlan {

	/** Time-to-live for a cached plan, in seconds. 24h. */
	public const CACHE_TTL_SECONDS = 86400;

	/** Singleton store id. WC is single-store; we still key the row. */
	public const STORE_ID = 0;

	/** Bounded snapshot sizes. Match the TS port (10 / 5 / 3 / 5). */
	private const MAX_OPPORTUNITIES = 10;
	private const MAX_BUNDLES       = 5;
	private const MAX_MARGIN_SKUS   = 3;
	private const MAX_SUBSTITUTIONS = 5;

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly ?LlmClientInterface $client = null
	) {}

	/**
	 * Read the merchant's recent operational data and assemble the
	 * snapshot the LLM will reason over.
	 *
	 * @return array<string, mixed> AssistantInputSnapshot (see PromptBuilder).
	 */
	public function gather_snapshot( ?int $now_ts = null ): array {
		$now_ts          = $now_ts ?? time();
		$thirty_days_ago = $now_ts - 30 * 86400;
		$thirty_iso      = self::mysql_datetime( $thirty_days_ago );
		$week_of         = self::iso_date_monday( $now_ts );

		$opps_table  = $this->wpdb->prefix . 'mbawoo_opportunities';
		$rules_table = $this->wpdb->prefix . 'mbawoo_rules';
		$jobs_table  = $this->wpdb->prefix . 'mbawoo_jobs';
		$subs_table  = $this->wpdb->prefix . 'mbawoo_substitutions';

		// 1. Top 10 unpushed opportunities.
		$top_opp_rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT o.opportunity_id, o.rule_id, o.action, o.score, o.estimated_profit,
				        r.antecedent_json, r.consequent_id, r.lift, r.confidence
				 FROM {$opps_table} AS o
				 INNER JOIN {$rules_table} AS r ON r.rule_id = o.rule_id
				 WHERE o.override_dismissed = 0 AND o.status != %s
				 ORDER BY o.score DESC
				 LIMIT %d",
				'approved',
				self::MAX_OPPORTUNITIES
			),
			ARRAY_A
		);
		$top_opp_rows = is_array( $top_opp_rows ) ? $top_opp_rows : array();

		// 2. Recently approved bundles (last 30 days).
		$bundle_rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT o.opportunity_id, o.rule_id, o.status, o.created_at, o.action,
				        r.consequent_id, r.lift, r.confidence
				 FROM {$opps_table} AS o
				 INNER JOIN {$rules_table} AS r ON r.rule_id = o.rule_id
				 WHERE o.status = %s
				   AND o.action = %s
				   AND o.created_at >= %s
				 ORDER BY o.created_at DESC
				 LIMIT %d",
				'approved',
				'bundle',
				$thirty_iso,
				self::MAX_BUNDLES
			),
			ARRAY_A
		);
		$bundle_rows = is_array( $bundle_rows ) ? $bundle_rows : array();

		// 3. Recent mining job count.
		$recent_mining_job_count = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$jobs_table} WHERE created_at >= %s",
				$thirty_iso
			)
		);

		// 4. Highest-margin SKUs — proxy: most-frequent consequents in
		//    active (non-dismissed) opportunities. Pull the top-100 by
		//    score and pick the 3 most-recurring consequent products.
		$consequent_rows   = $this->wpdb->get_results(
			"SELECT r.consequent_id
			 FROM {$opps_table} AS o
			 INNER JOIN {$rules_table} AS r ON r.rule_id = o.rule_id
			 WHERE o.override_dismissed = 0
			 ORDER BY o.score DESC
			 LIMIT 100",
			ARRAY_A
		);
		$consequent_rows   = is_array( $consequent_rows ) ? $consequent_rows : array();
		$consequent_counts = array();
		foreach ( $consequent_rows as $row ) {
			$id = (int) ( $row['consequent_id'] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			$consequent_counts[ $id ] = ( $consequent_counts[ $id ] ?? 0 ) + 1;
		}
		arsort( $consequent_counts, SORT_NUMERIC );
		$top_margin_ids = array_slice( array_keys( $consequent_counts ), 0, self::MAX_MARGIN_SKUS );

		// 5. Top substitution candidates (top 5 by score, latest done job).
		$latest_job_id = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT job_id FROM {$jobs_table} WHERE status = %s ORDER BY created_at DESC LIMIT 1",
				'done'
			)
		);
		$sub_rows      = array();
		if ( $latest_job_id > 0 ) {
			$sub_rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT product_id, substitute_product_id, score, reason
					 FROM {$subs_table}
					 WHERE job_id = %d
					   AND operator_status = %s
					 ORDER BY score DESC
					 LIMIT %d",
					$latest_job_id,
					\MarketBasketAnalysis\WooCommerce\Repository\SubstitutionRepository::STATUS_ACTIVE,
					self::MAX_SUBSTITUTIONS
				),
				ARRAY_A
			);
			$sub_rows = is_array( $sub_rows ) ? $sub_rows : array();
		}

		// Hydrate product titles + SKUs. Collect every product id we
		// referenced above, then run a single get_results to map them
		// to SKU/title pairs from the WC posts table.
		$product_ids = array();
		foreach ( $top_opp_rows as $r ) {
			$product_ids[ (int) $r['consequent_id'] ] = true;
			foreach ( self::decode_antecedents( $r['antecedent_json'] ?? '' ) as $aid ) {
				$product_ids[ $aid ] = true;
			}
		}
		foreach ( $bundle_rows as $r ) {
			$product_ids[ (int) $r['consequent_id'] ] = true;
		}
		foreach ( $top_margin_ids as $id ) {
			$product_ids[ $id ] = true;
		}
		foreach ( $sub_rows as $r ) {
			$product_ids[ (int) $r['product_id'] ]            = true;
			$product_ids[ (int) $r['substitute_product_id'] ] = true;
		}
		unset( $product_ids[0] );
		$product_index = $this->load_product_index( array_keys( $product_ids ) );

		// Project into the snapshot shape PromptBuilder expects.
		$top_opportunities = array();
		foreach ( $top_opp_rows as $row ) {
			$antecedent_ids  = self::decode_antecedents( $row['antecedent_json'] ?? '' );
			$antecedent_skus = array();
			foreach ( $antecedent_ids as $aid ) {
				$idx = $product_index[ $aid ] ?? null;
				if ( $idx !== null && $idx['sku'] !== '' ) {
					$antecedent_skus[] = $idx['sku'];
				}
			}
			$consequent_sku = null;
			$cid_index      = $product_index[ (int) $row['consequent_id'] ] ?? null;
			if ( $cid_index !== null && $cid_index['sku'] !== '' ) {
				$consequent_sku = $cid_index['sku'];
			}
			$top_opportunities[] = array(
				'id'                       => (int) $row['opportunity_id'],
				'rank'                     => (int) ( $row['opportunity_id'] ?? 0 ),
				'recommended_action'       => (string) ( $row['action'] ?? '' ),
				'opportunity_score'        => (float) ( $row['score'] ?? 0.0 ),
				'est_monthly_revenue_lift' => isset( $row['estimated_profit'] )
					? (float) $row['estimated_profit']
					: null,
				'antecedent_skus'          => $antecedent_skus,
				'consequent_sku'           => $consequent_sku,
			);
		}

		$recent_bundles = array();
		foreach ( $bundle_rows as $row ) {
			$cid_index        = $product_index[ (int) $row['consequent_id'] ] ?? null;
			$recent_bundles[] = array(
				'id'         => (int) $row['opportunity_id'],
				'product_id' => $cid_index !== null ? $cid_index['sku'] : (string) (int) $row['consequent_id'],
				'status'     => (string) ( $row['status'] ?? '' ),
				'created_at' => substr( (string) ( $row['created_at'] ?? '' ), 0, 10 ),
				'lift'       => isset( $row['lift'] ) ? (float) $row['lift'] : null,
				'confidence' => isset( $row['confidence'] ) ? (float) $row['confidence'] : null,
			);
		}

		$highest_margin_skus = array();
		foreach ( $top_margin_ids as $id ) {
			$idx = $product_index[ $id ] ?? null;
			if ( $idx === null || $idx['sku'] === '' ) {
				continue;
			}
			$highest_margin_skus[] = array(
				'sku'    => $idx['sku'],
				'title'  => $idx['title'] === '' ? null : $idx['title'],
				'vendor' => null,
			);
		}

		$top_substitution_candidates = array();
		foreach ( $sub_rows as $row ) {
			$a = $product_index[ (int) $row['product_id'] ] ?? null;
			$b = $product_index[ (int) $row['substitute_product_id'] ] ?? null;
			if ( $a === null || $b === null || $a['sku'] === '' || $b['sku'] === '' ) {
				continue;
			}
			$top_substitution_candidates[] = array(
				'item_sku'       => $a['sku'],
				'substitute_sku' => $b['sku'],
				'score'          => (float) ( $row['score'] ?? 0.0 ),
				'reason'         => (string) ( $row['reason'] ?? '' ),
			);
		}

		// Bet 3: B2B detection. Surfaced as `b2b_plugin` +
		// `b2b_companies` so the prompt builder can emit the optional
		// B2B section + permit the 4 B2B action types. Empty + plugin=""
		// when no B2B plugin is active; the prompt then omits the
		// section entirely and the model stays in generic mode.
		$b2b = $this->gather_b2b_section();

		return array(
			'week_of'                     => $week_of,
			'shop'                        => self::resolve_shop(),
			'top_opportunities'           => $top_opportunities,
			'recent_bundles'              => $recent_bundles,
			'recent_mining_job_count'     => $recent_mining_job_count,
			'highest_margin_skus'         => $highest_margin_skus,
			'top_substitution_candidates' => $top_substitution_candidates,
			'b2b_plugin'                  => $b2b['plugin'],
			'b2b_companies'               => $b2b['companies'],
		);
	}

	/**
	 * Detect the active B2B plugin (if any). Returns a structure even
	 * on a DTC store; an empty plugin + empty companies signals the
	 * prompt builder to omit the B2B section.
	 *
	 * Real company-aggregation work (cross-customer histogram + spend
	 * + dormancy) is delegated to CompanyHierarchyAggregator. We pull
	 * the top groups by simple meta count to bound the prompt payload.
	 *
	 * @return array{plugin: string, companies: array<int, array<string, mixed>>}
	 */
	private function gather_b2b_section(): array {
		try {
			$resolver = new \MarketBasketAnalysis\WooCommerce\Service\B2B\CompanyResolver( $this->wpdb );
			$plugin   = $resolver->detect_active_plugin();
			if ( $plugin === '' ) {
				return array(
					'plugin'    => '',
					'companies' => array(),
				);
			}
			$aggregator = new \MarketBasketAnalysis\WooCommerce\Service\B2B\CompanyHierarchyAggregator( $this->wpdb, $resolver );

			// Pull up to 5 group ids from the cache table. The cache is
			// populated lazily as customers hit the recommendation
			// paths; on a fresh install the array is empty + the
			// section degrades to "plugin detected but no groups yet".
			$cache_table = $this->wpdb->prefix . 'mbawoo_reports_b2b_company_cache';
			$group_rows  = $this->wpdb->get_col(
				$this->wpdb->prepare(
					"SELECT DISTINCT group_id FROM {$cache_table} WHERE plugin = %s ORDER BY resolved_at DESC LIMIT %d",
					$plugin,
					5
				)
			);
			$companies   = array();
			if ( is_array( $group_rows ) ) {
				foreach ( $group_rows as $group_id ) {
					$rollup      = $aggregator->aggregate_group( (string) $group_id, $plugin );
					$companies[] = array(
						'group_id'       => $rollup['group_id'],
						'customer_count' => $rollup['customer_count'],
						'total_spend'    => $rollup['total_spend'],
						'dormant_days'   => null, // computed lazily by the LLM-side prompt instructions
						'top_products'   => array_slice( $rollup['top_products'], 0, 3 ),
					);
				}
			}
			return array(
				'plugin'    => $plugin,
				'companies' => $companies,
			);
		} catch ( \Throwable $_e ) {
			// Any error degrades gracefully -- DTC plan, no B2B
			// section. We never break the assistant on a B2B plugin
			// bug.
			return array(
				'plugin'    => '',
				'companies' => array(),
			);
		}
	}

	/**
	 * Generate (without cache write) a fresh weekly plan. Retries once
	 * with a stricter prompt on parse failure; falls back to a hardcoded
	 * plan if both attempts fail or the client raises.
	 *
	 * @return array{
	 *   plan: array<string, mixed>,
	 *   is_fallback: bool
	 * }
	 */
	public function build_plan( ?int $now_ts = null ): array {
		$snapshot = $this->gather_snapshot( $now_ts );
		$week_of  = (string) ( $snapshot['week_of'] ?? self::iso_date_monday( $now_ts ?? time() ) );

		$client = $this->client;
		if ( $client === null ) {
			try {
				$client = ( new AiClientFactory() )->create();
			} catch ( \Throwable $e ) {
				return self::fallback( $week_of );
			}
		}
		if ( ! $client->is_configured() ) {
			return self::fallback( $week_of );
		}

		$first_reply = '';
		try {
			$first_reply = $client->send_prompt(
				PromptBuilder::primary_prompt( $snapshot ),
				PromptBuilder::SYSTEM_PROMPT
			);
		} catch ( \Throwable $e ) {
			return self::fallback( $week_of );
		}
		$first_plan = self::parse_plan( $first_reply );
		if ( $first_plan !== null ) {
			return array(
				'plan'        => $first_plan,
				'is_fallback' => false,
			);
		}

		$second_reply = '';
		try {
			$second_reply = $client->send_prompt(
				PromptBuilder::retry_prompt( $snapshot, substr( $first_reply, 0, 200 ) ),
				PromptBuilder::SYSTEM_PROMPT
			);
		} catch ( \Throwable $e ) {
			return self::fallback( $week_of );
		}
		$second_plan = self::parse_plan( $second_reply );
		if ( $second_plan !== null ) {
			return array(
				'plan'        => $second_plan,
				'is_fallback' => false,
			);
		}

		return self::fallback( $week_of );
	}

	/**
	 * Cache-aware accessor. Reads the existing wp_mbawoo_reports_weekly_plan row;
	 * if its generated_at is within the TTL and the caller did not pass
	 * force_refresh=true, returns the cached plan. Otherwise regenerates
	 * and upserts.
	 *
	 * @return array{
	 *   plan: array<string, mixed>,
	 *   generated_at: int,
	 *   is_fallback: bool
	 * }
	 */
	public function get_or_generate( bool $force_refresh = false, ?int $now_ts = null ): array {
		$now_ts = $now_ts ?? time();
		$table  = $this->wpdb->prefix . 'mbawoo_reports_weekly_plan';

		if ( ! $force_refresh ) {
			$existing = $this->wpdb->get_row(
				$this->wpdb->prepare(
					"SELECT plan_json, generated_at, is_fallback FROM {$table} WHERE store_id = %d",
					self::STORE_ID
				),
				ARRAY_A
			);
			if ( is_array( $existing ) ) {
				$generated_at = strtotime( (string) $existing['generated_at'] . ' UTC' );
				if ( $generated_at !== false && ( $now_ts - $generated_at ) < self::CACHE_TTL_SECONDS ) {
					$decoded = json_decode( (string) $existing['plan_json'], true );
					if ( is_array( $decoded ) ) {
						return array(
							'plan'         => $decoded,
							'generated_at' => $generated_at,
							'is_fallback'  => (bool) (int) $existing['is_fallback'],
						);
					}
				}
			}
		}

		$fresh = $this->build_plan( $now_ts );
		$this->upsert( $fresh['plan'], (bool) $fresh['is_fallback'], $now_ts );

		return array(
			'plan'         => $fresh['plan'],
			'generated_at' => $now_ts,
			'is_fallback'  => (bool) $fresh['is_fallback'],
		);
	}

	/**
	 * Parse + validate an LLM response into a normalized plan array.
	 * Returns null for any failure mode (invalid JSON, missing fields,
	 * wrong types, out-of-range action count, bad priority, bad
	 * cta_link).
	 *
	 * Exposed (public, static) so unit tests can exercise the contract
	 * without spinning up an LLM client.
	 *
	 * @return array{
	 *   week_of: string,
	 *   actions: array<int, array{
	 *     title: string,
	 *     rationale: string,
	 *     cta_label: string,
	 *     cta_link: string,
	 *     priority: string
	 *   }>
	 * }|null
	 */
	public static function parse_plan( string $raw ): ?array {
		$cleaned = self::strip_fences( $raw );
		if ( $cleaned === '' ) {
			return null;
		}

		try {
			$parsed = json_decode( $cleaned, true, 512, JSON_THROW_ON_ERROR );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! is_array( $parsed ) ) {
			return null;
		}

		$week_of = $parsed['week_of'] ?? null;
		if ( ! is_string( $week_of ) || preg_match( '/^\d{4}-\d{2}-\d{2}$/', $week_of ) !== 1 ) {
			return null;
		}

		$actions = $parsed['actions'] ?? null;
		if ( ! is_array( $actions ) ) {
			return null;
		}
		$count = count( $actions );
		if ( $count < PromptBuilder::MIN_ACTIONS || $count > PromptBuilder::MAX_ACTIONS ) {
			return null;
		}

		$normalized = array();
		foreach ( $actions as $action ) {
			$valid = self::validate_action( $action );
			if ( $valid === null ) {
				return null;
			}
			$normalized[] = $valid;
		}

		return array(
			'week_of' => $week_of,
			'actions' => $normalized,
		);
	}

	/**
	 * Validate a single action object. Exposed for unit tests.
	 * Returns the normalized action or null on failure.
	 *
	 * @param mixed $action
	 * @return array{title: string, rationale: string, cta_label: string, cta_link: string, priority: string}|null
	 */
	public static function validate_action( $action ): ?array {
		if ( ! is_array( $action ) ) {
			return null;
		}
		$title = $action['title'] ?? null;
		if ( ! is_string( $title ) || trim( $title ) === '' ) {
			return null;
		}
		$rationale = $action['rationale'] ?? null;
		if ( ! is_string( $rationale ) || trim( $rationale ) === '' ) {
			return null;
		}
		$cta_label = $action['cta_label'] ?? null;
		if ( ! is_string( $cta_label ) || trim( $cta_label ) === '' ) {
			return null;
		}
		$cta_link = $action['cta_link'] ?? null;
		if ( ! is_string( $cta_link ) || ! str_starts_with( $cta_link, PromptBuilder::VALID_CTA_PREFIX ) ) {
			return null;
		}
		$priority = $action['priority'] ?? null;
		if ( ! is_string( $priority ) || ! in_array( $priority, PromptBuilder::VALID_PRIORITIES, true ) ) {
			return null;
		}
		// Bet 3: optional `type` field. Defaults to "generic" when
		// missing so older cached plans + DTC-only stores stay valid.
		$type = 'generic';
		if ( array_key_exists( 'type', $action ) ) {
			$raw_type = $action['type'];
			if ( ! is_string( $raw_type ) || ! in_array( $raw_type, PromptBuilder::VALID_ACTION_TYPES, true ) ) {
				return null;
			}
			$type = $raw_type;
		}
		return array(
			'type'      => $type,
			'title'     => $title,
			'rationale' => $rationale,
			'cta_label' => $cta_label,
			'cta_link'  => $cta_link,
			'priority'  => $priority,
		);
	}

	/**
	 * Strip Markdown code fences + surrounding whitespace from an LLM
	 * reply. The prompt explicitly forbids fences but Haiku-class
	 * models occasionally emit them anyway.
	 */
	public static function strip_fences( string $s ): string {
		$s = trim( $s );
		$s = (string) preg_replace( '/^```(?:json)?\s*\n?/', '', $s );
		$s = (string) preg_replace( '/\n?```\s*$/', '', $s );
		return trim( $s );
	}

	/**
	 * Insert-or-update the singleton weekly plan row.
	 *
	 * @param array<string, mixed> $plan
	 */
	private function upsert( array $plan, bool $is_fallback, int $now_ts ): void {
		$table = $this->wpdb->prefix . 'mbawoo_reports_weekly_plan';
		$this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$table} (store_id, plan_json, generated_at, is_fallback)
				 VALUES (%d, %s, %s, %d)
				 ON DUPLICATE KEY UPDATE plan_json = VALUES(plan_json),
				                         generated_at = VALUES(generated_at),
				                         is_fallback = VALUES(is_fallback)",
				self::STORE_ID,
				(string) wp_json_encode( $plan ),
				self::mysql_datetime( $now_ts ),
				$is_fallback ? 1 : 0
			)
		);
	}

	/**
	 * Map a list of product ids to SKU + title rows. Single SELECT
	 * against the WC posts + postmeta tables (left-joined so products
	 * with no _sku meta still appear with sku='').
	 *
	 * @param int[] $product_ids
	 * @return array<int, array{sku: string, title: string}>
	 */
	private function load_product_index( array $product_ids ): array {
		$product_ids = array_values( array_unique( array_filter( $product_ids, static fn ( $id ): bool => (int) $id > 0 ) ) );
		if ( $product_ids === array() ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $product_ids ), '%d' ) );
		$posts        = $this->wpdb->prefix . 'posts';
		$postmeta     = $this->wpdb->prefix . 'postmeta';
		$query        = "SELECT p.ID AS product_id, p.post_title, pm.meta_value AS sku
			FROM {$posts} AS p
			LEFT JOIN {$postmeta} AS pm ON pm.post_id = p.ID AND pm.meta_key = '_sku'
			WHERE p.ID IN ($placeholders)";
		$rows         = $this->wpdb->get_results(
			$this->wpdb->prepare( $query, $product_ids ),
			ARRAY_A
		);
		$out          = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['product_id'] ] = array(
				'sku'   => (string) ( $row['sku'] ?? '' ),
				'title' => (string) ( $row['post_title'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Decode the antecedent_json column from mbawoo_rules. The mining
	 * engine writes a JSON array of integer product IDs; older rows
	 * may contain a single id as a JSON number.
	 *
	 * @param mixed $raw
	 * @return int[]
	 */
	public static function decode_antecedents( $raw ): array {
		if ( ! is_string( $raw ) || $raw === '' ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( is_int( $decoded ) ) {
			return array( $decoded );
		}
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$out = array();
		foreach ( $decoded as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * @return array{plan: array<string, mixed>, is_fallback: bool}
	 */
	private static function fallback( string $week_of ): array {
		$plan            = PromptBuilder::FALLBACK_PLAN;
		$plan['week_of'] = $week_of;
		return array(
			'plan'        => $plan,
			'is_fallback' => true,
		);
	}

	/**
	 * Resolve the store identifier used in the prompt. Uses the WP site
	 * URL host so the model has a real shop name to anchor on.
	 */
	private static function resolve_shop(): string {
		$site = function_exists( 'site_url' ) ? (string) site_url() : '';
		if ( $site === '' ) {
			return 'wc-store';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- $site is always an absolute URL from site_url(); the wp_parse_url() wrapper only differs for relative URLs on legacy PHP, and it is not loaded in the dependency-free unit harness.
		$host = parse_url( $site, PHP_URL_HOST );
		return is_string( $host ) && $host !== '' ? $host : 'wc-store';
	}

	private static function mysql_datetime( int $ts ): string {
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * ISO date (YYYY-MM-DD) of the Monday on or before the given
	 * timestamp, in UTC. Matches the TS startOfWeekMonday/isoDateOnly
	 * pair so the two ports agree on which "week" is current.
	 */
	public static function iso_date_monday( int $ts ): string {
		$day     = (int) gmdate( 'w', $ts ); // 0 = Sunday, 1 = Monday
		$diff    = $day === 0 ? -6 : 1 - $day;
		$shifted = $ts + $diff * 86400;
		return gmdate( 'Y-m-d', $shifted );
	}
}
