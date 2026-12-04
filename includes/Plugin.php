<?php
/**
 * Top-level plugin orchestrator. One instance per request, attached
 * to `plugins_loaded` after WooCommerce is confirmed present.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Boot-time orchestrator. Holds the singleton, wires the admin /
 * public / cron / REST surfaces, and exposes accessor methods to
 * subpackages that need a stable reference to "the plugin."
 *
 * Subpackages MUST NOT call WordPress hook registration during their
 * constructors — boot timing is sensitive and constructor side effects
 * make the class graph hard to test. Hook registration belongs in
 * `register_hooks()` methods called by this class.
 */
final class Plugin {

	private static ?Plugin $instance = null;

	private bool $booted = false;

	private function __construct() {}

	private function __clone() {}

	public static function instance(): Plugin {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}


		// Wire admin surface (settings page, opportunities grid, jobs
		// page) only when the request is admin or wp-cli. Avoids
		// loading admin code on the front of the site.
		if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			( new \MarketBasketAnalysis\WooCommerce\Admin\AdminMenu() )->register_hooks();
			// Admin CSS + JS ship as enqueued files (no inline tags); this
			// registers the handles and enqueues the shared stylesheet on
			// the plugin's own screens.
			( new \MarketBasketAnalysis\WooCommerce\Admin\AdminAssets() )->register_hooks();
			( new \MarketBasketAnalysis\WooCommerce\Admin\JobsPage() )->register_hooks();
			( new \MarketBasketAnalysis\WooCommerce\Admin\OpportunitiesPage() )->register_hooks();
			// Engine and config transparency: the Diagnostics page (latest
			// run config + event log + redacted JSON export). Registers the
			// page menu entry + the nonce-protected export admin-post.
			( new \MarketBasketAnalysis\WooCommerce\Admin\DiagnosticsPage() )->register_hooks();
			// Substitutions grid: per-row + bulk Dismiss / Restore /
			// Export CSV, mirroring the Opportunities selection pattern.
			if ( FeatureFlags::substitutions_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\SubstitutionsPage() )->register_hooks();
			}
			// Attribution + value reporting: the Reports surface with four
			// report types (executive / pipeline / margin / window) backed
			// by ReportBuilder, plus JSON / CSV / print-PDF exports through a
			// Content-Disposition download. Reads the new
			// wp_mbawoo_reports_attributed_order table the capture worker writes.
			( new \MarketBasketAnalysis\WooCommerce\Admin\ReportsPage() )->register_hooks();
			// Hidden drill-down detail for a single Reports stat card. Each
			// non-zero card on the Reports page links here (with the export
			// nonce) to list the underlying records that make up the number,
			// from the same tenant reads the card aggregated. Registered as a
			// hidden admin page (null parent, like OnboardingHub) so it is a
			// click target, never a nav tab.
			( new \MarketBasketAnalysis\WooCommerce\Admin\ReportMetricPage() )->register_hooks();
			if ( FeatureFlags::weekly_plan_page_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\WeeklyPlanPage() )->register_hooks();
			}
			// AI assistant chat: an admin page + a synchronous admin-ajax
			// "send" over Service\Chat\Orchestrator. Gated on the merchant
			// BYO LLM key (degrades to a "connect your AI key" state) and
			// bounded per-shop by the tier-aware Chat\BudgetGuard. WooCommerce
			// port of the Magento Chat admin (Index/Send/Poll).
			if ( FeatureFlags::chat_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\ChatPage() )->register_hooks();
			}
			if ( FeatureFlags::forecasts_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\ForecastsPage() )->register_hooks();
			}
			if ( FeatureFlags::feeds_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\FeedsPage() )->register_hooks();
			}
			( new \MarketBasketAnalysis\WooCommerce\Admin\SettingsPage() )->register_hooks();
			// Resumable, skippable setup hub (mbawoo-onboarding). Registers a
			// hidden admin page + the set-step / skip-step / set-ai-engine /
			// dismiss / complete admin-post handlers. Home
			// (AdminMenu::render_overview) never redirects to it: it shows a
			// short first-run guide that links here until setup is complete,
			// and Settings links here after that.
			( new \MarketBasketAnalysis\WooCommerce\Admin\OnboardingHub( $GLOBALS['wpdb'] ) )->register_hooks();
			// Experiments product: merchant-run A/B tests with the FBT
			// recommendation widget wired end to end (control suppresses,
			// treatment shows mined recs) + a lift dashboard.
			if ( FeatureFlags::experiments_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\ExperimentsPage() )->register_hooks();
			}
			// Bundle performance dashboard: per-pushed-bundle orders / units /
			// revenue / profit / attach-rate / trend, aggregated from the
			// wp_mbawoo_reports_attributed_order table + the wc_order_product_lookup
			// analytics table + the catalog margin proxy. Read-only; mirrors the
			// BigCommerce /app/performance route.
			( new \MarketBasketAnalysis\WooCommerce\Admin\PerformancePage() )->register_hooks();
			// Tier 1 — autonomous merchandising agent approval queue.
			if ( FeatureFlags::autonomous_agent_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\AgentApprovalQueuePage() )->register_hooks();
			}
			// PDP rationale operations parity (#12 Phase 2A/2B), mirroring the
			// BigCommerce app.rationale-queue + app.rationale-analytics routes.
			// The Queue page is the merchant approval surface over cached
			// rationales (block / edit / approve); the Analytics page rolls up
			// the per-arm A/B summary, top-converting rationales, and locale
			// breakdown from the rationale impression / conversion tables. Both
			// page classes + the Analytics service are fully implemented; this
			// wires them so they become reachable.
			//
			// Deferred for WooCommerce (out of scope here): the storefront
			// impression beacon + order-to-impression conversion join (the
			// BigCommerce api.public.rationale-event endpoint plus its thankyou
			// conversion writer) and the multi-storefront "Channels" surface.
			// WooCommerce has no native multi-storefront concept, so the
			// channels schema / columns are not built; only the admin reporting
			// wiring ships here.
			if ( FeatureFlags::rationale_queue_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\RationaleQueuePage() )->register_hooks();
			}
			if ( FeatureFlags::rationale_analytics_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\RationaleAnalyticsPage() )->register_hooks();
			}
				// Bundle proposals: the persisted proposal + approval pipeline.
				// A mining run seeds a pending proposal per promoted bundle
				// opportunity; this page lets the merchant approve / reject /
				// enable each through the state machine, grouped by status with
				// an inline audit trail. Registers the page menu entry + the
				// nonce-protected approve / reject / enable admin-post handler.
				( new \MarketBasketAnalysis\WooCommerce\Admin\BundleProposalsPage() )->register_hooks();
			// Tier 1 — paid API key admin (extends mbawoo_api_keys).
			( new \MarketBasketAnalysis\WooCommerce\Admin\ApiKeyAdminPage() )->register_hooks();
			// In-app feature request form (emails the MBA team).
			if ( FeatureFlags::feature_request_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\FeatureRequestPage() )->register_hooks();
			}
			// Tier 2 — Catalog enrichment workspace.
			if ( FeatureFlags::catalog_tools_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\CatalogEnrichmentPage() )->register_hooks();
			}
			// Tier 2 — Real-time personalization admin dashboard: DEFERRED. The service
			// layer (Service\Personalization\*) exists, but Admin\PersonalizationPage was
			// never built — instantiating it fatally crashed the plugin ("class not found")
			// on every admin page load. Re-add this line once the page class exists.
			// Tier 3 — Subscription intelligence (gracefully no-ops without WC Subscriptions).
			if ( FeatureFlags::insights_extras_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\SubscriptionInsightsPage() )->register_hooks();
			}
			// Tier 2/3 — Notion connector admin page (ships in every build:
			// NotionPageSync really syncs to Notion).
			if ( FeatureFlags::integrations_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\NotionIntegrationPage() )->register_hooks();
			}
			// Shopify-parity surfaces ported to WooCommerce:
			//  - Catalog hygiene: scanner + fix-apply page (reuses the
			//    archive_dead_sku / merge_duplicate / set_inventory_threshold
			//    executors under Service\Assistant\Executor).
			//  - Hosted mining (full build): read-only HUI job telemetry.
			//  - Returns insights: per-product return-rate rollup.
			//  - Drift alerts: local-vs-hosted divergence list.
			if ( FeatureFlags::catalog_tools_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\CatalogHygienePage() )->register_hooks();
			}
			if ( FeatureFlags::insights_extras_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\ReturnsInsightsPage() )->register_hooks();
			}
			if ( FeatureFlags::drift_alerts_enabled() ) {
				( new \MarketBasketAnalysis\WooCommerce\Admin\DriftAlertsPage() )->register_hooks();
			}
		}

		// Mining telemetry writers. Registered outside the admin block so
		// they persist events fired from a WP-Cron mining tick, not just an
		// admin request. DriftReportRecorder listens on the existing
		// mbawoo_mining_drift_report action DriftAutoTrigger fires and writes a
		// drift-report row (feeding both the Drift alerts and Hosted mining
		// pages). HostedHuiTelemetry listens on mbawoo_hosted_hui_mined and
		// records a hosted job + compute-usage row per run.
		if ( FeatureFlags::drift_alerts_enabled() ) {
			( new \MarketBasketAnalysis\WooCommerce\Service\Mining\DriftReportRecorder( $GLOBALS['wpdb'] ) )->register_hooks();
		}

		// Public / storefront surface — shortcode + Gutenberg block.
		( new \MarketBasketAnalysis\WooCommerce\Frontend\FbtShortcode() )->register_hooks();
		( new \MarketBasketAnalysis\WooCommerce\Frontend\FbtBlock() )->register_hooks();
		// One-click product-page placement of the same widget. Opt-in:
		// prints nothing until the merchant switches it on.
		( new \MarketBasketAnalysis\WooCommerce\Frontend\FbtAutoPlacement() )->register_hooks();
		( new \MarketBasketAnalysis\WooCommerce\Frontend\BundleBuilderShortcode() )->register_hooks();
		( new \MarketBasketAnalysis\WooCommerce\Frontend\BundleBuilderBlock() )->register_hooks();

		// Bundle discount parity (Strategy A): auto-apply the coupon an enabled
		// bundle proposal created, the moment every one of its component
		// products is in the cart (and remove it when the shopper drops one), so
		// the price drops behind the FBT widget without a code. The coupon
		// itself is created / torn down by Service\Mining\BundleCouponManager
		// when a proposal is enabled / disabled from the Bundle Proposals page;
		// this only reads the active-coupon registry on the cart-calculate hook.
		( new \MarketBasketAnalysis\WooCommerce\Storefront\BundleCouponAutoApply() )->register_hooks();

		// The bundle builder block's discount: the block posts what the
		// shopper picked, and the cart charges the same discount the block
		// shows (as a negative fee), priced server-side from saved settings.
		( new \MarketBasketAnalysis\WooCommerce\Storefront\BundleBuilderDiscount() )->register_hooks();

		// REST API surface for agents + custom backends. Registers
		// /wp-json/marketbasketanalysis/v1/recommendations and
		// /substitutions with Bearer-token auth against
		// mbawoo_api_keys. Loaded on every request, not just admin,
		// since the REST endpoints are public-facing.
		( new \MarketBasketAnalysis\WooCommerce\Rest\RestApi() )->register_hooks();

		// ACP (Agentic Commerce Protocol) surface. Serves ACP-shaped
		// recommendation + substitution responses under the marketbasketanalysis/acp/v1
		// REST namespace, matching the Shopify app's /api/acp/v1/* so a
		// single agent contract works across both platforms. Same
		// Bearer + mbawoo_api_keys auth as the native agent routes above:
		// the data is the merchant's own store data.
		// The companion /.well-known/agentic-commerce discovery document
		// is served by AcpDiscovery (it lives at the site root, outside
		// the /wp-json REST router) on parse_request.
		( new \MarketBasketAnalysis\WooCommerce\Rest\AcpController() )->register_hooks();
		( new \MarketBasketAnalysis\WooCommerce\Rest\AcpDiscovery() )->register_hooks();

		// Storefront PDP rationale endpoint, ported from the Shopify
		// /api/v1/rationale route. Lives in its own controller class
		// (not the RestApi monolith) because it has its own service
		// layer (PromptBuilder, Generator, Cache) and the 300ms
		// budget pattern is easier to read when the handler is
		// isolated.
		( new \MarketBasketAnalysis\WooCommerce\Rest\RationaleController() )->register_hooks();

		// Bundle inventory forecast endpoint (#19 Phase 3).
		if ( FeatureFlags::forecasts_enabled() ) {
			( new \MarketBasketAnalysis\WooCommerce\Rest\ForecastController() )->register_hooks();
		}


		// Experiments product (fbt_recs surface). Storefront impression
		// beacon + order-to-impression conversion attribution. The split
		// itself is applied inside Frontend\FbtShortcode at render time;
		// these two surfaces own the measurement plumbing.
		if ( FeatureFlags::experiments_enabled() ) {
			( new \MarketBasketAnalysis\WooCommerce\Rest\ExperimentImpressionController() )->register_hooks();
		}
		if ( FeatureFlags::experiments_enabled() ) {
			( new \MarketBasketAnalysis\WooCommerce\Service\Experiment\Conversion( $GLOBALS['wpdb'] ) )->register_hooks();
		}

		// Post-purchase upsell: also listens on woocommerce_thankyou
		// (priority 20, after the order summary) and renders 1-3 add-on
		// recommendations for the just-placed order, each with a
		// one-click add-to-cart CTA. Reads the same scored
		// recommendation source as the PDP "Frequently bought together"
		// widget (Frontend\RecommendationsResolver), limited to order-based
		// pairs at or above the evidence floor. Opt-in per store: renders
		// nothing until the merchant switches it on in Settings (off by
		// default), when there are no completed mining jobs, or when
		// every candidate was already on the order.
		if ( FeatureFlags::post_purchase_enabled() ) {
			( new \MarketBasketAnalysis\WooCommerce\Storefront\PostPurchaseRenderer() )->register_hooks();
		}

			// Slide-out cart drawer (storefront). Opt-in mini-cart on
			// cart-bearing pages with a free-shipping / AOV progress bar
			// and 1-3 in-cart upsells that recompute when the cart
			// changes. Reads + updates the native cart via the WooCommerce
			// Store API; the upsells reuse the same scored opportunities
			// the PDP "Frequently bought together" widget does
			// (Frontend\RecommendationsResolver). Free-tier surface, gated
			// only on the mbawoo_cart_drawer_enabled toggle (off by default
			// since it injects a storefront affordance the theme didn't
			// ship). Renders nothing, and leaves the native cart fully
			// intact, when disabled.
			( new \MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer() )->register_hooks();
			// REST surface that recomputes the drawer's in-cart upsells
			// for the live cart (excludes items already in the cart).
			( new \MarketBasketAnalysis\WooCommerce\Rest\CartDrawerController() )->register_hooks();


		// Tier 1 — Slack + Linear OAuth callback + webhook REST endpoints
		// (full build only; both controllers are pruned from the
		// WordPress.org build).

		// Tier 2 — Real-time personalization REST surface: DEFERRED. Rest\PersonalizationController
		// was never built — instantiating it fatally crashed boot. Re-add once the class exists.

		// Tier 2/3 — Notion / Salesforce / HubSpot OAuth + webhook routes.
		if ( FeatureFlags::integrations_enabled() ) {
			( new \MarketBasketAnalysis\WooCommerce\Rest\ConnectorIntegrationController() )->register_hooks();
		}

		// Theme template tags (procedural functions). Loaded once at
		// boot so theme files can call them from any context.
		require_once MBAWOO_PLUGIN_DIR . 'includes/template-functions.php';

		// Scheduled mining via WP-Cron. The dispatcher checks the
		// schedule + orders-velocity trigger on its hourly tick.
		( new \MarketBasketAnalysis\WooCommerce\Cron\Dispatcher() )->register_hooks();

		// Tier 1 — autonomous merchandising agent cron scheduler.
		// Registers mbawoo_reports_agent_tick on the configured recurrence;
		// the handler instantiates the agent + drains a planner pass.
		if ( FeatureFlags::autonomous_agent_enabled() ) {
			( new \MarketBasketAnalysis\WooCommerce\Cron\AgentScheduler() )->register_hooks();
		}

		// Tier 2/3 — hourly Notion page sync (the four MBA pages get
		// their bodies replaced from the latest cached weekly plan /
		// forecast / rationale rows). Skips silently if Notion isn't
		// connected for the store.
		if ( FeatureFlags::integrations_enabled() ) {
			( new \MarketBasketAnalysis\WooCommerce\Cron\NotionPageSync() )->register_hooks();
		}

		// Tier 2 — scheduled catalog enrichment scan. Daily tick that ranks
		// thin listings into the enrichment review queue as pending
		// suggestions. Opt-in (mbawoo_enrichment_scan_enabled) and
		// BYO-key-required; self-schedules / unschedules to match the opt-in,
		// the same runtime-adaptive pattern AgentScheduler uses.
		if ( FeatureFlags::catalog_tools_enabled() ) {
			( new \MarketBasketAnalysis\WooCommerce\Cron\EnrichmentScanCron() )->register_hooks();
		}

		// Background mining runner. Registered on EVERY request context
		// (not just admin) because the out-of-band job dispatched by the
		// Jobs page fires on wp-cron.php or Action Scheduler's queue
		// runner — neither of which is an admin request. Without this,
		// queued jobs would never execute on the WP-Cron fallback path.
		( new \MarketBasketAnalysis\WooCommerce\Admin\JobsPage() )->register_async_runner();

		// Job-completion notifications (email + webhook). Listens
		// on the mbawoo_job_completed / mbawoo_job_failed actions
		// JobRunner fires; silent when neither channel is configured.
		( new \MarketBasketAnalysis\WooCommerce\Notifications\Notifier() )->register_hooks();

		// Post-install email sequence handlers. The activator schedules
		// T+1d / T+3d / T+7d single events at activation time; this
		// call wires the action listeners cron fires into the send
		// methods. Loaded on every request because WP-Cron runs on
		// front-end traffic.
		( new \MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence() )->register_hooks();

		// Weekly plan email digest (#13 Phase 2B). Daily wp_cron tick
		// with a 7-day debounce; dispatches the cached weekly plan to
		// the configured recipient. Constructed with the real wpdb so
		// the scheduler can read the email log table.
		global $wpdb;
		$weekly_plan_renderer  = new \MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlanEmailRenderer();
		$weekly_plan_service   = new \MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlan( $wpdb );
		$weekly_plan_mailer    = new \MarketBasketAnalysis\WooCommerce\Service\Mail\WeeklyPlanMailer( $wpdb, $weekly_plan_service, $weekly_plan_renderer );
		$weekly_plan_scheduler = new \MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlanEmailScheduler( $wpdb, $weekly_plan_mailer );
		$weekly_plan_scheduler->register_hooks();

		// Wave 2 parity: 14-day attribution worker. Listens on order
		// status transitions to credit line-item revenue to pending
		// typed-action executions; the hourly cron tick closes the
		// 14-day window for rows that have rolled past.
		( new \MarketBasketAnalysis\WooCommerce\Service\Assistant\AttributionTracker( $wpdb ) )->register_hooks();

		// Reports attribution capture. A DISTINCT worker from the weekly-plan
		// tracker above: it listens on the same order-status transitions but
		// credits the standing recommendation surface (activated bundle
		// coupons + active recommended pairs) by writing idempotent
		// wp_mbawoo_reports_attributed_order rows the Reports page reads. Wired
		// on every request because order-status hooks fire on front-end +
		// cron contexts, not just admin. Best-effort + non-fatal.
		( new \MarketBasketAnalysis\WooCommerce\Service\Reporting\AttributionCapture(
			$wpdb,
			new \MarketBasketAnalysis\WooCommerce\Repository\AttributedOrderRepository( $wpdb )
		) )->register_hooks();

		// WP-CLI commands (mining, queue ops, key admin). Only loaded
		// under wp-cli to keep web requests slim.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'mbawoo', \MarketBasketAnalysis\WooCommerce\Cli\Commands::class );
		}

		$this->booted = true;
	}
}
