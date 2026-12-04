<?php
/**
 * Resumable setup hub for the MBA WooCommerce plugin.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\AutoRun;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\SetupTipsOptIn;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\OnboardingSignals;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\OnboardingStepModel;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\OnboardingThreshold;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\ResultsMetrics;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\StepRenderContext;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\StoreMetrics;
use MarketBasketAnalysis\WooCommerce\Diagnostics\DiagnosticEvents;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\Steps\StepBodyDispatcher;
use MarketBasketAnalysis\WooCommerce\Admin\Onboarding\Steps\StepRenderHelpers;
use MarketBasketAnalysis\WooCommerce\Ai\AiClientFactory;
use MarketBasketAnalysis\WooCommerce\Repository\AttributedOrderRepository;
use MarketBasketAnalysis\WooCommerce\Repository\BundleProposalRepository;
use MarketBasketAnalysis\WooCommerce\Repository\JobRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;
use MarketBasketAnalysis\WooCommerce\Service\Enrichment\Enricher;
use MarketBasketAnalysis\WooCommerce\Service\Mining\BundleProposalService;
use MarketBasketAnalysis\WooCommerce\Storefront\StorefrontDeepLink;

/**
 * The WooCommerce port of the onboarding-v2 BigCommerce wizard
 * (app/routes/app.onboarding.tsx + the stepModel / step components). It is the
 * route-shell-equivalent: a slim page that
 *
 *   - resolves the live SIGNALS once (the "loader" half),
 *   - derives the step SEQUENCE, statuses, titles, and done-notes from the
 *     SINGLE declarative registry in Onboarding\OnboardingStepModel (the
 *     uniform run -> review -> widget sequence; the old standalone welcome
 *     step is merged into the run opener),
 *   - starts the ZERO-DECISION FIRST ANALYSIS: a virgin store gets its first
 *     analysis enqueued on the merchant's first load of this screen (the
 *     load- hook, maybe_auto_run; never at plugin activation), guarded by
 *     Onboarding\AutoRun (the kill-switch, the any-prior-job skip, and the
 *     virgin-onboarding check),
 *   - renders the page shell + the registry-driven step renderer (one active
 *     step at a time, its body dispatched by Onboarding\Steps\StepBodyDispatcher
 *     to a focused per-step renderer), and
 *   - handles the resume / dismiss / complete / restart transitions plus the
 *     in-hub mining run + poll over admin-ajax.
 *
 * STAGE-1 BUG-FIXES carried from the refactored template (the placeholder was
 * ported from the PRE-refactor BC onboarding, so it had the same bugs):
 *   - SKIP IS RETIRED: a step resolves to done / active / todo only; there is
 *     no "Skip this step" affordance and no "skipped" status. The persisted map
 *     keeps only explicit "done" marks (a legacy "skipped" entry is ignored).
 *   - B1: the Re-run setup copy is honest about what it clears (jobs,
 *     opportunities, substitutions, rules, and bundle proposals), and the wipe
 *     actually clears all of those.
 *   - B3: every persisted write is create-or-update safe (update_option creates
 *     the option when missing).
 *   - B5: each bundled review row deep-links to ITS OWN bundle's storefront
 *     page, not one shared URL.
 *   - B8: the projected monthly figure is LABELLED (est. profit lift) so a
 *     value is never shown styled as profit without saying so.
 *   - B6/B7 live on the Bundle Proposals approve flow (the single WC code path
 *     for bundle creation): the merchant-edited name + description are saved
 *     onto the proposal before approve, and the description goes live with the
 *     bundle.
 *
 * LEGACY STATE RESOLVES HARMLESSLY: a persisted cursor or status-map entry
 * from the retired pre-v2 sequence ("welcome", "run-analysis", "ai-key",
 * "ai-bundles", "ai-key-2", "done") no longer maps to a live step; the model
 * falls a stale cursor back to the first not-done step and never consults the
 * stale map entries.
 *
 * Resume / dismiss / complete persist in four site-level options (seeded empty
 * in Activator::seed_defaults):
 *   - OPT_STEP         resume cursor (the step key last viewed)
 *   - OPT_STEP_STATUS  JSON map stepKey -> "done"
 *   - OPT_DISMISSED_AT unix ts set by "I'll finish later"
 *   - OPT_COMPLETED_AT unix ts set by "Finish setup"
 *
 * Render style: native WP `.card` surface, WP accent (#2271b1),
 * `.button button-primary` CTAs, inline styles.
 */
final class OnboardingHub {

	/** Admin page slug for the hub. Reachable via admin.php?page=mbawoo-onboarding. */
	public const SLUG = 'mbawoo-onboarding';

	// Site-level option keys. Seeded empty by Activator::seed_defaults();
	// backfilled in place by Activator::maybe_upgrade() on version bump.
	public const OPT_STEP         = 'mbawoo_onboarding_step';
	public const OPT_STEP_STATUS  = 'mbawoo_onboarding_step_status';
	public const OPT_DISMISSED_AT = 'mbawoo_onboarding_dismissed_at';
	public const OPT_COMPLETED_AT = 'mbawoo_onboarding_completed_at';

	// admin-post action names. Each handler re-checks capability + nonce.
	// (The pre-v2 set-ai-engine action is retired with the ai-bundles step:
	// the low-order fork's AI run passes engine=ai_catalog on the run action
	// instead of flipping the store's default engine option.)
	public const ACTION_SET_STEP = 'mbawoo_onboarding_set_step';
	public const ACTION_DISMISS  = 'mbawoo_onboarding_dismiss';
	public const ACTION_COMPLETE = 'mbawoo_onboarding_complete';
	public const ACTION_RESTART  = 'mbawoo_onboarding_restart';

	/** Home's "Run your first analysis": start a run, then open the progress screen. */
	public const ACTION_RUN_FIRST = 'mbawoo_onboarding_run_first';
	public const NONCE_RUN_FIRST  = 'mbawoo_onboarding_run_first_nonce';

	/** One click: show Frequently bought together on every product page. */
	public const ACTION_PLACE_WIDGET = 'mbawoo_onboarding_place_widget';
	public const NONCE_PLACE_WIDGET  = 'mbawoo_onboarding_place_widget_nonce';

	/**
	 * admin-ajax actions backing the in-hub mining run, so the merchant runs
	 * the job and watches a live progress bar WITHOUT leaving the hub,
	 * mirroring the BigCommerce InlineMiningRun. RUN starts a job and returns
	 * its id; STATUS is the read-only poll the hub JS hits every 2s.
	 */
	public const AJAX_RUN_JOB    = 'mbawoo_onboarding_run_job';
	public const AJAX_JOB_STATUS = 'mbawoo_onboarding_job_status';

	// Distinct nonce actions for the two AJAX surfaces (run = state-changing
	// POST, status = read-only GET), so a leaked read-only nonce cannot be
	// replayed to trigger a run.
	private const NONCE_RUN_JOB    = 'mbawoo_onboarding_run_job_nonce';
	private const NONCE_JOB_STATUS = 'mbawoo_onboarding_job_status_nonce';

	/** Script handle for the in-hub run-and-poll JS, enqueued on the hub only. */
	private const SCRIPT_HANDLE = 'mbawoo-onboarding-run';

	// One shared nonce action per admin-post action. Kept distinct so a leaked
	// nonce for one transition can't be replayed against another. SET_STEP is
	// public so the extracted step renderers can build their onward-navigation
	// forms (including the hidden auto-advance form and the low-order fork's
	// "Continue setup" choice).
	public const NONCE_SET_STEP  = 'mbawoo_onboarding_set_step_nonce';
	private const NONCE_DISMISS  = 'mbawoo_onboarding_dismiss_nonce';
	private const NONCE_COMPLETE = 'mbawoo_onboarding_complete_nonce';
	public const NONCE_RESTART   = 'mbawoo_onboarding_restart_nonce';

	/**
	 * Minimum completed orders for the data-driven aha path (the client-safe
	 * DEFAULT). Re-exported from the step model so external readers keep one
	 * reference; the hub itself resolves the EFFECTIVE value through
	 * OnboardingThreshold::resolve_min_orders(), which honors the
	 * MBAWOO_MIN_ORDERS_FOR_ANALYSIS constant + the mbawoo_min_orders_for_analysis
	 * filter, and consumes it only where has_enough_orders is computed.
	 */
	public const MIN_ORDERS_FOR_ANALYSIS = OnboardingStepModel::MIN_ORDERS_FOR_ANALYSIS;

	/** Trailing window (days) for the windowed order count. */
	private const ORDER_WINDOW_DAYS = 90;

	/** Order status the miner ingests + counts for the aha branch. */
	private const ORDER_STATUS = 'completed';

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Per-request cache of the latest mbawoo_jobs row (job_id, status, engine,
	 * transactions_analyzed), so signals() and the run-step enrichment read
	 * ONE query. False = not fetched yet; null = no job rows.
	 *
	 * @var array<string, mixed>|null|false
	 */
	private array|null|false $latest_job_row = false;

	// ------------------------------------------------------------------
	// Hook registration
	// ------------------------------------------------------------------

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 64 );

		add_action( 'admin_post_' . self::ACTION_SET_STEP, array( $this, 'handle_set_step' ) );
		add_action( 'admin_post_' . self::ACTION_DISMISS, array( $this, 'handle_dismiss' ) );
		add_action( 'admin_post_' . self::ACTION_COMPLETE, array( $this, 'handle_complete' ) );
		add_action( 'admin_post_' . self::ACTION_RESTART, array( $this, 'handle_restart' ) );
		add_action( 'admin_post_' . self::ACTION_RUN_FIRST, array( $this, 'handle_run_first' ) );
		add_action( 'admin_post_' . self::ACTION_PLACE_WIDGET, array( $this, 'handle_place_widget' ) );

		// In-hub mining run: a logged-in admin starts the job and polls its
		// status, both over admin-ajax. No nopriv handlers (admins only).
		add_action( 'wp_ajax_' . self::AJAX_RUN_JOB, array( $this, 'ajax_run_job' ) );
		add_action( 'wp_ajax_' . self::AJAX_JOB_STATUS, array( $this, 'ajax_job_status' ) );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_run_assets' ) );

		// Opt-in "Email me setup tips for the first week" checkbox
		// (unchecked by default) and its admin-post handler.
		( new SetupTipsOptIn() )->register_hooks();
	}

	/**
	 * Register the hub as a hidden admin page: parent slug `null` keeps it out
	 * of the WC submenu (it is a redirect/banner target, not a nav tab, exactly
	 * like the BigCommerce wizard), while still wiring the render callback.
	 */
	public function register_menu(): void {
		$hook = add_submenu_page(
			'',
			__( 'Set up MarketBasketAnalysis', 'marketbasketanalysis' ),
			__( 'Set up MarketBasketAnalysis', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);

		// The first analysis starts on the merchant's first load of this
		// screen (never at plugin activation). The load- hook fires
		// before any output, only for this screen.
		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, array( $this, 'set_admin_title' ) );
			add_action( 'load-' . $hook, array( $this, 'maybe_auto_run' ) );
		}
	}

	/**
	 * A page with no parent menu never gets its title into the `$title`
	 * global, so admin-header.php passes null to strip_tags() (a PHP 8.1+
	 * deprecation notice under WP_DEBUG) and the browser tab reads blank.
	 * Set it before the admin header renders.
	 */
	public function set_admin_title(): void {
		global $title;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- supplies the core admin page title that WordPress leaves unset for a page with no parent menu.
		$title = __( 'Set up MarketBasketAnalysis', 'marketbasketanalysis' );
	}

	/**
	 * Zero-decision first analysis, started on the merchant's first load
	 * of the setup screen. Every guard lives in Onboarding\AutoRun: the
	 * MBAWOO_AUTO_RUN_ON_INSTALL / mbawoo_auto_run_on_install kill switch,
	 * the virgin-onboarding check (so "Re-run setup" can never trigger a
	 * surprise run), and the any-prior-job skip (so it runs at most once;
	 * a two-tab race converges on at most one cheap duplicate). Never
	 * throws.
	 */
	public function maybe_auto_run(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			return;
		}
		( new AutoRun( $this->wpdb ) )->ensure_install_analysis_enqueued();
	}

	// ------------------------------------------------------------------
	// Persisted-state accessors (the "loader" half of the BC route)
	// ------------------------------------------------------------------

	public static function is_completed(): bool {
		return '' !== (string) get_option( self::OPT_COMPLETED_AT, '' );
	}

	public static function is_dismissed(): bool {
		return '' !== (string) get_option( self::OPT_DISMISSED_AT, '' );
	}

	public static function cursor(): string {
		return (string) get_option( self::OPT_STEP, '' );
	}

	/**
	 * The merchant engaged with onboarding (dismissed it OR advanced a step)
	 * but has not finished. Drives the resumable "Finish setup" banner on the
	 * Overview.
	 */
	public static function show_finish_setup(): bool {
		if ( self::is_completed() ) {
			return false;
		}
		return self::is_dismissed() || '' !== (string) get_option( self::OPT_STEP, '' );
	}

	// ------------------------------------------------------------------
	// Real signals (the "loader" half resolves these once)
	// ------------------------------------------------------------------

	/**
	 * Snapshot of the live signals the step model resolves "done" from,
	 * resolved once per render / per recompute so the UI and the cursor math
	 * agree. Returns the typed OnboardingSignals the registry predicates read.
	 */
	private function signals(): OnboardingSignals {
		$jobs_table = $this->wpdb->prefix . 'mbawoo_jobs';

		$last_job = $this->latest_job_row();

		$has_completed_job = is_array( $last_job )
			&& JobRepository::STATUS_DONE === (string) ( $last_job['status'] ?? '' );

		// I8/B4: a REAL AI-bundle signal: at least one COMPLETED ai_catalog run.
		// A key plus order-mined opportunities is NOT this, and a later
		// order-mine run that moves the latest engine off ai_catalog does not
		// unset it.
		$ai_catalog_done = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE engine = %s AND status = %s',
				$jobs_table,
				'ai_catalog',
				JobRepository::STATUS_DONE
			)
		);

		$active_opps        = ( new OpportunityRepository( $this->wpdb ) )->count_active();
		$bundle_count       = $this->live_bundle_count();
		// Any usable AI: the merchant's own key, or MBA's managed AI.
		$llm_key_configured = ( new AiClientFactory() )->ai_available();
		$order_count        = $this->completed_order_count( is_array( $last_job ) ? $last_job : null );

		// The EFFECTIVE threshold: default 30, tunable per site via the
		// MBAWOO_MIN_ORDERS_FOR_ANALYSIS constant / mbawoo_min_orders_for_analysis
		// filter. Consumed ONLY here; the resolved boolean flows to every
		// consumer through the signals.
		$min_orders = OnboardingThreshold::resolve_min_orders();

		return new OnboardingSignals(
			OnboardingStepModel::parse_step_status( (string) get_option( self::OPT_STEP_STATUS, '' ) ),
			$llm_key_configured,
			is_array( $last_job ),
			$has_completed_job,
			$ai_catalog_done > 0,
			$active_opps,
			$bundle_count,
			$this->fbt_widget_enabled(),
			$order_count,
			( null !== $order_count && $order_count >= $min_orders )
		);
	}

	/**
	 * The latest mbawoo_jobs row (job_id, status, engine, transactions_analyzed),
	 * queried once per request, or null when no job exists. signals() and the
	 * run-step context enrichment share this read.
	 *
	 * @return array<string, mixed>|null
	 */
	private function latest_job_row(): ?array {
		if ( false !== $this->latest_job_row ) {
			return $this->latest_job_row;
		}
		$jobs_table = $this->wpdb->prefix . 'mbawoo_jobs';
		$row        = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT job_id, status, engine, transactions_analyzed
				 FROM %i
				 ORDER BY created_at DESC, job_id DESC LIMIT 1',
				$jobs_table
			),
			ARRAY_A
		);

		$this->latest_job_row = is_array( $row ) ? $row : null;
		return $this->latest_job_row;
	}

	/**
	 * Count of LIVE bundles (enabled or draft bundle proposals). Drives the
	 * review step's "done" signal (a bundle is live) + the welcome
	 * progressed-past predicate. 0 when the proposals table is absent.
	 */
	private function live_bundle_count(): int {
		$table = $this->wpdb->prefix . 'mbawoo_reports_bundle_proposal';
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE status IN ( %s, %s )",
				BundleProposalService::STATUS_ENABLED,
				BundleProposalService::STATUS_DRAFT
			)
		);
		return null === $count ? 0 : (int) $count;
	}

	/**
	 * Is the storefront widget live? True when the merchant switched on the
	 * one-click product-page placement (Frontend\FbtAutoPlacement), which the
	 * plugin can read. A block or shortcode the merchant placed by hand in
	 * the theme cannot be observed, so that path graduates the widget step
	 * only on its explicit "done" mark.
	 */
	private function fbt_widget_enabled(): bool {
		return \MarketBasketAnalysis\WooCommerce\Frontend\FbtAutoPlacement::is_enabled();
	}

	/**
	 * The first setup step that is not done yet ('run', 'review' or
	 * 'widget'), or '' when every step is done. Home names this step in its
	 * "Get started" strip.
	 */
	public function next_incomplete_step(): string {
		$signals = $this->signals();
		$keys    = OnboardingStepModel::build_step_keys( $signals->has_enough_orders, $signals->llm_key_configured );
		foreach ( OnboardingStepModel::resolve_statuses( $keys, $signals ) as $key => $status ) {
			if ( 'done' !== $status ) {
				return (string) $key;
			}
		}
		return '';
	}

	/**
	 * Completed-order count for the aha branch. Counts the SAME status the miner
	 * ingests ('completed') so the threshold and the mining corpus agree.
	 * Best-effort (returns null when nothing is derivable):
	 *   1. windowed COUNT(DISTINCT order_id) over wc_order_product_lookup;
	 *   2. wc_orders_count('completed') when the analytics table is absent;
	 *   3. the latest job row's analyzed transaction count.
	 *
	 * @param array<string, mixed>|null $last_job Latest mbawoo_jobs row (ARRAY_A) or null.
	 */
	private function completed_order_count( ?array $last_job ): ?int {
		$windowed = $this->windowed_completed_order_count();
		if ( null !== $windowed ) {
			return $windowed;
		}

		if ( function_exists( 'wc_orders_count' ) ) {
			$count = wc_orders_count( self::ORDER_STATUS );
			if ( is_numeric( $count ) ) {
				return (int) $count;
			}
		}

		if ( is_array( $last_job ) && isset( $last_job['transactions_analyzed'] ) ) {
			$analyzed = (int) $last_job['transactions_analyzed'];
			if ( $analyzed > 0 ) {
				return $analyzed;
			}
		}

		return null;
	}

	/**
	 * COUNT(DISTINCT order_id) of completed orders in the trailing window, over
	 * wc_order_product_lookup joined to the order table. Mirrors the
	 * HPOS-vs-legacy branch in OrderExtractor so onboarding counts what the
	 * miner mines. Returns null when the analytics table is absent.
	 */
	private function windowed_completed_order_count(): ?int {
		$prefix       = $this->wpdb->prefix;
		$lookup_table = "{$prefix}wc_order_product_lookup";

		if ( ! $this->table_exists( $lookup_table ) ) {
			return null;
		}

		$cutoff            = gmdate( 'Y-m-d H:i:s', time() - ( self::ORDER_WINDOW_DAYS * DAY_IN_SECONDS ) );
		$orders_table_hpos = "{$prefix}wc_orders";
		$has_hpos          = $this->table_exists( $orders_table_hpos );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $has_hpos ) {
			$sql  = "SELECT COUNT(DISTINCT lookup.order_id)
					FROM {$prefix}wc_order_product_lookup AS lookup
					INNER JOIN {$orders_table_hpos} AS o ON o.id = lookup.order_id
					WHERE o.status = %s
					  AND o.date_created_gmt >= %s";
			$args = array( self::ORDER_STATUS, $cutoff );
		} else {
			$sql  = "SELECT COUNT(DISTINCT lookup.order_id)
					FROM {$prefix}wc_order_product_lookup AS lookup
					INNER JOIN {$this->wpdb->posts} AS p ON p.ID = lookup.order_id
					WHERE p.post_type = 'shop_order'
					  AND p.post_status = %s
					  AND p.post_date_gmt >= %s";
			$args = array( 'wc-' . self::ORDER_STATUS, $cutoff );
		}
		// phpcs:enable

		$count = $this->wpdb->get_var( $this->wpdb->prepare( $sql, ...$args ) );
		if ( null === $count ) {
			return null;
		}
		return (int) $count;
	}

	/** SHOW TABLES check (uncached; this runs at most once per hub render). */
	private function table_exists( string $table ): bool {
		$found = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->wpdb->esc_like( $table ) )
		);
		return ! ( null === $found || '' === $found );
	}

	// ------------------------------------------------------------------
	// admin-post handlers
	// ------------------------------------------------------------------

	private function guard( string $nonce_action ): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( $nonce_action );
	}

	/** Redirect back to the hub, optionally carrying the resume cursor. */
	private function redirect_to_hub( string $step = '' ): void {
		$args = array( 'page' => self::SLUG );
		if ( '' !== $step ) {
			$args['step'] = $step;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Redirect back to the Overview. */
	private function redirect_to_overview(): void {
		wp_safe_redirect( admin_url( 'admin.php?page=' . AdminMenu::SLUG_ROOT ) );
		exit;
	}

	public function handle_set_step(): void {
		$this->guard( self::NONCE_SET_STEP );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard() via check_admin_referer.
		$step = sanitize_key( (string) ( $_POST['step'] ?? '' ) );

		// mark_done whitelist: only "run" may be explicitly marked done (the
		// low-order "Wait and re-run later" choice, where a store without
		// enough orders deliberately moves on without a completed job). A
		// whitelist so advancing past review / widget never falsely marks
		// those done. Mirrors the BC set-step markDone handling.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard() via check_admin_referer.
		$mark_done = sanitize_key( (string) ( $_POST['mark_done'] ?? '' ) );
		if ( 'run' === $mark_done ) {
			$map        = OnboardingStepModel::parse_step_status( (string) get_option( self::OPT_STEP_STATUS, '' ) );
			$map['run'] = 'done';
			$encoded    = wp_json_encode( $map );
			if ( is_string( $encoded ) ) {
				// B3: update_option creates the option when missing.
				update_option( self::OPT_STEP_STATUS, $encoded );
			}
		}

		if ( '' !== $step ) {
			// B3: update_option creates the option when missing, so the resume
			// cursor write is safe even before seed_defaults has run.
			update_option( self::OPT_STEP, $step );
		}
		$this->redirect_to_hub( $step );
	}

	public function handle_dismiss(): void {
		$this->guard( self::NONCE_DISMISS );

		update_option( self::OPT_DISMISSED_AT, time() );
		$this->redirect_to_overview();
	}

	public function handle_complete(): void {
		$this->guard( self::NONCE_COMPLETE );

		update_option( self::OPT_COMPLETED_AT, time() );
		$this->redirect_to_overview();
	}

	/**
	 * Home's "Run your first analysis". Starts a run with the store's
	 * configured defaults, unless one is already queued or running, and
	 * opens the setup screen, which shows its progress. One click from Home
	 * to a running analysis; the merchant never has to find the Jobs page.
	 */
	public function handle_run_first(): void {
		$this->guard( self::NONCE_RUN_FIRST );

		$last   = $this->latest_job_row();
		$status = is_array( $last ) ? (string) ( $last['status'] ?? '' ) : '';
		if ( ! in_array( $status, array( JobRepository::STATUS_QUEUED, JobRepository::STATUS_RUNNING ), true ) ) {
			$job_id = ( new JobRepository( $this->wpdb ) )->create(
				array(
					'engine'           => $this->resolve_run_engine(),
					'window_days'      => max( 1, min( 730, (int) get_option( 'mbawoo_default_window_days', 90 ) ) ),
					'min_support'      => (float) get_option( 'mbawoo_min_support', '0.01' ),
					'min_confidence'   => (float) get_option( 'mbawoo_min_confidence', '0.30' ),
					'min_lift'         => (float) get_option( 'mbawoo_min_lift', '1.5' ),
					'max_itemset_size' => (int) get_option( 'mbawoo_max_itemset_size', 3 ),
					'max_rules'        => (int) get_option( 'mbawoo_max_rules', 5000 ),
				)
			);
			if ( $job_id > 0 ) {
				$this->dispatch_async( $job_id );
			}
		}
		// The merchant has engaged with setup: park the cursor on the run
		// step so the screen opens on the progress view.
		update_option( self::OPT_STEP, 'run' );
		$this->redirect_to_hub( 'run' );
	}

	/**
	 * One click from the setup screen: print Frequently bought together on
	 * every product page (Frontend\FbtAutoPlacement), and mark the widget
	 * step done. The merchant switches it off again in Settings.
	 */
	public function handle_place_widget(): void {
		$this->guard( self::NONCE_PLACE_WIDGET );

		update_option( \MarketBasketAnalysis\WooCommerce\Frontend\FbtAutoPlacement::OPT_ENABLED, 'yes' );
		update_option( self::OPT_STEP, 'widget' );
		$this->redirect_to_hub( 'widget' );
	}

	/**
	 * Re-run setup: a blank-slate start, confirmed client-side before it fires.
	 * Beyond clearing the onboarding timestamps + status map, it deletes the
	 * LOCAL signals that drive step completion so the wizard reopens as a
	 * brand-new setup at step 1 (0 of N done):
	 *
	 *   - mining jobs (wp_mbawoo_jobs) and everything a job produces locally: its
	 *     rules, opportunities, and substitutions (resets has_completed_job,
	 *     the ai_catalog signal, and active_opps);
	 *   - bundle proposals + their audit trail (resets the live-bundle count, so
	 *     the review step reads "todo" again).
	 *
	 * B1: the confirm copy names EXACTLY what is cleared (jobs, opportunities,
	 * substitutions, rules, and bundle proposals), and the wipe clears all of
	 * those, so the copy is honest. Orders are WooCommerce-owned and untouched,
	 * so the order-volume aha branch is preserved. The merchant's BYO AI key
	 * (a credential, not setup progress) is intentionally left in place,
	 * mirroring the BigCommerce restart.
	 *
	 * The deletes run inside a single SQL transaction in a FK-safe order
	 * (children before parents) so a partial wipe can't leave the wizard
	 * half-reset; the option writes follow once the data wipe has committed.
	 */
	public function handle_restart(): void {
		$this->guard( self::NONCE_RESTART );

		$this->wipe_local_signals();

		// The wiped jobs include the auto-run's job (when one ran), so drop
		// its recorded id too; a stale id must never label a future clicked
		// run as auto-started.
		delete_option( AutoRun::OPT_AUTO_RUN_JOB_ID );

		// Park the resume cursor on the first step ("run", the merged
		// welcome + first-analysis opener) so the active-step logic reopens
		// the wizard at the top. A NON-NULL cursor also keeps the
		// zero-decision auto-run backstop from firing after a restart (the
		// backstop requires fully virgin onboarding), so "Re-run setup" can
		// never trigger a surprise auto-run. The status map + the
		// completed/dismissed timestamps are cleared so nothing reads "done"
		// from a stale mark.
		update_option( self::OPT_STEP, 'run' );
		delete_option( self::OPT_STEP_STATUS );
		delete_option( self::OPT_COMPLETED_AT );
		delete_option( self::OPT_DISMISSED_AT );

		$this->redirect_to_hub( 'run' );
	}

	/**
	 * Delete the local mining + bundle data that drives step "done" state, in a
	 * single transaction. Children (rules, opportunities, substitutions, bundle
	 * audit) are deleted before their parents so the wipe stays FK-safe even if
	 * a future schema adds real foreign keys. Every table is local to this
	 * install, so there is nothing hosted to clear.
	 *
	 * B1: the bundle-proposal + audit tables are included in the wipe so the
	 * "this clears your bundles" promise in the confirm copy is true (the
	 * pre-refactor placeholder claimed to clear bundles but did not).
	 *
	 * Best-effort + self-healing: a non-transactional engine (MyISAM) still
	 * runs the DELETEs without the atomic guarantee, and the warm recommendation
	 * caches are flushed at the end so the storefront stops serving wiped data.
	 */
	private function wipe_local_signals(): void {
		$tables = array(
			// Children first, then parents.
			$this->wpdb->prefix . 'mbawoo_opportunities',
			$this->wpdb->prefix . 'mbawoo_substitutions',
			$this->wpdb->prefix . 'mbawoo_rules',
			$this->wpdb->prefix . 'mbawoo_jobs',
			$this->wpdb->prefix . 'mbawoo_reports_bundle_proposal_audit',
			$this->wpdb->prefix . 'mbawoo_reports_bundle_proposal',
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off destructive reset on an admin action; no cache layer applies.
		$this->wpdb->query( 'START TRANSACTION' );
		$ok = true;
		foreach ( $tables as $table ) {
			// Skip a table that does not exist (e.g. a site that never created
			// bundle proposals) so its absence does not roll the wipe back.
			if ( ! $this->table_exists( $table ) ) {
				continue;
			}
			// DELETE (not TRUNCATE) so the wipe participates in the transaction;
			// %i identifier placeholder keeps the table name parameterised.
			$result = $this->wpdb->query(
				$this->wpdb->prepare( 'DELETE FROM %i', $table )
			);
			if ( false === $result ) {
				$ok = false;
				break;
			}
		}
		if ( $ok ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- see START TRANSACTION above.
			$this->wpdb->query( 'COMMIT' );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- see START TRANSACTION above.
			$this->wpdb->query( 'ROLLBACK' );
		}

		\MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver::flush_recommendation_cache();
	}

	// ------------------------------------------------------------------
	// In-hub mining run (admin-ajax): start + poll, no navigation away
	// ------------------------------------------------------------------

	/**
	 * A job status in plain words, for the one status line on Home.
	 * Present tense, no em-dashes.
	 */
	public static function status_label( string $status ): string {
		switch ( $status ) {
			case JobRepository::STATUS_QUEUED:
				return __( 'waiting to start', 'marketbasketanalysis' );
			case JobRepository::STATUS_RUNNING:
				return __( 'running', 'marketbasketanalysis' );
			case JobRepository::STATUS_DONE:
				return __( 'done', 'marketbasketanalysis' );
			case JobRepository::STATUS_FAILED:
				return __( 'failed', 'marketbasketanalysis' );
			default:
				return $status;
		}
	}

	/** The four things a merchant is told an analysis does, in order. */
	public const STEP_READING = 0;
	public const STEP_FINDING = 1;
	public const STEP_RANKING = 2;
	public const STEP_DONE    = 3;

	/**
	 * Which of the four plain steps a run is on, from its status and the
	 * codes of the events it has recorded so far. Pure.
	 *
	 *   reading orders    queued, or running with nothing extracted yet
	 *   finding pairs     the orders are read (`extracted`, `engine_selected`)
	 *   ranking by profit the pairs are found (`mined`, `scored`, `persisted`)
	 *   done              the run finished
	 *
	 * @param string   $status Job status.
	 * @param string[] $codes  Codes of the run's diagnostic events, any order.
	 */
	public static function plain_step( string $status, array $codes ): int {
		if ( JobRepository::STATUS_DONE === $status ) {
			return self::STEP_DONE;
		}
		if ( array_intersect( array( 'mined', 'scored', 'persisted', 'ai_pairs_added', 'ai_sense_check' ), $codes ) !== array() ) {
			return self::STEP_RANKING;
		}
		if ( array_intersect( array( 'extracted', 'engine_selected' ), $codes ) !== array() ) {
			return self::STEP_FINDING;
		}
		return self::STEP_READING;
	}

	/**
	 * The plain-language line for a step. This is all the progress panel
	 * says; engine names, thresholds and event codes sit behind "Show
	 * technical details".
	 */
	public static function plain_step_label( int $step ): string {
		switch ( $step ) {
			case self::STEP_FINDING:
				return __( 'Finding pairs', 'marketbasketanalysis' );
			case self::STEP_RANKING:
				return __( 'Ranking by profit', 'marketbasketanalysis' );
			case self::STEP_DONE:
				return __( 'Done', 'marketbasketanalysis' );
			default:
				return __( 'Reading your orders', 'marketbasketanalysis' );
		}
	}

	/**
	 * Phase label for a job status and the events recorded so far: one of
	 * the four plain steps, or "Failed".
	 *
	 * @param string[] $codes Codes of the run's diagnostic events.
	 */
	private static function phase_label( string $status, array $codes = array() ): string {
		if ( JobRepository::STATUS_FAILED === $status ) {
			return __( 'The analysis did not finish', 'marketbasketanalysis' );
		}
		return self::plain_step_label( self::plain_step( $status, $codes ) );
	}

	/**
	 * Start a mining job from the hub and return its id as JSON, WITHOUT
	 * redirecting, so the wizard stays put and the hub JS can poll for live
	 * progress. The work dispatches OUT OF BAND on the SAME async runner the
	 * Jobs page uses. The engine is whatever the store has configured
	 * (mbawoo_default_engine), unless the POST carries an explicit engine (the
	 * low-order fork's AI choice sends ai_catalog), in which case that runs
	 * WITHOUT flipping the store's default. Either way the engine is
	 * whitelisted exactly as JobsPage::handle_run_job does.
	 */
	public function ajax_run_job(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		check_ajax_referer( self::NONCE_RUN_JOB, 'nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above via check_ajax_referer.
		$requested = sanitize_key( (string) ( $_POST['engine'] ?? '' ) );
		$engine    = $this->resolve_run_engine( $requested );
		$days      = max( 1, min( 730, (int) get_option( 'mbawoo_default_window_days', 90 ) ) );

		$jobs   = new JobRepository( $this->wpdb );
		$job_id = $jobs->create(
			array(
				'engine'           => $engine,
				'window_days'      => $days,
				'min_support'      => (float) get_option( 'mbawoo_min_support', '0.01' ),
				'min_confidence'   => (float) get_option( 'mbawoo_min_confidence', '0.30' ),
				'min_lift'         => (float) get_option( 'mbawoo_min_lift', '1.5' ),
				'max_itemset_size' => (int) get_option( 'mbawoo_max_itemset_size', 3 ),
				'max_rules'        => (int) get_option( 'mbawoo_max_rules', 5000 ),
			)
		);

		if ( $job_id === 0 ) {
			wp_send_json_error( array( 'message' => 'create_failed' ), 500 );
		}

		$this->dispatch_async( $job_id );

		wp_send_json_success(
			array(
				'jobId'  => $job_id,
				'status' => JobRepository::STATUS_QUEUED,
				'phase'  => self::phase_label( JobRepository::STATUS_QUEUED ),
			)
		);
	}

	/**
	 * Read-only status poll for the in-hub progress bar. Returns the job's
	 * status, a phase label, and the processed/total counts that drive the
	 * percent, mirroring the BigCommerce MiningProgress contract. Never mutates;
	 * verifies capability + the read-only status nonce. Dual path: with no
	 * job_id it resolves the latest job row so the bar can pick up the
	 * freshly-created running row before the run POST response is processed.
	 */
	public function ajax_job_status(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		check_ajax_referer( self::NONCE_JOB_STATUS, 'nonce' );

		$jobs = new JobRepository( $this->wpdb );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above via check_ajax_referer.
		$job_id = isset( $_GET['job_id'] ) ? (int) $_GET['job_id'] : 0;
		if ( $job_id <= 0 ) {
			$job_id = $this->latest_job_id();
		}
		if ( $job_id <= 0 ) {
			wp_send_json_success(
				array(
					'jobId'   => 0,
					'status'  => '',
					'running' => false,
				)
			);
		}

		$progress = $jobs->get_progress( $job_id );
		if ( $progress === null ) {
			wp_send_json_error( array( 'message' => 'not_found' ), 404 );
		}

		$status  = $progress['status'];
		$running = in_array(
			$status,
			array( JobRepository::STATUS_QUEUED, JobRepository::STATUS_RUNNING ),
			true
		);

		$total     = (int) $progress['total'];
		$processed = (int) $progress['processed'];
		$percent   = $total > 0 ? min( 100, (int) round( ( $processed / $total ) * 100 ) ) : null;

		// Strongest-pairs reveal on the terminal done tick only.
		$pairs = ( ! $running && JobRepository::STATUS_DONE === $status )
			? $this->strongest_pairs_payload( 3 )
			: array();

		// LIVE ACTIVITY feed: this job's diagnostic events (newest first), the
		// WooCommerce analog of the BigCommerce MiningProgress live activity
		// card. Bounded read each tick so the scrolling card fills in as the
		// run reports; [] when the run recorded nothing yet.
		$activity = $this->activity_events_payload( $job_id, 30 );
		$codes    = array_map( static fn ( array $event ): string => (string) $event['code'], $activity );
		$step     = self::plain_step( (string) $status, $codes );

		// When the run is done and no product in the results has a cost,
		// the panel says so once, with a link to where costs are entered.
		$no_cost = false;
		if ( ! $running && JobRepository::STATUS_DONE === $status ) {
			$summary = ( new OpportunityRepository( $this->wpdb ) )->summary();
			$no_cost = OpportunityNotice::NO_COST === OpportunityNotice::pick( false, $summary, false );
		}

		// Terminal failure kind: a spent provider rate-limit budget gets a
		// distinct, non-alarming message in the run panel instead of the
		// generic "the run failed" hint. Detected via the distinct diagnostic
		// code JobRunner records for a terminal LlmRateLimitException.
		$failure_kind = '';
		if ( ! $running && JobRepository::STATUS_FAILED === $status ) {
			$rate_limited = ( new DiagnosticEvents( $this->wpdb ) )->latest_by_code( 'rate_limited_terminal', $job_id );
			if ( $rate_limited !== null ) {
				$failure_kind = 'rate_limited';
			}
		}

		wp_send_json_success(
			array(
				'jobId'        => $job_id,
				'status'       => $status,
				'phase'        => self::phase_label( (string) $status, $codes ),
				'step'         => $step,
				'noCost'       => $no_cost,
				'running'      => $running,
				'processed'    => $processed,
				'total'        => $total,
				'percent'      => $percent,
				'rulesEmitted' => (int) $progress['rules_emitted'],
				'transactions' => (int) $progress['transactions_analyzed'],
				'pairs'        => $pairs,
				'activity'     => $activity,
				'failureKind'  => $failure_kind,
			)
		);
	}

	/**
	 * Compact live-activity payload for the in-hub LIVE ACTIVITY card: this
	 * job's most recent diagnostic events (newest first) projected to the flat
	 * shape the poller renders (a time, an optional phase chip, and the human
	 * message). Best-effort: [] when the diagnostics table is absent or the run
	 * recorded nothing. No detail JSON is forwarded, so nothing sensitive leaks
	 * into the feed.
	 *
	 * @return array<int, array{ts:string, phase:string, code:string, message:string}>
	 */
	private function activity_events_payload( int $job_id, int $limit ): array {
		if ( $job_id <= 0 ) {
			return array();
		}
		$events = ( new DiagnosticEvents( $this->wpdb ) )->query_events(
			array(
				'job_id' => $job_id,
				'limit'  => max( 1, $limit ),
			)
		);
		$out    = array();
		foreach ( $events as $event ) {
			$out[] = array(
				'ts'      => (string) ( $event['ts'] ?? '' ),
				'phase'   => (string) ( $event['phase'] ?? '' ),
				'code'    => (string) ( $event['code'] ?? '' ),
				'message' => (string) ( $event['message'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Build the strongest-pairs payload for the in-hub reveal: the top mined
	 * opportunities resolved to product labels + their confidence. Reuses the
	 * same build_top_opportunities resolver the review step uses.
	 *
	 * @return array<int, array{antecedent:string, consequent:string, confidence:int}>
	 */
	private function strongest_pairs_payload( int $limit ): array {
		$opps = $this->build_top_opportunities( max( 1, $limit ) );
		$out  = array();
		foreach ( $opps as $opp ) {
			$confidence = $opp['confidence'] !== null
				? (int) round( max( 0.0, min( 1.0, (float) $opp['confidence'] ) ) * 100 )
				: 0;
			$out[]      = array(
				'antecedent' => (string) $opp['antecedent'],
				'consequent' => (string) $opp['consequent'],
				'confidence' => $confidence,
			);
		}
		return $out;
	}

	/**
	 * Resolve the engine the hub run uses: an explicitly requested engine
	 * when it passes the whitelist (the low-order fork's ai_catalog run),
	 * else the configured default, whitelisted exactly as
	 * JobsPage::handle_run_job does.
	 */
	private function resolve_run_engine( string $requested = '' ): string {
		$allowed = \MarketBasketAnalysis\WooCommerce\Mining\EngineFactory::runnable();
		if ( '' !== $requested && in_array( $requested, $allowed, true ) ) {
			return $requested;
		}
		$engine = (string) get_option( 'mbawoo_default_engine', 'fp_growth' );
		return in_array( $engine, $allowed, true ) ? $engine : 'fp_growth';
	}

	/**
	 * Enqueue the mining run on a background request, identical to
	 * JobsPage::dispatch_async: Action Scheduler when present, else a WP-Cron
	 * one-off nudged by spawn_cron(). Either way the work runs on
	 * JobsPage::run_job_async off this request thread.
	 */
	private function dispatch_async( int $job_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( JobsPage::RUN_HOOK, array( $job_id ), 'marketbasketanalysis' );
			return;
		}
		if ( ! wp_next_scheduled( JobsPage::RUN_HOOK, array( $job_id ) ) ) {
			wp_schedule_single_event( time(), JobsPage::RUN_HOOK, array( $job_id ) );
			if ( function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}
		}
	}

	/** The id of the most recent job row, or 0 when none exists. */
	private function latest_job_id(): int {
		$jobs_table = $this->wpdb->prefix . 'mbawoo_jobs';
		$id         = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT job_id FROM %i ORDER BY job_id DESC LIMIT 1',
				$jobs_table
			)
		);
		return null === $id ? 0 : (int) $id;
	}

	/**
	 * Enqueue the in-hub run-and-poll script, on the hub screen only. The script
	 * is a tiny dependency-free starter + poller (no jQuery), shipped as
	 * committed source under assets/ (no build step, no CDN, WP.org compliant).
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_run_assets( string $hook_suffix ): void {
		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id   = $screen !== null ? (string) $screen->id : '';
		$on_our_page = strpos( $hook_suffix, self::SLUG ) !== false
			|| strpos( $screen_id, self::SLUG ) !== false;
		if ( ! $on_our_page ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'assets/js/onboarding-run.js', MBAWOO_PLUGIN_FILE ),
			array(),
			MBAWOO_VERSION,
			true
		);
		wp_localize_script(
			self::SCRIPT_HANDLE,
			'mbawooOnboardingRun',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'runAction'    => self::AJAX_RUN_JOB,
				'statusAction' => self::AJAX_JOB_STATUS,
				'runNonce'     => wp_create_nonce( self::NONCE_RUN_JOB ),
				'statusNonce'  => wp_create_nonce( self::NONCE_JOB_STATUS ),
				'interval'     => 2000,
				'i18n'         => array(
					/* translators: 1: processed count, 2: total count, 3: percentage (0-100) */
					'progress'      => __( '%1$s of %2$s orders read (%3$s percent)', 'marketbasketanalysis' ),
					/* translators: %s: processed count */
					'processed'     => __( '%s orders read', 'marketbasketanalysis' ),
					'starting'      => __( 'Reading your orders', 'marketbasketanalysis' ),
					'running'       => __( 'Finding pairs', 'marketbasketanalysis' ),
					'complete'      => __( 'Done', 'marketbasketanalysis' ),
					'completeSub'   => __( 'Your analysis is done. Your opportunities are ready.', 'marketbasketanalysis' ),
					'activityEmpty' => __( 'Waiting for the first activity from your run.', 'marketbasketanalysis' ),
					'failed'        => __( 'The analysis did not finish. Run it again; the technical details say what went wrong.', 'marketbasketanalysis' ),
					'rateLimited'   => __( 'The run paused for the AI provider rate limit and it did not clear in time. This is expected under heavy load. Wait a few minutes, then run the analysis again.', 'marketbasketanalysis' ),
					/* translators: %s: confidence percentage (0-100) */
					'pairConf'      => __( '%s percent of buyers add it', 'marketbasketanalysis' ),
					'pairAnd'       => __( 'and', 'marketbasketanalysis' ),
				),
			)
		);
	}

	// ------------------------------------------------------------------
	// Render: page shell + registry-driven step renderer
	// ------------------------------------------------------------------

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'marketbasketanalysis' ) );
		}

		// The first analysis (if any) was already enqueued on this screen's
		// load- hook (maybe_auto_run), before this render. Drop the
		// latest-job cache so this render sees it (the merchant sees
		// progress, not a Run button, on their first open).
		$this->latest_job_row = false;

		$signals = $this->signals();

		// The step SEQUENCE + base statuses come from the single declarative
		// registry: the uniform run -> review -> widget sequence, with
		// resolve_statuses deriving each row's done/todo from real signals +
		// explicit "done" marks.
		$keys = OnboardingStepModel::build_step_keys( $signals->has_enough_orders, $signals->llm_key_configured );
		$base = OnboardingStepModel::resolve_statuses( $keys, $signals );

		// The persisted cursor; a &step= query arg (carried by the Overview's
		// "Resume setup" link) overrides it for this view. A LEGACY cursor
		// ("welcome" et al from the pre-v2 sequence) is not in $keys, so
		// active_key falls back to the first not-done step.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation hint, no state change.
		$requested = isset( $_GET['step'] ) ? sanitize_key( (string) $_GET['step'] ) : '';
		$persisted = '' !== $requested ? $requested : self::cursor();

		$active_key = OnboardingStepModel::active_key( $keys, $base, $persisted );

		// Build the lean render context once; enrich it with the per-step
		// reads only when that step is the active (expanded) one, so the
		// other renders stay cheap.
		$context = $this->build_context( $signals );
		if ( 'review' === $active_key ) {
			$context = $this->enrich_review_context( $context, $signals );
		} elseif ( 'run' === $active_key ) {
			$context = $this->enrich_run_context( $context );
		}

		$total        = count( $keys );
		$active_index = array_search( $active_key, $keys, true );
		$active_index = false === $active_index ? -1 : (int) $active_index;

		$next_key = ( $active_index >= 0 && $active_index < $total - 1 ) ? $keys[ $active_index + 1 ] : '';
		// BC #79: the LAST step (widget, with no next) finishes onboarding;
		// there is no separate terminal "done" summary step.
		$is_last = '' === $next_key;

		$done_note = OnboardingStepModel::active_step_done_note( $active_key, $signals );

		// The single forward control on the opener is HIDDEN until the analysis
		// completes: the merchant clicks through once the run is done (there is
		// no auto-advance, and no Back / step list / progress slider anywhere).
		// Mirrors the BC route's runResultsReady gate on the forward button.
		$run_results_ready = $signals->has_completed_job;

		echo '<div class="wrap">';
		echo '<div class="card mbawoo-onboarding-hub" style="border-left:4px solid #2271b1;padding:1.5em 1.75em;margin:1em 0 1.5em;max-width:none;">';

		$this->render_header( $context->helpers );

		if ( self::is_completed() ) {
			echo '<p style="margin:0.6em 0 0;color:#646970;font-size:13px;">'
				. esc_html__( 'Setup is complete. You can re-walk these steps any time.', 'marketbasketanalysis' )
				. '</p>';
		}

		// ONE active step at a time: render only the active step's body, then a
		// footer whose done-note sits immediately LEFT of the forward button.
		// There is no step list, no progress slider, and no Back control (the
		// BC route's later shape).
		echo '<div style="margin-top:1.25em;">';
		echo '<div style="color:#3c434a;font-size:14px;line-height:1.6;">';
		( new StepBodyDispatcher() )->render( $active_key, $context );
		echo '</div>';
		if ( 0 === $active_index ) {
			// First step: the opt-in setup tips checkbox (unchecked by
			// default; nothing is emailed without it).
			( new SetupTipsOptIn() )->render();
		}
		$this->render_footer( $active_key, $is_last, $next_key, $done_note, $run_results_ready, $context->helpers );
		echo '</div>';

		echo '</div>'; // .card
		echo '</div>'; // .wrap
	}

	/**
	 * Build the lean per-render context (signals + helpers + URLs), with the
	 * review-only value-loop fields at their empty defaults.
	 */
	private function build_context( OnboardingSignals $signals ): StepRenderContext {
		return new StepRenderContext(
			$signals,
			new StepRenderHelpers(),
			admin_url( 'admin.php?page=' . JobsPage::SLUG ),
			admin_url( 'admin.php?page=' . OpportunitiesPage::SLUG ),
			admin_url( 'admin.php?page=' . BundleProposalsPage::SLUG )
		);
	}

	/**
	 * Resolve + attach the value-loop reads the review step layers on. Each is a
	 * bounded query that degrades to a null / empty default, so the step never
	 * blocks on them. Mirrors the conditional BC loader reads.
	 */
	private function enrich_review_context( StepRenderContext $context, OnboardingSignals $signals ): StepRenderContext {
		$top_opportunities = ( $signals->has_completed_job || $signals->llm_key_configured )
			? $this->build_top_opportunities( 5 )
			: array();

		// First-attributed proof: read whenever any opportunity is active; it
		// self-nulls when nothing has been credited.
		$first_attributed = null;
		if ( $signals->active_opps > 0 ) {
			$earliest = ( new AttributedOrderRepository( $this->wpdb ) )->earliest_in_window();
			if ( $earliest !== null ) {
				$first_attributed = array(
					'revenue'  => (float) $earliest['revenue'],
					'currency' => (string) $earliest['currency'],
				);
			}
		}

		// Store-wide anchor deep-link (the most recently enabled bundle), shown
		// alongside the per-row B5 links.
		$anchor_id             = $this->latest_bundle_anchor_product_id();
		$bundle_storefront_url = $anchor_id > 0 ? StorefrontDeepLink::product_url( $anchor_id ) : null;

		$results_metrics = $this->resolve_results_metrics( $signals );

		return $context->with_value_loop(
			$top_opportunities,
			$first_attributed,
			$this->thin_description_count(),
			$bundle_storefront_url,
			$results_metrics
		);
	}

	/**
	 * Resolve the review step's results-metrics block: the product pairings the
	 * analysis surfaced (mined rules) and the count of active bundle
	 * opportunities. Each read is bounded + degrades to 0. There is no summed
	 * profit tile: adding up every opportunity counts a pair once per
	 * direction and again for each overlapping rule, so the per-row figures
	 * below are the only profit numbers shown.
	 */
	private function resolve_results_metrics( OnboardingSignals $signals ): ResultsMetrics {
		return new ResultsMetrics(
			$this->rules_count(),
			$signals->active_opps
		);
	}

	/** Count of mined rules (the "product pairings found" figure). 0 when absent. */
	private function rules_count(): int {
		$table = $this->wpdb->prefix . 'mbawoo_rules';
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		$count = $this->wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from trusted prefix; no user input; single onboarding read.
		return null === $count ? 0 : (int) $count;
	}

	/**
	 * Resolve + attach the run-step reads: the latest job's id / in-flight
	 * status, whether the zero-decision auto-run enqueued it (the BC
	 * triggerSource === "install" stand-in, matched via the recorded
	 * auto-run job id since mbawoo_jobs has no trigger_source column), and the
	 * job's diagnostic events for the "Show technical details" disclosure. Each
	 * read degrades to its empty default so the opener never blocks on them.
	 */
	private function enrich_run_context( StepRenderContext $context ): StepRenderContext {
		$last_job      = $this->latest_job_row();
		$latest_job_id = is_array( $last_job ) ? (int) ( $last_job['job_id'] ?? 0 ) : 0;
		$status        = is_array( $last_job ) ? (string) ( $last_job['status'] ?? '' ) : '';
		$run_in_flight = in_array(
			$status,
			array( JobRepository::STATUS_QUEUED, JobRepository::STATUS_RUNNING ),
			true
		);

		$auto_job_id  = (int) get_option( AutoRun::OPT_AUTO_RUN_JOB_ID, 0 );
		$auto_started = $latest_job_id > 0 && $auto_job_id === $latest_job_id;

		// The analysis log: this job's diagnostic feed (recorded best-effort
		// by JobRunner), shown collapsed after the run settles. Bounded read;
		// [] when the run recorded nothing.
		$analysis_log = array();
		if ( $latest_job_id > 0 && ! $run_in_flight ) {
			$analysis_log = ( new DiagnosticEvents( $this->wpdb ) )->query_events(
				array(
					'job_id' => $latest_job_id,
					'limit'  => 50,
				)
			);
		}

		$store_metrics = $this->resolve_store_metrics( $context->signals );

		// A finished run whose pairs have no cost at all: the panel says so
		// once, with a link to where Cost of Goods Sold is entered.
		$no_cost = false;
		if ( JobRepository::STATUS_DONE === $status ) {
			$no_cost = OpportunityNotice::NO_COST === OpportunityNotice::pick(
				false,
				( new OpportunityRepository( $this->wpdb ) )->summary(),
				false
			);
		}

		return $context->with_run_state( $latest_job_id, $run_in_flight, $auto_started, $analysis_log, $store_metrics, $no_cost );
	}

	/**
	 * Resolve the metrics-first opener's store metrics from WooCommerce data:
	 * the all-time completed-order count, the oldest completed order's date (for
	 * a plain-language history span), and the customer count. Each read is
	 * best-effort and degrades to null so the opener never blocks on them. The
	 * DISPLAY verdict ("enough orders to process") keys off the all-time total
	 * when known, falling back to the windowed has_enough_orders signal, so a
	 * store with plenty of lifetime orders never reads as "new" just because its
	 * trailing-90-day window is quiet. WooCommerce analog of the BigCommerce
	 * getStoreOnboardingMetrics loader read.
	 */
	private function resolve_store_metrics( OnboardingSignals $signals ): StoreMetrics {
		$total_orders   = $this->all_time_completed_order_count();
		$oldest_date    = $this->oldest_completed_order_date();
		$customer_count = $this->customer_count();

		$min_orders = OnboardingThreshold::resolve_min_orders();
		$enough     = $total_orders !== null
			? $total_orders >= $min_orders
			: $signals->has_enough_orders;

		// Whether the order count could be read AT ALL, so the verdict stays
		// neutral (rather than "new store, we use AI") when the count is simply
		// unreadable.
		$orders_known = $total_orders !== null || $signals->order_count !== null;

		return new StoreMetrics(
			$total_orders,
			$oldest_date,
			$customer_count,
			$enough,
			$orders_known
		);
	}

	/**
	 * All-time completed-order count. Prefers wc_orders_count('completed') (the
	 * canonical WooCommerce count across HPOS + legacy stores); falls back to the
	 * trailing-window count, then null. Counts the same status the miner ingests.
	 */
	private function all_time_completed_order_count(): ?int {
		if ( function_exists( 'wc_orders_count' ) ) {
			$count = wc_orders_count( self::ORDER_STATUS );
			if ( is_numeric( $count ) ) {
				return (int) $count;
			}
		}
		return $this->windowed_completed_order_count();
	}

	/**
	 * The oldest completed order's creation date (SQL datetime string), for the
	 * order-history span, or null when unreadable. Mirrors the HPOS-vs-legacy
	 * branch used elsewhere so it reads the same order corpus the miner does.
	 */
	private function oldest_completed_order_date(): ?string {
		$prefix            = $this->wpdb->prefix;
		$orders_table_hpos = "{$prefix}wc_orders";

		if ( $this->table_exists( $orders_table_hpos ) ) {
			$date = $this->wpdb->get_var(
				$this->wpdb->prepare(
					"SELECT MIN( date_created_gmt ) FROM {$orders_table_hpos} WHERE status = %s",
					'wc-' . self::ORDER_STATUS
				)
			);
			if ( is_string( $date ) && $date !== '' ) {
				return $date;
			}
		}

		$date = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT MIN( post_date_gmt ) FROM {$this->wpdb->posts}
				 WHERE post_type = 'shop_order' AND post_status = %s",
				'wc-' . self::ORDER_STATUS
			)
		);
		return is_string( $date ) && $date !== '' ? $date : null;
	}

	/**
	 * Customer count for the opener's third tile. Prefers the WooCommerce
	 * analytics customer-lookup table when present (it counts guests + registered
	 * shoppers the store has served), and returns null when that table is absent
	 * so the tile is simply omitted rather than showing a misleading zero.
	 */
	private function customer_count(): ?int {
		$prefix = $this->wpdb->prefix;
		$lookup = "{$prefix}wc_customer_lookup";
		if ( ! $this->table_exists( $lookup ) ) {
			return null;
		}
		$count = $this->wpdb->get_var( "SELECT COUNT(*) FROM {$lookup}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from trusted prefix; no user input; single onboarding read.
		return null === $count ? null : (int) $count;
	}

	/** Header: title + "Re-run setup" + "I'll finish later". */
	private function render_header( StepRenderHelpers $helpers ): void {
		echo '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1em;flex-wrap:wrap;">';
		echo '<h1 style="margin:0;font-size:22px;color:#1d2327;">' . esc_html__( 'Set up MarketBasketAnalysis', 'marketbasketanalysis' ) . '</h1>';
		echo '<div style="display:flex;gap:1.1em;align-items:center;">';
		// B1: the confirm copy names exactly what is cleared, and the wipe
		// clears all of it (jobs, opportunities, substitutions, rules, and
		// bundle proposals). It does NOT clear the AI key, so it does not claim
		// to.
		$helpers->button_form(
			self::ACTION_RESTART,
			self::NONCE_RESTART,
			esc_html__( 'Re-run setup', 'marketbasketanalysis' ),
			'link',
			__( 'Start over? This permanently deletes this store\'s mining jobs, opportunities, rules, and bundles, and restarts setup from the beginning. Your AI key stays connected. This cannot be undone.', 'marketbasketanalysis' )
		);
		if ( ! self::is_completed() ) {
			$helpers->button_form(
				self::ACTION_DISMISS,
				self::NONCE_DISMISS,
				esc_html__( 'I will finish later', 'marketbasketanalysis' ),
				'link'
			);
		}
		echo '</div>';
		echo '</div>';
	}

	/**
	 * The single-active-step footer: the done-note sits immediately LEFT of the
	 * forward button (both right-aligned). There is NO Back control, no step
	 * list, and no progress slider (the BC route's later shape). On the OPENER
	 * the forward button is HIDDEN until the analysis completes (no auto-advance:
	 * the merchant clicks through once results are ready); the run JS reveals the
	 * footer + button on the terminal done tick. On the last step the forward
	 * control finishes onboarding (BC #79).
	 */
	private function render_footer(
		string $active_key,
		bool $is_last,
		string $next_key,
		?string $done_note,
		bool $run_results_ready,
		StepRenderHelpers $helpers
	): void {
		$is_run   = ( 'run' === $active_key );
		$has_note = ( $done_note !== null && $done_note !== '' );

		// Opener: hide the forward button until a completed job exists, so the
		// merchant only advances once results are ready.
		$forward_hidden = $is_run && ! $run_results_ready;
		// Hide the whole footer strip when there is nothing to show yet (the
		// opener mid-run), so there is no empty bordered strip; the run JS
		// reveals it on completion.
		$footer_hidden = $forward_hidden && ! $has_note && ! $is_last;

		printf(
			'<div class="mbawoo-onboarding-footer"%s style="display:flex;justify-content:flex-end;align-items:center;gap:1em;margin-top:1.5em;padding-top:1em;border-top:1px solid #f0f0f1;flex-wrap:wrap;">',
			esc_attr( $footer_hidden ? ' hidden' : '' )
		);

		// The done-note sits immediately LEFT of the forward button.
		if ( $has_note ) {
			printf(
				'<span style="display:inline-block;padding:0.25em 0.6em;background:#e3f0e6;color:#0a6c2c;border-radius:4px;font-size:0.85em;">&#10003; %s</span>',
				esc_html( (string) $done_note )
			);
		}

		if ( $is_last ) {
			$helpers->button_form(
				self::ACTION_COMPLETE,
				self::NONCE_COMPLETE,
				esc_html__( 'Finish setup', 'marketbasketanalysis' ),
				'primary'
			);
		} elseif ( $is_run ) {
			// The opener, once the analysis is done: the PRIMARY button goes
			// to Opportunities. Beside it, the one-click product-page
			// placement (until it is on) and a quiet link to the rest of
			// setup. The run JS un-hides this group (and the footer) when
			// the run completes.
			printf(
				'<span class="mbawoo-onboarding-forward"%s style="display:inline-flex;gap:0.75em;align-items:center;flex-wrap:wrap;">',
				esc_attr( $forward_hidden ? ' hidden' : '' )
			);
			if ( '' !== $next_key ) {
				$helpers->step_button( self::ACTION_SET_STEP, self::NONCE_SET_STEP, $next_key, esc_html__( 'Continue setup', 'marketbasketanalysis' ), 'link' );
			}
			if ( ! \MarketBasketAnalysis\WooCommerce\Frontend\FbtAutoPlacement::is_enabled() ) {
				$helpers->button_form(
					self::ACTION_PLACE_WIDGET,
					self::NONCE_PLACE_WIDGET,
					esc_html__( 'Show recommendations on product pages', 'marketbasketanalysis' ),
					'secondary'
				);
			}
			printf(
				'<a class="button button-primary" href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . OpportunitiesPage::SLUG ) ),
				esc_html__( 'See your opportunities', 'marketbasketanalysis' )
			);
			echo '</span>';
		} elseif ( '' !== $next_key ) {
			printf(
				'<form method="post" action="%s" class="mbawoo-onboarding-forward" style="margin:0;display:inline;">',
				esc_url( admin_url( 'admin-post.php' ) )
			);
			wp_nonce_field( self::NONCE_SET_STEP );
			printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::ACTION_SET_STEP ) );
			printf( '<input type="hidden" name="step" value="%s" />', esc_attr( $next_key ) );
			printf( '<button type="submit" class="button button-primary">%s</button>', wp_kses( esc_html__( 'Next &rarr;', 'marketbasketanalysis' ), Kses::allowed() ) );
			echo '</form>';
		}

		echo '</div>';
	}

	// ------------------------------------------------------------------
	// Review value-loop reads (DB-dependent; the "*.server" equivalents)
	// ------------------------------------------------------------------

	/**
	 * Resolve the latest job's top profit-ranked opportunities into a compact,
	 * title-bearing shape for the inline review step. opportunity -> rule ->
	 * product titles, capped at $limit, with the projected $/mo profit lift
	 * (aha #2, B8-labelled as profit) and a plain-English why gloss (aha #3)
	 * pre-computed, plus a per-row storefront deep-link for an already-bundled
	 * pick (B5). Returns [] when nothing is minable yet.
	 *
	 * @return array<int, array{
	 *   antecedent:string, consequent:string, confidence:?float, lift:?float,
	 *   est_monthly_lift:?float, est_monthly_lift_kind:?string, why_gloss:string,
	 *   storefront_url:string
	 * }>
	 */
	private function build_top_opportunities( int $limit ): array {
		$rows = ( new OpportunityRepository( $this->wpdb ) )->list_top( max( 1, $limit ), 0 );
		if ( $rows === array() ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			$antecedent_ids = $this->decode_ids( (string) ( $row['antecedent_json'] ?? '' ) );
			$consequent_id  = (int) ( $row['consequent_id'] ?? 0 );

			$antecedent = $this->labels_for( $antecedent_ids );
			$consequent = $this->label_for( $consequent_id );

			// Per-product items (name + resolved thumbnail) so the review step can
			// show a small image next to each product, matching the BigCommerce /
			// Shopify ReviewStep. Woo mines locally, so the WooCommerce product API
			// resolves the image; a deleted product or a product with no image
			// degrades to a neutral placeholder (never a broken image) and never
			// errors the page.
			$antecedent_items = array();
			foreach ( $antecedent_ids as $antecedent_id ) {
				$antecedent_items[] = $this->product_item( (int) $antecedent_id );
			}
			$consequent_item = $this->product_item( $consequent_id );

			$confidence = isset( $row['confidence'] ) ? (float) $row['confidence'] : null;
			$lift       = isset( $row['lift'] ) ? (float) $row['lift'] : null;

			// AHA #2 / B8: the per-opportunity estimated profit per month
			// (Mining\OpportunityProfit: a monthly figure, counting only the
			// attach rate above the base rate). WooCommerce stores only a
			// profit figure, so the kind is always "profit" when a positive
			// value is present, and the row LABELS it as such.
			// A pair below the evidence floor shows no figure.
			$profit                = ProfitFigure::shown_profit( $row, (int) ( $row['pair_orders'] ?? 0 ) );
			$est_monthly_lift      = $profit > 0.0 ? $profit : null;
			$est_monthly_lift_kind = $est_monthly_lift !== null ? 'profit' : null;

			// AHA #3: the same "of every 100 customers who buy the trigger
			// items, N also add X" gloss the opportunities grid frames.
			$why_gloss = '';
			if ( $confidence !== null ) {
				$pct       = (int) round( max( 0.0, min( 1.0, $confidence ) ) * 100 );
				$why_gloss = sprintf(
					/* translators: 1: antecedent product(s), 2: count out of 100, 3: consequent product */
					__( 'Of every 100 customers who buy %1$s, %2$d also add %3$s.', 'marketbasketanalysis' ),
					$antecedent,
					$pct,
					$consequent
				);
			}

			// B5: a per-row storefront deep-link to THIS pick's own live bundle,
			// resolved off its own anchor product. Only an already-bundled
			// opportunity with an enabled / draft proposal yields one; every
			// other row resolves to ''.
			$storefront_url = $this->row_bundle_storefront_url( $row );

			$out[] = array(
				'antecedent'            => $antecedent,
				'consequent'            => $consequent,
				'confidence'            => $confidence,
				'lift'                  => $lift,
				'est_monthly_lift'      => $est_monthly_lift,
				'est_monthly_lift_kind' => $est_monthly_lift_kind,
				'why_gloss'             => $why_gloss,
				'storefront_url'        => $storefront_url,
				'antecedent_items'      => $antecedent_items,
				'consequent_item'       => $consequent_item,
			);
		}
		return $out;
	}

	/**
	 * B5: resolve the storefront PDP URL for an ALREADY-bundled opportunity's
	 * OWN bundle (its proposal's first product), so each review row links to its
	 * own bundle rather than one shared store-wide URL. Returns '' when the
	 * opportunity is not bundled, has no live proposal, or its anchor product
	 * does not resolve a viewable permalink.
	 *
	 * @param array<string, mixed> $row One list_top() opportunity row.
	 */
	private function row_bundle_storefront_url( array $row ): string {
		if ( (string) ( $row['action'] ?? '' ) !== OpportunityRepository::ACTION_BUNDLE ) {
			return '';
		}
		$opportunity_id = (int) ( $row['opportunity_id'] ?? 0 );
		if ( $opportunity_id <= 0 ) {
			return '';
		}
		$table = $this->wpdb->prefix . 'mbawoo_reports_bundle_proposal';
		if ( ! $this->table_exists( $table ) ) {
			return '';
		}
		$proposal = ( new BundleProposalRepository( $this->wpdb ) )->find_by_opportunity( $opportunity_id );
		if ( $proposal === null ) {
			return '';
		}
		$status = BundleProposalService::resolve_status( (string) ( $proposal['status'] ?? '' ) );
		if ( $status !== BundleProposalService::STATUS_ENABLED && $status !== BundleProposalService::STATUS_DRAFT ) {
			return '';
		}
		$ids = $this->decode_ids( (string) ( $proposal['product_ids'] ?? '' ) );
		if ( $ids === array() ) {
			return '';
		}
		$url = StorefrontDeepLink::product_url( (int) $ids[0] );
		return $url ?? '';
	}

	/**
	 * The anchor product id of the most recently ENABLED bundle proposal (its
	 * first product), or 0 when no bundle is live. Backs the store-wide
	 * "see your bundle live" link the review step shows alongside the per-row
	 * B5 links.
	 */
	private function latest_bundle_anchor_product_id(): int {
		$table = $this->wpdb->prefix . 'mbawoo_reports_bundle_proposal';
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		$json = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT product_ids FROM {$table}
				 WHERE status = %s
				 ORDER BY updated_at DESC, id DESC
				 LIMIT 1",
				BundleProposalService::STATUS_ENABLED
			)
		);
		if ( ! is_string( $json ) || $json === '' ) {
			return 0;
		}
		$ids = $this->decode_ids( $json );
		return $ids === array() ? 0 : (int) $ids[0];
	}

	/**
	 * Count of pending (not-applied, unexpired) catalog-enrichment description
	 * suggestions for the aha #6 teaser. Best-effort: 0 when the cache table is
	 * absent or empty.
	 */
	private function thin_description_count(): int {
		$table = \MarketBasketAnalysis\WooCommerce\Database\EnrichmentCacheTable::table_name( $this->wpdb->prefix );
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$table}
				 WHERE is_applied = 0 AND field_type = %s AND expires_at > %s",
				Enricher::FIELD_DESCRIPTION,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return null === $count ? 0 : (int) $count;
	}

	/**
	 * Decode a stored JSON int[] into a clean positive-int list, preserving
	 * order.
	 *
	 * @return int[]
	 */
	private function decode_ids( string $json ): array {
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$out = array();
		foreach ( $decoded as $value ) {
			$int = (int) $value;
			if ( $int > 0 ) {
				$out[] = $int;
			}
		}
		return $out;
	}

	/**
	 * Resolve a set of product ids to a single " + "-joined label string,
	 * falling back to a generic phrase when nothing resolves.
	 *
	 * @param int[] $ids
	 */
	private function labels_for( array $ids ): string {
		$labels = array();
		foreach ( $ids as $id ) {
			$label = $this->label_for( (int) $id );
			if ( $label !== '' ) {
				$labels[] = $label;
			}
		}
		if ( $labels === array() ) {
			return __( 'these products', 'marketbasketanalysis' );
		}
		return implode( ' + ', $labels );
	}

	/**
	 * Resolve one product id to its WC title (or SKU), falling back to a generic
	 * phrase.
	 */
	private function label_for( int $id ): string {
		if ( $id <= 0 ) {
			return __( 'another product', 'marketbasketanalysis' );
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		if ( $product instanceof \WC_Product ) {
			$title = trim( (string) $product->get_name() );
			if ( $title === '' ) {
				$title = trim( (string) $product->get_sku() );
			}
			if ( $title !== '' ) {
				return $title;
			}
		}
		return __( 'another product', 'marketbasketanalysis' );
	}

	/**
	 * Resolve one product id to a review-row item: its display name (reusing the
	 * same label fallback as {@see label_for}) plus a thumbnail URL for the small
	 * image the review step renders next to the name. The image URL is '' only
	 * when even the WooCommerce placeholder is unavailable, in which case the view
	 * draws a neutral placeholder box rather than a broken image.
	 *
	 * @return array{name:string, image:string}
	 */
	private function product_item( int $id ): array {
		return array(
			'name'  => $this->label_for( $id ),
			'image' => $this->product_thumbnail_url( $id ),
		);
	}

	/**
	 * Resolve a product id to a thumbnail image URL via the WooCommerce product
	 * API. Prefers the product's own image (the `woocommerce_thumbnail` size);
	 * for a product with no image, or one that has been deleted, falls back to
	 * WooCommerce's neutral placeholder image so the review step never shows a
	 * broken image. Returns '' when nothing resolves (a deleted product with the
	 * placeholder helper unavailable), which the view renders as an empty
	 * placeholder box. Never throws.
	 */
	private function product_thumbnail_url( int $id ): string {
		if ( $id > 0 && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $id );
			if ( $product instanceof \WC_Product ) {
				$image_id = (int) $product->get_image_id();
				if ( $image_id > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
					$src = wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' );
					if ( is_string( $src ) && $src !== '' ) {
						return $src;
					}
				}
			}
		}

		// Neutral placeholder rather than an empty / broken image. WooCommerce's
		// placeholder is a real, viewable asset the merchant already recognises.
		if ( function_exists( 'wc_placeholder_img_src' ) ) {
			$placeholder = wc_placeholder_img_src( 'woocommerce_thumbnail' );
			if ( is_string( $placeholder ) && $placeholder !== '' ) {
				return $placeholder;
			}
		}

		return '';
	}
}
