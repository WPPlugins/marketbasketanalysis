<?php
/**
 * Plugin activation: create tables, seed defaults, schedule cron.
 *
 * Idempotent — re-running activation on a configured site must not
 * lose data or duplicate cron entries. We use dbDelta() for the
 * schema (WordPress's built-in upgrade path) and check for existing
 * cron entries before scheduling.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Setup;

defined( 'ABSPATH' ) || exit;

final class Activator {

	public static function activate(): void {
		self::create_tables();
		self::seed_defaults();
		self::schedule_cron();

		// Bump the DB version so the upgrader can run migrations on
		// future plugin updates without re-running full dbDelta on
		// every load.
		update_option( 'mbawoo_db_version', MBAWOO_VERSION );

		// That is ALL activation does: local tables, add_option defaults,
		// and the hourly housekeeping cron entry. It prints nothing, sends
		// no email (the setup tips emails are opt-in only, see
		// Email\PostInstallSequence), contacts no server, makes no loopback
		// request, and creates no mining job. The first analysis starts
		// when the merchant first opens the setup screen
		// (Admin\OnboardingHub::maybe_auto_run, guarded by
		// Admin\Onboarding\AutoRun and its MBAWOO_AUTO_RUN_ON_INSTALL /
		// mbawoo_auto_run_on_install kill switch).

		// No custom rewrites registered; re-add only if a CPT or rewrite rule lands.
	}

	/**
	 * Runtime schema check. Fires on every plugins_loaded but only
	 * does real work when the stored mbawoo_db_version is older than the
	 * code's MBAWOO_VERSION. dbDelta is idempotent and column-aware, so
	 * applying it after a version bump picks up any new columns added
	 * since the last activation without disturbing existing data.
	 *
	 * Without this hook, schema changes only land when a merchant
	 * manually deactivates + reactivates the plugin, which is fragile.
	 */
	public static function maybe_upgrade(): void {
		$stored = (string) get_option( 'mbawoo_db_version', '0' );
		if ( version_compare( $stored, MBAWOO_VERSION, '>=' ) ) {
			return;
		}
		self::create_tables();
		self::backfill_antecedent_single_id();
		// Seed any options introduced since the last activation. add_option
		// is a no-op when the option already exists, so this never
		// clobbers a merchant's saved settings; it only backfills new
		// defaults (e.g. the bundle-type discriminator + per-type config)
		// for sites upgrading in place.
		self::seed_defaults();
		update_option( 'mbawoo_db_version', MBAWOO_VERSION );
	}

	/**
	 * Revision of the additive schema and stored-value changes that are
	 * keyed on their own option, not on the plugin version, so they land on
	 * the first request after the code does without a version bump.
	 *
	 * 1 = wp_mbawoo_rules gains `source`, `ai_verdict` and `ai_reason`; the
	 *     rules of AI catalog runs are marked `ai`; the merchant's own AI
	 *     provider keys are rewritten encrypted (Ai\KeyVault).
	 */
	public const SCHEMA_REVISION = 1;

	/**
	 * Apply the additive changes above once. Nothing is dropped or
	 * rewritten beyond the two things named: columns are added by dbDelta,
	 * `source` is set on rows whose job ran the AI catalog engine, and a
	 * plain provider key becomes an encrypted one.
	 */
	public static function maybe_migrate(): void {
		if ( (int) get_option( 'mbawoo_schema_revision', 0 ) >= self::SCHEMA_REVISION ) {
			return;
		}
		// Record first, so a failure below cannot repeat on every request.
		update_option( 'mbawoo_schema_revision', self::SCHEMA_REVISION );
		try {
			self::create_tables();
			self::backfill_rule_source();
			self::seed_defaults();
			\MarketBasketAnalysis\WooCommerce\Ai\KeyVault::migrate_stored_keys();
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Mark the rules of AI catalog runs as AI suggestions. Before `source`
	 * existed, the AI catalog engine stored its pairs with made-up support
	 * and lift so they looked like order data; the job's engine name is the
	 * one reliable way to tell them apart. The stored numbers are left as
	 * they are (nothing is deleted); the screens ignore them for an AI row.
	 */
	private static function backfill_rule_source(): void {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb ) {
			return;
		}
		$prior_suppress = $wpdb->suppress_errors( true );
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i AS r INNER JOIN %i AS j ON j.job_id = r.job_id SET r.source = %s WHERE j.engine = %s AND r.source <> %s',
				$wpdb->prefix . 'mbawoo_rules',
				$wpdb->prefix . 'mbawoo_jobs',
				\MarketBasketAnalysis\WooCommerce\Mining\PairSource::AI,
				'ai_catalog',
				\MarketBasketAnalysis\WooCommerce\Mining\PairSource::AI
			)
		);
		$wpdb->suppress_errors( $prior_suppress );
	}

	/**
	 * Version of the profit figure's definition the stored figures follow.
	 * 2 = estimated profit per month (Mining\OpportunityProfit).
	 */
	public const PROFIT_DEFINITION = 2;

	/**
	 * One-time restatement of the stored profit figures after the definition
	 * changed to "estimated profit per month". Keyed on its own option, not
	 * on the plugin version, so it runs once on the first admin request
	 * after the code lands and never again. No schema change: the latest
	 * job's rows are recomputed from numbers already stored. A fresh install
	 * has no rows and only records the marker.
	 *
	 * Hooked on admin_init, not run from maybe_upgrade(): it reads product
	 * prices, and WooCommerce only serves products once `init` has run.
	 */
	public static function maybe_restate_profit(): void {
		if ( (int) get_option( 'mbawoo_profit_definition', 0 ) >= self::PROFIT_DEFINITION ) {
			return;
		}
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb || ! function_exists( 'wc_get_product' ) || ! did_action( 'init' ) ) {
			return; // Not ready to read products; try again on a later request.
		}
		// Record first, so a failure below cannot repeat on every request.
		update_option( 'mbawoo_profit_definition', self::PROFIT_DEFINITION );
		try {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'mbawoo_opportunities' ) ) );
			if ( $found === null || $found === '' ) {
				return;
			}
			( new \MarketBasketAnalysis\WooCommerce\Mining\OpportunityPromoter(
				$wpdb,
				new \MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository( $wpdb )
			) )->recompute_latest_job_profit();
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * One-time backfill of mbawoo_rules.antecedent_single_id for rows
	 * mined before the column existed, so already-mined jobs resolve
	 * recommendations through the indexed lookup without re-running
	 * mining. Uses the SAME predicate the write path applies
	 * (RuleRepository::insert_for_job): single-element antecedent →
	 * antecedent_json[0]; multi-item antecedent → 0.
	 *
	 * Idempotent: runs only inside maybe_upgrade() (gated on the
	 * version bump) and only touches the freshly-added column. New
	 * rows already carry the correct value from insert time, so the
	 * UPDATE simply rewrites them to the same value if it ever re-runs.
	 *
	 * Guarded for MySQL 5.6 / MariaDB builds without the JSON
	 * functions: if JSON_LENGTH/JSON_EXTRACT aren't available the
	 * UPDATE fails harmlessly (suppressed) and rows stay at the 0
	 * default — the storefront Resolver already used antecedent_json
	 * for the single-item case before this release, so an un-backfilled
	 * row degrades to "no cached/indexed hit", never to a wrong answer.
	 */
	private static function backfill_antecedent_single_id(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'mbawoo_rules';

		$prior_suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from trusted $wpdb->prefix; no user input in this DDL-adjacent UPDATE.
		$wpdb->query(
			"UPDATE {$table}
			 SET antecedent_single_id = CASE
				 WHEN JSON_LENGTH( antecedent_json ) = 1
				 THEN CAST( JSON_EXTRACT( antecedent_json, '$[0]' ) AS UNSIGNED )
				 ELSE 0
			 END"
		);
		$wpdb->suppress_errors( $prior_suppress );
	}

	private static function create_tables(): void {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// Jobs — one row per mining run. Status transitions:
		// queued → running → done | failed. Atomic claim via
		// UPDATE ... WHERE status='queued' (same pattern as the
		// Shopify backend).
		// Note: dbDelta cannot parse inline SQL ("--") comments; a CREATE
		// TABLE string that contains one silently creates nothing while
		// reporting success. Keep column notes in PHP comments only.
		//
		// total_transactions / processed_transactions are the Jobs-page
		// progress-bar counters: total_transactions is the best-effort
		// denominator (written once the extract stage finishes) and
		// processed_transactions ticks up through extract -> mine -> score
		// -> promote. Both default 0 and are additive, so dbDelta backfills
		// them on stores already on an older schema. Mirrors the BigCommerce
		// MiningJob.totalOrders / processedOrders columns.
		$sql_jobs = "CREATE TABLE {$prefix}mbawoo_jobs (
			job_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			engine VARCHAR(32) NOT NULL DEFAULT 'fp_growth',
			status VARCHAR(16) NOT NULL DEFAULT 'queued',
			window_days INT UNSIGNED NOT NULL DEFAULT 90,
			min_support DECIMAL(8,6) NOT NULL DEFAULT 0.010000,
			min_confidence DECIMAL(8,6) NOT NULL DEFAULT 0.300000,
			min_lift DECIMAL(8,4) NOT NULL DEFAULT 1.5000,
			max_itemset_size TINYINT UNSIGNED NOT NULL DEFAULT 3,
			max_rules INT UNSIGNED NOT NULL DEFAULT 5000,
			rules_emitted INT UNSIGNED NOT NULL DEFAULT 0,
			transactions_analyzed INT UNSIGNED NOT NULL DEFAULT 0,
			runtime_ms INT UNSIGNED NOT NULL DEFAULT 0,
			total_transactions INT UNSIGNED NOT NULL DEFAULT 0,
			processed_transactions INT UNSIGNED NOT NULL DEFAULT 0,
			error_message TEXT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			started_at DATETIME NULL,
			finished_at DATETIME NULL,
			PRIMARY KEY (job_id),
			KEY status_created (status, created_at)
		) {$charset_collate};";

		// Rules — raw mining output (antecedent, consequent, metrics).
		// `antecedent_json` stores the antecedent items as a JSON
		// array since itemsets can be size 1–3 and we don't want a
		// dependent table. `consequent_id` is single (one item).
		// revenue_score is populated by HUI (sum of line-item utility
		// across transactions containing the itemset). fp_growth and
		// sql_pairs leave it at the 0.0 default. Future scoring work
		// (e.g. margin-aware utility) extends this column.
		//
		// `antecedent_single_id` is a pure denormalization of
		// antecedent_json[0] for the single-item-antecedent case: it
		// holds the sole antecedent product_id when the antecedent has
		// exactly one element, and 0 for every multi-item antecedent.
		// antecedent_json stays the source of truth and is unchanged.
		// The storefront/REST single-product lookups seek on this column
		// (via the job_single_ant index below) instead of scanning the
		// unindexed TEXT column, and the 0-for-multi-item semantics make
		// the single-product filter automatically correct: a multi-item
		// rule [A,B]->C can never match a single-product page (it carries
		// 0 here, not A's id), which closes the JSON_CONTAINS leak the
		// REST endpoint had. Multi-item placements keep using
		// antecedent_json directly. RuleRepository::insert_for_job
		// populates it on write; maybe_upgrade() backfills existing rows.
		$sql_rules = "CREATE TABLE {$prefix}mbawoo_rules (
			rule_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			job_id BIGINT UNSIGNED NOT NULL,
			antecedent_json TEXT NOT NULL,
			antecedent_single_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			consequent_id BIGINT UNSIGNED NOT NULL,
			support DECIMAL(8,6) NOT NULL,
			confidence DECIMAL(8,6) NOT NULL,
			lift DECIMAL(10,4) NOT NULL,
			revenue_score DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
			source VARCHAR(16) NOT NULL DEFAULT 'orders',
			ai_verdict VARCHAR(16) NOT NULL DEFAULT '',
			ai_reason TEXT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (rule_id),
			KEY job_consequent (job_id, consequent_id),
			KEY consequent_id (consequent_id),
			KEY job_revenue (job_id, revenue_score),
			KEY job_single_ant (job_id, antecedent_single_id, rule_id)
		) {$charset_collate};";

		// Opportunities — scored, ranked rules promoted to actionable
		// bundle / cross-sell candidates. The action column splits
		// the grid into Bundle vs Cross-sell views.
		$sql_opportunities = "CREATE TABLE {$prefix}mbawoo_opportunities (
			opportunity_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			job_id BIGINT UNSIGNED NOT NULL,
			rule_id BIGINT UNSIGNED NOT NULL,
			action VARCHAR(16) NOT NULL DEFAULT 'cross_sell',
			score DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
			estimated_profit DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
			status VARCHAR(16) NOT NULL DEFAULT 'proposed',
			override_pinned TINYINT(1) NOT NULL DEFAULT 0,
			override_dismissed TINYINT(1) NOT NULL DEFAULT 0,
			override_name VARCHAR(255) NULL,
			override_discount_pct DECIMAL(5,2) NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (opportunity_id),
			KEY job_score (job_id, score DESC),
			KEY status (status),
			KEY rule_id (rule_id)
		) {$charset_collate};";

		// API keys — sha256 hash storage. Plaintext shown once at
		// creation. Same pattern as the Shopify backend.
		//
		// `scopes` is a comma-separated capability list (e.g.
		// "customer_data"). It gates the privileged customer-PII routes
		// (customers/*) so a plain store-level key can't enumerate
		// another customer's purchase history. The column ships with a
		// DEFAULT '' so dbDelta backfills existing rows to "no scopes"
		// on upgrade — a deliberate fail-safe: keys minted before this
		// release get ZERO scopes and must be explicitly re-granted by
		// an admin (`wp mbawoo api-key grant-scope`). See ApiKeyRepository
		// for the scope vocabulary + enforcement.
		$sql_api_keys = "CREATE TABLE {$prefix}mbawoo_api_keys (
			key_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			label VARCHAR(100) NOT NULL,
			key_hash CHAR(64) NOT NULL,
			key_prefix VARCHAR(20) NOT NULL,
			scopes VARCHAR(255) NOT NULL DEFAULT '',
			last_used_at DATETIME NULL,
			revoked_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (key_id),
			UNIQUE KEY key_hash (key_hash)
		) {$charset_collate};";

		// Substitutions, top-k items that could replace each product.
		// Built from the same transactions as the cross-sell rules but
		// answers the inverse question, ie. "if X is unavailable, give
		// me a fallback." Critical primitive for autonomous-purchasing
		// agents that need to swap a SKU without escalating to the
		// human shopper.
		//
		// `operator_status` carries the operator's per-pairing override,
		// mirroring how mbawoo_opportunities lets an operator suppress a
		// promoted rule. 'active' (the default) means the pairing is live
		// on the storefront substitute widget + the public
		// /v1/substitutions endpoint; 'dismissed' hides it from both while
		// keeping the row visible (greyed) in the admin so it can be
		// restored. The column ships with DEFAULT 'active' so dbDelta
		// backfills every existing row to "live" on upgrade in place; no
		// pairing is ever silently suppressed by the migration. This is
		// the additive equivalent of Opportunity.operatorStatus.
		$sql_substitutions = "CREATE TABLE {$prefix}mbawoo_substitutions (
			substitution_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			job_id BIGINT UNSIGNED NOT NULL,
			product_id BIGINT UNSIGNED NOT NULL,
			substitute_product_id BIGINT UNSIGNED NOT NULL,
			score DECIMAL(10,4) NOT NULL,
			context_overlap DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
			co_occurrence DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
			same_category TINYINT(1) NOT NULL DEFAULT 0,
			reason VARCHAR(32) NOT NULL DEFAULT 'context_overlap',
			operator_status VARCHAR(16) NOT NULL DEFAULT 'active',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (substitution_id),
			KEY job_product_score (job_id, product_id, score),
			KEY operator_status (operator_status),
			UNIQUE KEY job_pair (job_id, product_id, substitute_product_id)
		) {$charset_collate};";


		// Feed tokens. Distinct from mbawoo_api_keys because feed tokens
		// authenticate scheduled fetchers (Google Merchant Center, Meta
		// Catalog, TikTok Shop) that can only pass auth in a URL query
		// string, while mbawoo_api_keys are full bearer credentials for the
		// MCP / recommendation REST surface. Mixing the two surfaces
		// means a leaked feed token would expose the full agent API and
		// vice versa, so the tables stay separated by design.
		//
		// `token_hash` stores a SHA-256 digest of the plaintext; the
		// plaintext itself is shown once at creation and never recovered.
		// `token_prefix` is the first ~13 chars of the plaintext, safe
		// to display in the admin UI for the merchant to identify which
		// row they're looking at. `last_fetched_at` is a heartbeat
		// stamped on every successful resolve; the admin grid shows it
		// so merchants can confirm Google / Meta / TikTok actually
		// reached the endpoint.
		//
		// UNIQUE KEY (feed_type, revoked_at): allows at most one
		// non-revoked token per feed type (since NULL doesn't collide
		// with NULL on MySQL UNIQUE indexes), but lets the merchant
		// rotate by revoking the current row and minting a new one.
		// Multiple revoked rows are fine for audit history.
		$sql_feed_tokens = "CREATE TABLE {$prefix}mbawoo_feed_tokens (
			token_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			feed_type VARCHAR(16) NOT NULL,
			token_hash CHAR(64) NOT NULL,
			token_prefix VARCHAR(20) NOT NULL,
			last_fetched_at DATETIME NULL,
			revoked_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (token_id),
			UNIQUE KEY token_hash (token_hash),
			UNIQUE KEY feed_type_active (feed_type, revoked_at)
		) {$charset_collate};";

		// Rationale cache, one row per (product_a_id, product_b_id)
		// keyed by a composite primary key. The pair is directional,
		// "buyers of A also bought B", so we do NOT canonicalise A vs
		// B alphabetically. Rows hold the LLM-generated sentence plus
		// a was_fallback flag (1 = we short-circuited to the fallback
		// copy) and an expires_at materialised at write time, so a
		// future TTL bump only affects new rows. The read path stays
		// read-only; expired rows are overwritten in place by the
		// next write through Cache::put().
		//
		// Ported from packages/shopify/app/services/rationale/ (the
		// Prisma RecommendationRationale model). The Shopify model
		// also keys on `shop`; on WC there's exactly one store per
		// install so the (a, b) pair alone is the natural primary key.
		// Phase 2A/2B parity additions:
		//   - `locale` part of the primary key (per-locale rows)
		//   - merchant_blocked / merchant_override_sentence (admin queue)
		//   - rule_confidence_at_cache / rule_lift_at_cache (shouldInvalidate)
		$sql_rationale_cache = "CREATE TABLE {$prefix}mbawoo_rationale_cache (
			product_a_id BIGINT UNSIGNED NOT NULL,
			product_b_id BIGINT UNSIGNED NOT NULL,
			locale VARCHAR(8) NOT NULL DEFAULT 'en',
			sentence VARCHAR(512) NOT NULL,
			was_fallback TINYINT(1) NOT NULL DEFAULT 0,
			merchant_blocked TINYINT(1) NOT NULL DEFAULT 0,
			merchant_override_sentence VARCHAR(512) DEFAULT NULL,
			rule_confidence_at_cache DECIMAL(10,6) DEFAULT NULL,
			rule_lift_at_cache DECIMAL(10,4) DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			expires_at DATETIME NOT NULL,
			PRIMARY KEY (product_a_id, product_b_id, locale),
			KEY expires_at (expires_at),
			KEY merchant_blocked (merchant_blocked)
		) {$charset_collate};";

		// Rationale operational layer (#12 Phase 2A/2B multi-platform parity).

		$sql_rationale_usage_event = "CREATE TABLE {$prefix}mbawoo_rationale_usage_event (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			product_a_id BIGINT UNSIGNED NOT NULL,
			product_b_id BIGINT UNSIGNED NOT NULL,
			tokens_in INT UNSIGNED NOT NULL DEFAULT 0,
			tokens_out INT UNSIGNED NOT NULL DEFAULT 0,
			model VARCHAR(64) NOT NULL DEFAULT '',
			from_cache TINYINT(1) NOT NULL DEFAULT 0,
			generated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY generated_at (generated_at)
		) {$charset_collate};";

		$sql_rationale_experiment = "CREATE TABLE {$prefix}mbawoo_rationale_experiment (
			id TINYINT UNSIGNED NOT NULL DEFAULT 1,
			enabled TINYINT(1) NOT NULL DEFAULT 0,
			started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			treatment_arm VARCHAR(32) NOT NULL DEFAULT 'rationale',
			control_arm VARCHAR(32) NOT NULL DEFAULT 'baseline',
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id)
		) {$charset_collate};";

		$sql_rationale_impression = "CREATE TABLE {$prefix}mbawoo_rationale_impression (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id VARCHAR(128) NOT NULL,
			product_a_id BIGINT UNSIGNED NOT NULL,
			product_b_id BIGINT UNSIGNED NOT NULL,
			arm_id VARCHAR(32) NOT NULL,
			locale VARCHAR(8) NOT NULL DEFAULT 'en',
			sentence VARCHAR(512) NOT NULL,
			impressed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY impressed_at (impressed_at),
			KEY pair_session (session_id, product_a_id, product_b_id),
			KEY pair_b (product_b_id, impressed_at)
		) {$charset_collate};";

		$sql_rationale_conversion = "CREATE TABLE {$prefix}mbawoo_rationale_conversion (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id VARCHAR(128) NOT NULL,
			product_a_id BIGINT UNSIGNED NOT NULL,
			product_b_id BIGINT UNSIGNED NOT NULL,
			order_id BIGINT UNSIGNED NOT NULL,
			arm_id VARCHAR(32) NOT NULL,
			line_item_value DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			locale VARCHAR(8) NOT NULL DEFAULT 'en',
			converted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY converted_at (converted_at),
			KEY order_pair (order_id, product_a_id, product_b_id),
			KEY arm_id (arm_id)
		) {$charset_collate};";

		// Weekly plan, one row per store (singleton in single-store WC).
		// Cached for 24h by WeeklyPlan::get_or_generate(); the admin
		// "Refresh" button does a destructive overwrite. See
		// MarketBasketAnalysis\WooCommerce\Database\WeeklyPlanTable for the column rationale.
		$sql_weekly_plan = \MarketBasketAnalysis\WooCommerce\Database\WeeklyPlanTable::create_table_sql( $prefix, $charset_collate );

		// Bundle inventory forecast cache (#19 Phase 3).
		$sql_bundle_forecast       = \MarketBasketAnalysis\WooCommerce\Database\BundleForecastTable::create_table_sql( $prefix, $charset_collate );
		$sql_bundle_forecast_alert = \MarketBasketAnalysis\WooCommerce\Database\BundleForecastAlertTable::create_table_sql( $prefix, $charset_collate );

		// Weekly plan email log (#13 Phase 2B). Audit + 7-day debounce.
		$sql_weekly_plan_email = \MarketBasketAnalysis\WooCommerce\Database\WeeklyPlanEmailTable::create_table_sql( $prefix, $charset_collate );

		// Bet 3: B2B company resolution cache. Caches the resolved
		// (plugin, group_id) for a customer for 24h so we don't
		// hammer the active B2B plugin's API on every recommendation
		// + weekly-plan request.
		$sql_b2b_company_cache = \MarketBasketAnalysis\WooCommerce\Database\B2BCompanyCacheTable::create_table_sql( $prefix, $charset_collate );

		// Wave 2 parity: typed-action execution audit + attribution
		// (#13 Phase 2B port from Shopify). One row per Execute click
		// on a weekly-plan action card.
		$sql_weekly_plan_execution = \MarketBasketAnalysis\WooCommerce\Database\WeeklyPlanActionExecutionTable::create_table_sql( $prefix, $charset_collate );

		// Wave 2 parity: pricing intelligence persistence.
		$sql_pricing_analysis    = \MarketBasketAnalysis\WooCommerce\Database\PricingAnalysisTable::create_table_sql( $prefix, $charset_collate );
		$sql_pricing_observation = \MarketBasketAnalysis\WooCommerce\Database\PricingObservationTable::create_table_sql( $prefix, $charset_collate );

		// Wave 2 parity: chat assistant persistence + budget tracking.
		$sql_chat_conversation = \MarketBasketAnalysis\WooCommerce\Database\ChatConversationTable::create_table_sql( $prefix, $charset_collate );
		$sql_chat_message      = \MarketBasketAnalysis\WooCommerce\Database\ChatMessageTable::create_table_sql( $prefix, $charset_collate );
		$sql_chat_usage_event  = \MarketBasketAnalysis\WooCommerce\Database\ChatUsageEventTable::create_table_sql( $prefix, $charset_collate );

		// Tier 1 — autonomous-agent draft approval queue.
		$sql_agent_approval = \MarketBasketAnalysis\WooCommerce\Database\AgentApprovalTable::create_table_sql( $prefix, $charset_collate );


		// Tier 1 — connector installs + delivery log (Slack + Linear + ...).
		$sql_integration_connection = \MarketBasketAnalysis\WooCommerce\Database\IntegrationConnectionTable::create_table_sql( $prefix, $charset_collate );
		$sql_integration_delivery   = \MarketBasketAnalysis\WooCommerce\Database\IntegrationDeliveryLogTable::create_table_sql( $prefix, $charset_collate );

		// Tier 2 — LLM catalog enrichment cache + token-budget event log.
		$sql_enrichment_cache = \MarketBasketAnalysis\WooCommerce\Database\EnrichmentCacheTable::create_table_sql( $prefix, $charset_collate );
		$sql_enrichment_event = \MarketBasketAnalysis\WooCommerce\Database\EnrichmentEventTable::create_table_sql( $prefix, $charset_collate );


		// Tier 3 — subscription churn-risk prediction cache (6h TTL).
		$sql_subscription_risk = \MarketBasketAnalysis\WooCommerce\Database\SubscriptionChurnPredictionTable::create_table_sql( $prefix, $charset_collate );

		// Experiments product: merchant-run A/B tests + the FBT
		// recommendation surface's impression / conversion tracking. The
		// experiment definition row drives the split on the wired
		// fbt_recs surface; impressions are written by the storefront
		// beacon, conversions by the woocommerce_thankyou join.
		$sql_experiment      = \MarketBasketAnalysis\WooCommerce\Database\ExperimentTable::create_table_sql( $prefix, $charset_collate );
		$sql_recs_impression = \MarketBasketAnalysis\WooCommerce\Database\RecommendationImpressionTable::create_table_sql( $prefix, $charset_collate );
		$sql_recs_conversion = \MarketBasketAnalysis\WooCommerce\Database\RecommendationConversionTable::create_table_sql( $prefix, $charset_collate );

		// Engine and config transparency: the diagnostic event log. New
		// table on the standard mbawoo_reports_ prefix; dbDelta creates it fresh on a new
		// install and adds it in place on the version-gated upgrade path.
		$sql_diagnostic_events = \MarketBasketAnalysis\WooCommerce\Database\DiagnosticEventsTable::create_table_sql( $prefix, $charset_collate );

		// Attribution + value reporting: one row per WC order MBA can credit
		// to an activated recommendation. Written best-effort by
		// Service\Reporting\AttributionCapture; read by the Reports admin
		// page. New table on the standard mbawoo_reports_ prefix (additive),
		// distinct from the weekly-plan attribution log.
		$sql_attributed_order = \MarketBasketAnalysis\WooCommerce\Database\AttributedOrderTable::create_table_sql( $prefix, $charset_collate );

		// Bundle proposal pipeline: the persisted merchant-reviewable
		// proposal + its immutable audit trail. A mining run seeds a pending
		// proposal per promoted bundle opportunity; the BundleProposalsPage
		// approval surface drives the state machine. opportunity_id is
		// nullable so a proposal a merchant acted on survives the per-run
		// opportunity wipe. New tables on the standard mbawoo_reports_ prefix
		// (additive), added strictly after the Wave-1+ reporting table above.
		$sql_bundle_proposal       = \MarketBasketAnalysis\WooCommerce\Database\BundleProposalTable::create_table_sql( $prefix, $charset_collate );
		$sql_bundle_proposal_audit = \MarketBasketAnalysis\WooCommerce\Database\BundleProposalAuditTable::create_table_sql( $prefix, $charset_collate );

		// Shopify-parity surfaces (catalog hygiene reuses the existing
		// executors + option, so it needs no table). Drift report:
		// replaces the DriftAutoTrigger transient stopgap with a real
		// table read by the Drift alerts page. Product return stats: the
		// per-product return-rate rollup the Returns insights page ranks.
		// All additive, mbawoo_reports_ prefix.
		$sql_drift_report   = \MarketBasketAnalysis\WooCommerce\Database\DriftReportTable::create_table_sql( $prefix, $charset_collate );
		$sql_product_return = \MarketBasketAnalysis\WooCommerce\Database\ProductReturnStatsTable::create_table_sql( $prefix, $charset_collate );

		dbDelta( $sql_jobs );
		dbDelta( $sql_rules );
		dbDelta( $sql_opportunities );
		dbDelta( $sql_api_keys );
		dbDelta( $sql_substitutions );
		dbDelta( $sql_feed_tokens );
		dbDelta( $sql_rationale_cache );
		dbDelta( $sql_rationale_usage_event );
		dbDelta( $sql_rationale_experiment );
		dbDelta( $sql_rationale_impression );
		dbDelta( $sql_rationale_conversion );
		dbDelta( $sql_weekly_plan );
		dbDelta( $sql_bundle_forecast );
		dbDelta( $sql_bundle_forecast_alert );
		dbDelta( $sql_weekly_plan_email );
		dbDelta( $sql_b2b_company_cache );
		dbDelta( $sql_weekly_plan_execution );
		dbDelta( $sql_pricing_analysis );
		dbDelta( $sql_pricing_observation );
		dbDelta( $sql_chat_conversation );
		dbDelta( $sql_chat_message );
		dbDelta( $sql_chat_usage_event );
		dbDelta( $sql_agent_approval );
		dbDelta( $sql_integration_connection );
		dbDelta( $sql_integration_delivery );
		dbDelta( $sql_enrichment_cache );
		dbDelta( $sql_enrichment_event );
		dbDelta( $sql_subscription_risk );
		dbDelta( $sql_experiment );
		dbDelta( $sql_recs_impression );
		dbDelta( $sql_recs_conversion );
		dbDelta( $sql_diagnostic_events );
		dbDelta( $sql_attributed_order );
		dbDelta( $sql_bundle_proposal );
		dbDelta( $sql_bundle_proposal_audit );
		dbDelta( $sql_drift_report );
		dbDelta( $sql_product_return );
	}

	private static function seed_defaults(): void {
		// Conservative defaults that won't surprise a new merchant.
		// Auto-mining is OFF by default — the first run is always
		// operator-initiated so they see the engine actually working
		// before delegating to cron.
		$defaults = array(
			'mbawoo_enabled'                         => 'yes',
			'mbawoo_default_engine'                  => 'fp_growth',
			'mbawoo_min_support'                     => '0.01',
			'mbawoo_min_confidence'                  => '0.30',
			'mbawoo_min_lift'                        => '1.5',
			'mbawoo_max_itemset_size'                => '3',
			'mbawoo_max_rules'                       => '5000',
			'mbawoo_bundle_discount_pct'             => '0',
			'mbawoo_keep_jobs_days'                  => '90',
			'mbawoo_auto_mining_enabled'             => 'no',
			'mbawoo_auto_mining_cadence_days'        => '7',
			'mbawoo_velocity_trigger_threshold'      => '50',
			'mbawoo_default_window_days'             => '90',
			// The MBA Plus licence key. Empty until the merchant enters one
			// under Settings, Connect MBA Plus; nothing contacts the licence
			// server while it is empty.
			'mbawoo_pro_license_key'                 => '',
			// Persisted plan tier (free | pro | enterprise), read by the plan
			// resolver. The full build's billing writes it; a licence
			// key lifts a site to Plus without it. Seeded "free" so a fresh
			// install resolves a real value. add_option below is a no-op
			// when it already exists.
			'mbawoo_tier'                            => 'free',
			'mbawoo_alert_email'                     => '',
			'mbawoo_min_opportunity_score'           => '0',
			'mbawoo_webhook_url'                     => '',
			'mbawoo_notification_webhook_secret'     => '',
			'mbawoo_default_cost_mode'               => 'none',
			'mbawoo_cost_meta_key'                   => '_wc_cog_cost',
			'mbawoo_default_scoring_mode'            => 'revenue',
			'mbawoo_ai_provider'                     => 'anthropic',
			'mbawoo_ai_anthropic_api_key'            => '',
			'mbawoo_ai_anthropic_model'              => 'claude-haiku-4-5',
			'mbawoo_ai_openai_api_key'               => '',
			'mbawoo_ai_openai_model'                 => 'gpt-4o-mini',
			'mbawoo_ai_max_tokens'                   => '4096',
			'mbawoo_ai_max_products'                 => '200',
			'mbawoo_ai_max_pairs'                    => '100',
			// Monthly spending guards on the merchant's own AI provider
			// bill (0 = no monthly limit). Editable under MBA Settings, AI.
			'mbawoo_chat_monthly_token_budget'       => '200000',
			'mbawoo_rationale_monthly_token_budget'  => '100000',
			'mbawoo_bundle_builder_enabled'          => 'no',
			// One-click product-page placement of the Frequently bought
			// together widget. OFF by default: it changes the storefront.
			\MarketBasketAnalysis\WooCommerce\Frontend\FbtAutoPlacement::OPT_ENABLED => 'no',
			// Managed AI (MBA's servers). OFF by default: opt-in only.
			\MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient::OPT_ENABLED => 'no',
			// Post-purchase offers (order-received page). OFF by default:
			// the merchant opts in under Settings, widget placement.
			\MarketBasketAnalysis\WooCommerce\Storefront\PostPurchaseRenderer::OPT_ENABLED => 'no',
			\MarketBasketAnalysis\WooCommerce\Storefront\PostPurchaseRenderer::OPT_MAX_ITEMS => 3,
			// Slide-out cart drawer (storefront). OFF by default: it
			// injects a mini-cart affordance the theme didn't ship, so the
			// merchant opts in. Threshold 0 hides the progress bar until a
			// merchant sets a free-shipping target. Copy uses the
			// {remaining} token, replaced client-side with the formatted
			// remaining amount.
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_ENABLED => 'no',
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_THRESHOLD => '0',
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_PROGRESS_COPY => 'You are {remaining} away from free shipping.',
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_SUCCESS_COPY => 'You have unlocked free shipping.',
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_MAX_ITEMS => 3,
			'mbawoo_bundle_builder_discount_percent' => '10',
			'mbawoo_bundle_builder_min_items'        => '3',
			'mbawoo_bundle_builder_category_ids'     => array(),
			// Bundle type discriminator + per-type config. Defaults to the
			// legacy 'recommendations' behavior so existing sites are
			// unaffected. The other types are merchant-selectable from
			// Settings -> Bundles.
			\MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::OPT_TYPE => \MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::TYPE_RECOMMENDATIONS,
			\MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::OPT_BYOB_PICK_COUNT => '3',
			\MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::OPT_BYOB_PRICE => '0',
			\MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::OPT_VOLUME_BREAKS => array(),
			\MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::OPT_BOGO_BUY_QTY => '1',
			\MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::OPT_BOGO_GET_QTY => '1',
			\MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::OPT_BOGO_GET_PRODUCT => '0',
			\MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::OPT_BOGO_GET_DISCOUNT => '100',
			\MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes::OPT_VIRTUAL_PRODUCT_IDS => array(),
			// Weekly plan email (#13 Phase 2B). Off by default; merchant
			// flips it on under Settings -> Notifications.
			\MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlanEmailScheduler::OPT_ENABLED => 'no',
			\MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlanEmailScheduler::OPT_RECIPIENT => '',
			\MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlanEmailScheduler::OPT_TIMEZONE => 'UTC',
			// Tier 2 — scheduled catalog enrichment scan. Off by default;
			// merchant flips it on under MBA: Catalog enrichment. When on
			// (with a BYO AI key configured), a daily WP-Cron tick
			// ranks thin listings into the review queue as pending
			// suggestions. Additive option, no table.
			\MarketBasketAnalysis\WooCommerce\Cron\EnrichmentScanCron::OPT_ENABLED => 'no',
			// Tier 1 — autonomous merchandising agent. Off by default;
			// merchant flips it on under MBA: Agent Queue.
			\MarketBasketAnalysis\WooCommerce\Service\Agent\AutonomousAgent::OPT_ENABLED => 'no',
			\MarketBasketAnalysis\WooCommerce\Service\Agent\AutonomousAgent::OPT_AUTONOMY_LEVEL => 'assisted',
			\MarketBasketAnalysis\WooCommerce\Service\Agent\AutonomousAgent::OPT_FREQUENCY => 'daily',
			\MarketBasketAnalysis\WooCommerce\Service\Agent\AutonomousAgent::OPT_RETENTION_DAYS => 14,
			// Resumable onboarding hub state (site-level). Mirrors the
			// BigCommerce StoreSettings onboarding columns:
			//   OPT_STEP           resume cursor (the step key last viewed)
			//   OPT_STEP_STATUS    JSON map stepKey -> "done" (skip is retired)
			//   OPT_DISMISSED_AT   unix ts set by "I'll finish later" ('' until then)
			//   OPT_COMPLETED_AT   unix ts set by "Finish setup" ('' until then)
			// Empty defaults mean "brand-new install", which the Overview
			// page uses to fire the one-time first-visit redirect to the hub.
			\MarketBasketAnalysis\WooCommerce\Admin\OnboardingHub::OPT_STEP => '',
			\MarketBasketAnalysis\WooCommerce\Admin\OnboardingHub::OPT_STEP_STATUS => '',
			\MarketBasketAnalysis\WooCommerce\Admin\OnboardingHub::OPT_DISMISSED_AT => '',
			\MarketBasketAnalysis\WooCommerce\Admin\OnboardingHub::OPT_COMPLETED_AT => '',
		);

		foreach ( $defaults as $key => $value ) {
			// add_option is a no-op if the option already exists, so
			// re-activating a configured install doesn't clobber the
			// merchant's settings.
			add_option( $key, $value );
		}
	}

	private static function schedule_cron(): void {
		// Hourly tick that handles: scheduled-mining triggers,
		// orders-velocity checks, retention purge. Single cron entry
		// keeps things simple; the dispatcher fans out internally.
		if ( ! wp_next_scheduled( 'mbawoo_cron_hourly' ) ) {
			wp_schedule_event( time() + 60, 'hourly', 'mbawoo_cron_hourly' );
		}
	}
}
