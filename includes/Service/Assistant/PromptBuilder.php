<?php
/**
 * Prompt assembly for the "What should I do this week?" admin assistant.
 *
 * Ported from packages/shopify/app/services/assistant/prompts.ts so the
 * system + primary + retry prompts produce the same JSON contract across
 * the Shopify, WC, and (future) other-platform builds.
 *
 * Two prompt variants:
 *   - primary_prompt(snapshot):           normal request
 *   - retry_prompt(snapshot, first_200):  used when the first response
 *                                         did not parse as valid JSON
 *
 * The JSON the model must emit has shape:
 *   {
 *     week_of: "YYYY-MM-DD",
 *     actions: [
 *       { title, rationale, cta_label, cta_link, priority },
 *       ...  (3 to 5 entries)
 *     ]
 *   }
 *
 * FALLBACK_PLAN is exposed as a constant so the WeeklyPlan service can
 * return it without re-instantiating an array literal on every
 * unconfigured / failed call.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant;

defined( 'ABSPATH' ) || exit;

final class PromptBuilder {

	/**
	 * Shape of an AssistantInputSnapshot, mirrored from the TS port.
	 * Documented here so callers can type their arrays explicitly.
	 *
	 * @psalm-type AssistantInputSnapshot = array{
	 *   week_of: string,
	 *   shop: string,
	 *   top_opportunities: array<int, array{
	 *     id: int,
	 *     rank: int,
	 *     recommended_action: string,
	 *     opportunity_score: float,
	 *     est_monthly_profit: float|null,
	 *     antecedent_skus: array<int, string>,
	 *     consequent_sku: string|null
	 *   }>,
	 *   recent_bundles: array<int, array{
	 *     id: int,
	 *     product_id: string,
	 *     status: string,
	 *     created_at: string,
	 *     lift: float|null,
	 *     confidence: float|null
	 *   }>,
	 *   recent_mining_job_count: int,
	 *   highest_margin_skus: array<int, array{
	 *     sku: string,
	 *     title: string|null,
	 *     vendor: string|null
	 *   }>,
	 *   top_substitution_candidates: array<int, array{
	 *     item_sku: string,
	 *     substitute_sku: string,
	 *     score: float,
	 *     reason: string
	 *   }>
	 * }
	 */

	public const VALID_PRIORITIES = array( 'high', 'medium', 'low' );

	public const VALID_CTA_PREFIX = 'admin.php?page=mbawoo-';

	public const MIN_ACTIONS = 3;
	public const MAX_ACTIONS = 5;

	/**
	 * Bet 3: cross-platform B2B action types. The set + spelling MUST
	 * stay in sync with the Shopify backend's structured-action
	 * executors so a plan ported across platforms dispatches to the
	 * same executor.
	 */
	public const B2B_ACTION_TYPES = array(
		'propose_volume_tier',
		'renew_contract',
		'win_back_dormant_account',
		'propose_payment_term_extension',
	);

	/**
	 * Bet 3 + Wave 2 parity: full allow-list for the `type` field on
	 * each action. "generic" remains the default for older / DTC plans.
	 * Anything outside this set is rejected by the WeeklyPlan parser.
	 *
	 * Order mirrors the canonical Shopify
	 * actionTypes.ts ACTION_TYPES list so a plan ported across
	 * platforms dispatches to the same executor.
	 */
	public const VALID_ACTION_TYPES = array(
		'generic',
		'push_bundle',
		'pause_opportunity',
		'email_segment',
		'adjust_inventory_threshold',
		// B2B (Bet 3).
		'propose_volume_tier',
		'renew_contract',
		'win_back_dormant_account',
		'propose_payment_term_extension',
		// Pricing (Tier C).
		'adjust_price',
		'run_price_test',
		'match_competitor_price',
		// Catalog enrichment (Bet 1).
		'enrich_products',
		// Catalog hygiene (Tier C).
		'archive_dead_sku',
		'merge_duplicate',
		'set_inventory_threshold',
		// Subscription (Tier C).
		'win_back_subscriber',
		'upgrade_subscription',
		'suggest_subscription_bundle',
		// Cross-store (Tier C).
		'cross_store_bundle',
	);

	public const SYSTEM_PROMPT = 'You are an experienced ecommerce growth advisor helping a WooCommerce '
		. 'merchant decide what to focus on this week. You read the merchant\'s '
		. 'recent mining + opportunity + substitution data and produce a tight, '
		. 'actionable plan of 3 to 5 concrete steps. '
		. 'Each action must reference a real entity from the supplied data '
		. '(opportunity id, rule id, SKU, etc.) when applicable. '
		. 'Reply with a single JSON object, no markdown fences, no preamble, '
		. 'no commentary outside the JSON.';

	public const OUTPUT_SCHEMA_HINT = "{\n"
		. "  \"week_of\": \"YYYY-MM-DD\",\n"
		. "  \"actions\": [\n"
		. "    {\n"
		. "      \"type\": \"generic\" | \"propose_volume_tier\" | \"renew_contract\" | \"win_back_dormant_account\" | \"propose_payment_term_extension\",\n"
		. "      \"title\": \"<short imperative, max 80 chars>\",\n"
		. "      \"rationale\": \"<1-3 sentences explaining why this action matters this week>\",\n"
		. "      \"cta_label\": \"<button label, max 30 chars>\",\n"
		. "      \"cta_link\": \"<admin URL starting with admin.php?page=mbawoo- >\",\n"
		. "      \"priority\": \"high\" | \"medium\" | \"low\"\n"
		. "    }\n"
		. "  ]\n"
		. '}';

	/**
	 * Hardcoded "no plan available" fallback. Returned verbatim whenever
	 * the LLM is unconfigured, errors out, or fails validation twice.
	 * The {@see WeeklyPlan} service overwrites the week_of field with
	 * the current week before persisting.
	 *
	 * @var array{
	 *   week_of: string,
	 *   actions: array<int, array{
	 *     title: string,
	 *     rationale: string,
	 *     cta_label: string,
	 *     cta_link: string,
	 *     priority: string
	 *   }>
	 * }
	 */
	public const FALLBACK_PLAN = array(
		'week_of' => '1970-01-01',
		'actions' => array(
			array(
				'type'      => 'generic',
				'title'     => 'No plan available right now',
				'rationale' => 'We could not generate a plan from the current data. Try the Refresh button again in a few minutes, or check that the LLM provider key is configured under Settings.',
				'cta_label' => 'Open Settings',
				'cta_link'  => 'admin.php?page=mbawoo-settings',
				'priority'  => 'low',
			),
			array(
				'type'      => 'generic',
				'title'     => 'Review your top opportunities by hand',
				'rationale' => 'The Opportunities page lists every ranked rule and its estimated score so you can pick the next bundle to push without waiting for the assistant.',
				'cta_label' => 'View opportunities',
				'cta_link'  => 'admin.php?page=mbawoo-opportunities',
				'priority'  => 'medium',
			),
			array(
				'type'      => 'generic',
				'title'     => 'Confirm a recent mining job ran',
				'rationale' => 'If the most recent mining job is older than a week, schedule a fresh run so the assistant has up-to-date data the next time you refresh.',
				'cta_label' => 'View jobs',
				'cta_link'  => 'admin.php?page=mbawoo-jobs',
				'priority'  => 'low',
			),
		),
	);

	/**
	 * Compose the primary user prompt from a snapshot.
	 *
	 * @param array<string, mixed> $snapshot AssistantInputSnapshot, as
	 *                                       documented in the class
	 *                                       psalm-type block above.
	 */
	public static function primary_prompt( array $snapshot ): string {
		$shop    = (string) ( $snapshot['shop'] ?? '' );
		$week_of = (string) ( $snapshot['week_of'] ?? '' );

		$parts   = array();
		$parts[] = 'Generate a weekly action plan for shop "' . $shop . '".';
		$parts[] = 'The week starts on ' . $week_of . '.';
		$parts[] = '';

		$parts[] = '# Top unpushed opportunities (highest score)';
		$opps    = isset( $snapshot['top_opportunities'] ) && is_array( $snapshot['top_opportunities'] )
			? $snapshot['top_opportunities']
			: array();
		if ( $opps === array() ) {
			$parts[] = '(none)';
		} else {
			foreach ( $opps as $o ) {
				$antecedents = isset( $o['antecedent_skus'] ) && is_array( $o['antecedent_skus'] )
					? $o['antecedent_skus']
					: array();
				// The figure is estimated PROFIT per month
				// (Mining\OpportunityProfit), so the prompt names it that.
				$profit      = isset( $o['est_monthly_profit'] ) && $o['est_monthly_profit'] !== null
					? number_format( (float) $o['est_monthly_profit'], 2, '.', '' )
					: 'n/a';
				$parts[]     = '- id=' . (int) ( $o['id'] ?? 0 )
					. ' rank=' . (int) ( $o['rank'] ?? 0 )
					. ' action=' . (string) ( $o['recommended_action'] ?? '' )
					. ' score=' . number_format( (float) ( $o['opportunity_score'] ?? 0.0 ), 3, '.', '' )
					. ' profitPerMonth=' . $profit
					. ' ' . ( $antecedents === array() ? '?' : implode( '+', $antecedents ) )
					. ' -> ' . ( isset( $o['consequent_sku'] ) && $o['consequent_sku'] !== null ? (string) $o['consequent_sku'] : '?' );
			}
		}
		$parts[] = '';

		$parts[] = '# Recently approved bundles (last 30 days)';
		$bundles = isset( $snapshot['recent_bundles'] ) && is_array( $snapshot['recent_bundles'] )
			? $snapshot['recent_bundles']
			: array();
		if ( $bundles === array() ) {
			$parts[] = '(none in the last 30 days)';
		} else {
			foreach ( $bundles as $b ) {
				$lift    = isset( $b['lift'] ) && $b['lift'] !== null
					? number_format( (float) $b['lift'], 2, '.', '' )
					: 'n/a';
				$conf    = isset( $b['confidence'] ) && $b['confidence'] !== null
					? number_format( (float) $b['confidence'], 3, '.', '' )
					: 'n/a';
				$parts[] = '- id=' . (int) ( $b['id'] ?? 0 )
					. ' product=' . (string) ( $b['product_id'] ?? '' )
					. ' status=' . (string) ( $b['status'] ?? '' )
					. ' created=' . (string) ( $b['created_at'] ?? '' )
					. ' lift=' . $lift
					. ' confidence=' . $conf;
			}
		}
		$parts[] = '';

		$parts[] = '# Recent mining job count (last 30 days): '
			. (string) (int) ( $snapshot['recent_mining_job_count'] ?? 0 );
		$parts[] = '';

		$parts[] = '# Highest-margin SKUs (proxy: most-frequent consequents in active opportunities)';
		$skus    = isset( $snapshot['highest_margin_skus'] ) && is_array( $snapshot['highest_margin_skus'] )
			? $snapshot['highest_margin_skus']
			: array();
		if ( $skus === array() ) {
			$parts[] = '(no signal yet)';
		} else {
			foreach ( $skus as $s ) {
				$parts[] = '- sku=' . (string) ( $s['sku'] ?? '' )
					. ' title="' . (string) ( $s['title'] ?? '' ) . '"'
					. ' vendor="' . (string) ( $s['vendor'] ?? '' ) . '"';
			}
		}
		$parts[] = '';

		$parts[] = '# Top substitution candidates';
		$subs    = isset( $snapshot['top_substitution_candidates'] ) && is_array( $snapshot['top_substitution_candidates'] )
			? $snapshot['top_substitution_candidates']
			: array();
		if ( $subs === array() ) {
			$parts[] = '(none)';
		} else {
			foreach ( $subs as $s ) {
				$parts[] = '- ' . (string) ( $s['item_sku'] ?? '' )
					. ' <- ' . (string) ( $s['substitute_sku'] ?? '' )
					. ' score=' . number_format( (float) ( $s['score'] ?? 0.0 ), 3, '.', '' )
					. ' reason=' . (string) ( $s['reason'] ?? '' );
			}
		}
		$parts[] = '';

		$parts[] = '# Available admin links for cta_link';
		$parts[] = '- admin.php?page=mbawoo-overview';
		$parts[] = '- admin.php?page=mbawoo-opportunities';
		$parts[] = '- admin.php?page=mbawoo-jobs';
		$parts[] = '- admin.php?page=mbawoo-feeds';
		$parts[] = '- admin.php?page=mbawoo-settings';
		$parts[] = '';

		// Bet 3: B2B context. Emitted only when the snapshot includes a
		// non-empty b2b_companies list (CompanyHierarchyAggregator
		// output). Pure-DTC stores never see this section and the
		// model can't emit the B2B action types.
		$b2b_companies = isset( $snapshot['b2b_companies'] ) && is_array( $snapshot['b2b_companies'] )
			? $snapshot['b2b_companies']
			: array();
		$b2b_enabled   = $b2b_companies !== array();
		if ( $b2b_enabled ) {
			$parts[] = '# B2B groups (active B2B plugin: ' . (string) ( $snapshot['b2b_plugin'] ?? 'unknown' ) . ')';
			foreach ( $b2b_companies as $c ) {
				$gid       = (string) ( $c['group_id'] ?? '' );
				$customers = (int) ( $c['customer_count'] ?? 0 );
				$spend     = number_format( (float) ( $c['total_spend'] ?? 0.0 ), 2, '.', '' );
				$dormant   = isset( $c['dormant_days'] ) && $c['dormant_days'] !== null
					? (string) (int) $c['dormant_days']
					: 'n/a';
				$parts[]   = '- group_id=' . $gid
					. ' customers=' . (string) $customers
					. ' total_spend=' . $spend
					. ' dormant_days=' . $dormant;
				$top       = isset( $c['top_products'] ) && is_array( $c['top_products'] ) ? $c['top_products'] : array();
				foreach ( $top as $p ) {
					$parts[] = '    product_id=' . (string) (int) ( $p['product_id'] ?? 0 )
						. ' units=' . (string) (int) ( $p['total_units'] ?? 0 );
				}
			}
			$parts[] = '';
		}

		$parts[]      = '# Instructions';
		$instructions = 'Produce 3 to 5 actions. Order them by priority (high first). '
			. 'Each action title must be an imperative sentence. '
			. 'Each rationale must cite a specific id, sku, or metric from the data above. '
			. 'Each cta_link must be one of the admin links above (relative URLs, beginning with "admin.php?page=mbawoo-"). '
			. 'Each priority is one of: high, medium, low. '
			. 'Each action `type` is "generic" unless the action targets a B2B group, '
			. 'in which case use one of: propose_volume_tier, renew_contract, '
			. 'win_back_dormant_account, propose_payment_term_extension.';
		if ( $b2b_enabled ) {
			$instructions .= ' B2B actions MUST reference a group_id from the B2B section above.';
		}
		$parts[] = $instructions;
		$parts[] = '';

		$parts[] = '# Respond with this exact JSON shape (no fences, no comments)';
		$parts[] = self::OUTPUT_SCHEMA_HINT;

		return implode( "\n", $parts );
	}

	/**
	 * Stricter retry prompt used when the first attempt returned invalid
	 * JSON. Repeats the snapshot + schema and prepends a one-line
	 * correction (with the first 200 chars of the prior reply embedded
	 * so the model can see exactly what it sent and self-correct).
	 *
	 * @param array<string, mixed> $snapshot
	 */
	public static function retry_prompt( array $snapshot, string $previous_reply_first_200 ): string {
		$correction = 'Your previous reply could not be parsed. '
			. 'Return ONLY a valid JSON object matching the schema below. '
			. 'No markdown fences, no commentary, no leading text. '
			. 'First 200 chars of your previous reply were: '
			. wp_json_encode( $previous_reply_first_200 )
			. "\n\n";
		return $correction . self::primary_prompt( $snapshot );
	}
}
