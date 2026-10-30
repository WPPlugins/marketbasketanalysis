<?php
/**
 * Zero-decision install: the automatic first analysis.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Admin\JobsPage;
use MarketBasketAnalysis\WooCommerce\Admin\OnboardingHub;
use MarketBasketAnalysis\WooCommerce\Diagnostics\DiagnosticEvents;
use MarketBasketAnalysis\WooCommerce\Repository\JobRepository;

/**
 * The merchant should see progress, not a Run button, the first time they
 * open the plugin. So the merchant's FIRST LOAD of the onboarding hub
 * screen enqueues the first mining run (OnboardingHub::maybe_auto_run, on
 * the screen's load- hook). Plugin activation never does: activation
 * creates no job and makes no loopback request.
 *
 * WooCommerce port of packages/bigcommerce/app/services/onboarding/
 * autoRun.server.ts + the auth.install.tsx / app.onboarding.tsx loader
 * backstop pattern. Guards (the whole point of routing every caller through
 * here):
 *
 *   - KILL-SWITCH, default ON: the MBAWOO_AUTO_RUN_ON_INSTALL constant
 *     (wp-config.php) and the `mbawoo_auto_run_on_install` filter mirror the BC
 *     MBAWOO_AUTO_RUN_ON_INSTALL env semantics (only an explicit false turns it
 *     off). This is the only feature that starts a mining run without a
 *     click, so it gets its own switch.
 *   - ANY PRIOR JOB ROW -> SKIP: mbawoo_jobs rows survive deactivation, so a
 *     RE-ACTIVATION (plugin update, debugging toggle) never re-runs; a truly
 *     fresh install does. Also makes racing callers (two hub tabs opened at
 *     once) converge on at most one cheap duplicate queued row.
 *   - VIRGIN-ONBOARDING CHECK: all four onboarding options unset (cursor,
 *     status map, dismissed, completed). Required here, so
 *     "Re-run setup" (which parks the cursor on "run" after deleting jobs)
 *     can never trigger a surprise auto-run.
 *
 * DIVERGENCE from BC (stated): the mbawoo_jobs schema has no trigger_source
 * column, so the enqueued job id is recorded in the OPT_AUTO_RUN_JOB_ID
 * option instead; the hub compares it to the latest job id to decide whether
 * the in-flight copy explains the auto-start.
 *
 * NEVER THROWS: the hub screen must load even when the enqueue fails, so
 * the whole body is wrapped.
 */
final class AutoRun {

	/** Name of the kill-switch constant (defined in wp-config.php when used). */
	public const CONSTANT_NAME = 'MBAWOO_AUTO_RUN_ON_INSTALL';

	/** Name of the kill-switch filter. */
	public const FILTER_NAME = 'mbawoo_auto_run_on_install';

	/**
	 * Site option recording the job id the auto-run enqueued. The hub reads
	 * it to tell an auto-started first run from a clicked one (the BC
	 * triggerSource === "install" equivalent).
	 */
	public const OPT_AUTO_RUN_JOB_ID = 'mbawoo_onboarding_auto_run_job_id';

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Kill-switch reader. Default ON; only an explicit false (bool false,
	 * "false", 0, "0", "off", "no") on the constant turns it off, mirroring
	 * the BC `MBAWOO_AUTO_RUN_ON_INSTALL !== "false"` env semantics. The filter
	 * runs last so site code gets the final say.
	 */
	public static function is_enabled(): bool {
		$enabled = true;
		if ( defined( self::CONSTANT_NAME ) ) {
			$value   = constant( self::CONSTANT_NAME );
			$off     = false === $value
				|| 0 === $value
				|| ( is_string( $value ) && in_array( strtolower( trim( $value ) ), array( 'false', '0', 'off', 'no' ), true ) );
			$enabled = ! $off;
		}
		if ( function_exists( 'apply_filters' ) ) {
			$enabled = (bool) apply_filters( 'mbawoo_auto_run_on_install', $enabled );
		}
		return $enabled;
	}

	/**
	 * Enqueue the first mining analysis if, and only if, every guard passes:
	 * kill-switch on, onboarding fully virgin, and NO prior job row of any
	 * status. Returns the new job id, or 0 when skipped or on any failure.
	 * Never throws.
	 */
	public function ensure_install_analysis_enqueued(): int {
		try {
			if ( ! self::is_enabled() ) {
				return 0;
			}
			if ( ! $this->is_onboarding_virgin() ) {
				return 0;
			}
			if ( $this->any_job_exists() ) {
				return 0;
			}

			$job_id = $this->create_job();
			if ( $job_id <= 0 ) {
				return 0;
			}

			// Remember which job the auto-run started (the trigger_source
			// stand-in the hub's in-flight copy keys off). B3: update_option
			// creates the option when missing.
			update_option( self::OPT_AUTO_RUN_JOB_ID, $job_id );

			$this->dispatch_async( $job_id );

			// Best-effort breadcrumb in the diagnostics feed (never throws),
			// so the analysis log shows why a run exists nobody clicked.
			( new DiagnosticEvents( $this->wpdb ) )->record_event(
				array(
					'category' => DiagnosticEvents::CATEGORY_MINING,
					'code'     => 'auto_run_enqueued',
					'message'  => 'First analysis started automatically on the first visit to the setup screen.',
					'job_id'   => $job_id,
				)
			);

			return $job_id;
		} catch ( \Throwable $e ) {
			// Swallow everything: a failed auto-run must never break the hub
			// screen. The merchant still has the manual Run button.
			return 0;
		}
	}

	/**
	 * True only for a brand-new install: cursor, status map, and the
	 * dismissed / completed timestamps are all empty (Activator seeds them
	 * as '' and every engagement writes a non-empty value).
	 */
	private function is_onboarding_virgin(): bool {
		return '' === (string) get_option( OnboardingHub::OPT_STEP, '' )
			&& '' === (string) get_option( OnboardingHub::OPT_STEP_STATUS, '' )
			&& '' === (string) get_option( OnboardingHub::OPT_DISMISSED_AT, '' )
			&& '' === (string) get_option( OnboardingHub::OPT_COMPLETED_AT, '' );
	}

	/** True when ANY mbawoo_jobs row exists, whatever its status. */
	private function any_job_exists(): bool {
		$table = $this->wpdb->prefix . 'mbawoo_jobs';
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table )
		);
		return null !== $count && (int) $count > 0;
	}

	/**
	 * Create a queued mining job from the merchant's configured defaults, the
	 * same option set JobsPage / OnboardingHub / Cron\Dispatcher read.
	 * Returns the new job_id, or 0 on failure.
	 */
	private function create_job(): int {
		return ( new JobRepository( $this->wpdb ) )->create(
			array(
				'engine'           => $this->resolve_engine(),
				'window_days'      => max( 1, min( 730, (int) get_option( 'mbawoo_default_window_days', 90 ) ) ),
				'min_support'      => (float) get_option( 'mbawoo_min_support', '0.01' ),
				'min_confidence'   => (float) get_option( 'mbawoo_min_confidence', '0.30' ),
				'min_lift'         => (float) get_option( 'mbawoo_min_lift', '1.5' ),
				'max_itemset_size' => (int) get_option( 'mbawoo_max_itemset_size', 3 ),
				'max_rules'        => (int) get_option( 'mbawoo_max_rules', 5000 ),
			)
		);
	}

	/**
	 * The configured default engine, whitelisted exactly as
	 * JobsPage::handle_run_job / OnboardingHub / Cron\Dispatcher do, so the
	 * auto-run can never queue an engine this build cannot run.
	 */
	private function resolve_engine(): string {
		$engine  = (string) get_option( 'mbawoo_default_engine', 'fp_growth' );
		$allowed = \MarketBasketAnalysis\WooCommerce\Mining\EngineFactory::runnable();
		return in_array( $engine, $allowed, true ) ? $engine : 'fp_growth';
	}

	/**
	 * Enqueue the mining run on the SAME async runner the Jobs page uses
	 * (Action Scheduler when present, else a WP-Cron one-off nudged by
	 * spawn_cron), so the auto-run job shows on the Jobs page and runs on
	 * JobsPage::run_job_async. No duplicate runner, no divergent path.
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
}
