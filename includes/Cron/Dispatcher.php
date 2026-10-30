<?php
/**
 * Cron dispatcher: fires every hour, fans out to the scheduled-cadence
 * auto-mining trigger, the order-velocity auto-mining trigger, and the
 * retention purge.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Cron;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Admin\JobsPage;
use MarketBasketAnalysis\WooCommerce\Observability\Logger;
use MarketBasketAnalysis\WooCommerce\Observability\Sentry;
use MarketBasketAnalysis\WooCommerce\Repository\JobRepository;

/**
 * Single cron entry pattern (rather than separate scheduled events)
 * because WP-Cron is request-driven, every additional scheduled event
 * adds wake-up overhead on the same request. One tick that fans out is
 * faster and easier to debug.
 *
 * The scheduled-cadence trigger is the WooCommerce analog of the BigCommerce
 * scheduler (app/services/scheduler/{dueDetection,scheduler}.server.ts). That
 * scheduler re-mines a store once the configured interval elapses since the
 * last run, guarded by a minimum interval so a bad row can never produce a
 * sub-floor re-mine loop, and skips any store with a job already in flight.
 * WooCommerce has no always-on in-process timer on the free path, so the
 * equivalent runs on the hourly cron: it queues a fresh mining run once the
 * merchant's mbawoo_auto_mining_cadence_days have elapsed since the last job
 * finished, as long as no job is already in flight. A store that has never
 * mined is always due, mirroring the BigCommerce null-reference branch.
 *
 * The order-velocity trigger is the WooCommerce analog of the BigCommerce
 * velocityTrigger.server.ts + store/order/created webhook flow. BigCommerce
 * bumps a dirtyOrdersCount on every order webhook and fires a re-mine once
 * the counter reaches the store's velocityTriggerThreshold. WooCommerce has
 * no always-on webhook worker on the free path, so the equivalent runs on
 * the hourly cron: it counts the completed orders that arrived since the
 * last job finished and queues a fresh mining run once that count reaches
 * the merchant-tunable mbawoo_velocity_trigger_threshold (default 50), as long
 * as no job is already in flight.
 */
final class Dispatcher {

	public const HOOK = 'mbawoo_cron_hourly';

	/**
	 * Fallback scheduled-mining cadence, in days, used when the merchant has
	 * not set one or stored a non-positive / unparseable value. Matches the
	 * Activator default (7) and the Settings "Cadence (days)" default: a fresh
	 * weekly read of order history.
	 */
	public const DEFAULT_AUTO_MINING_CADENCE_DAYS = 7;

	/**
	 * Smallest cadence, in days, the scheduler will honour. Guards against a
	 * stored cadence of zero / negative / non-numeric (which would otherwise
	 * make EVERY tick "due" and re-mine in a hot loop). Mirrors the BigCommerce
	 * MIN_SCHEDULE_INTERVAL_DAYS and the smallest cadence the Settings UI
	 * offers (1 day).
	 */
	public const MIN_AUTO_MINING_CADENCE_DAYS = 1;

	/**
	 * Largest cadence, in days, the scheduler will honour. Matches the ceiling
	 * the Settings "Cadence (days)" field exposes (quarterly), so a stored
	 * value above it is clamped rather than left to stall mining indefinitely.
	 */
	public const MAX_AUTO_MINING_CADENCE_DAYS = 90;

	/**
	 * Fallback order-velocity threshold, used when the merchant has not set
	 * one or stored a non-positive value. Matches the BigCommerce
	 * DEFAULT_VELOCITY_TRIGGER_THRESHOLD: 50 is roughly where a small-store
	 * catalog starts surfacing fresh co-purchase patterns between scheduled
	 * runs. Merchants tune mbawoo_velocity_trigger_threshold from Settings.
	 */
	public const DEFAULT_VELOCITY_TRIGGER_THRESHOLD = 50;

	/** Order statuses counted as "completed" for the velocity trigger. */
	private const COMPLETED_STATUSES = array( 'completed', 'processing', 'on-hold' );

	private Logger $logger;

	/**
	 * Injected wpdb for tests. Null on the live path, where wpdb() falls
	 * back to the global so existing `new Dispatcher()` call sites keep
	 * working unchanged.
	 */
	private ?\wpdb $wpdb;

	public function __construct( ?Logger $logger = null, ?\wpdb $wpdb = null ) {
		// Default to a real Logger so existing call sites that did
		// `new Dispatcher()` keep working; tests can inject a stub.
		$this->logger = $logger ?? new Logger();
		$this->wpdb   = $wpdb;
	}

	public function register_hooks(): void {
		add_action( self::HOOK, array( $this, 'tick' ) );
	}

	public function tick(): void {
		// Each sub-task is wrapped in its own try/catch so a failure
		// in (say) the retention purge doesn't prevent the order-velocity
		// trigger from firing.
		try {
			$this->run_scheduled_mining_if_due();
		} catch ( \Throwable $e ) {
			$this->log_error( 'scheduled_mining', $e );
		}

		try {
			$this->run_velocity_trigger_if_due();
		} catch ( \Throwable $e ) {
			$this->log_error( 'velocity_trigger', $e );
		}

		try {
			$this->run_retention_purge();
		} catch ( \Throwable $e ) {
			$this->log_error( 'retention_purge', $e );
		}
	}

	/**
	 * Scheduled-cadence auto-mining trigger. When auto-mining is enabled and no
	 * job is already in flight, queue a fresh run once the merchant's configured
	 * cadence (mbawoo_auto_mining_cadence_days) has elapsed since the last job
	 * finished. A store that has never completed a job is always due, so the
	 * first scheduled run does not wait a full cadence for a baseline finish
	 * timestamp that does not exist yet.
	 *
	 * Mirrors the BigCommerce isScheduledMiningDue gate: scheduling enabled +
	 * store schedulable (no in-flight job) + the resolved cadence elapsed since
	 * the last completed run, with a null reference treated as due and a
	 * future reference (clock skew) treated as not due. The cadence is clamped
	 * to a sane floor (MIN_AUTO_MINING_CADENCE_DAYS) so a stored zero / negative
	 * / non-numeric value can never make every tick due and re-mine in a hot
	 * loop, the same guard the BigCommerce MIN_SCHEDULE_INTERVAL_DAYS enforces.
	 */
	private function run_scheduled_mining_if_due(): void {
		// Honor the master kill-switch and the auto-mining opt-in: scheduled
		// mining is an auto-mining path, so it stays off until the merchant
		// turns auto-mining on.
		if ( 'yes' !== (string) get_option( 'mbawoo_enabled', 'yes' ) ) {
			return;
		}
		if ( 'yes' !== (string) get_option( 'mbawoo_auto_mining_enabled', 'no' ) ) {
			return;
		}

		$wpdb = $this->wpdb();
		$jobs = new JobRepository( $wpdb );

		// Never stack a scheduled run on top of an in-flight one. This also
		// covers the case where the velocity trigger already queued a run on
		// the same tick: that job is queued, so this gate short-circuits.
		if ( $jobs->has_job_in_flight() ) {
			return;
		}

		$cadence_days  = $this->resolve_cadence_days();
		$last_finished = $jobs->last_completed_finished_at();

		if ( ! $this->is_cadence_elapsed( $last_finished, $cadence_days ) ) {
			return;
		}

		$job_id = $this->queue_job( $jobs );
		if ( $job_id > 0 ) {
			$this->dispatch_async( $job_id );
			$this->logger->info(
				sprintf(
					'MBA scheduled-cadence trigger queued job #%d (cadence %d day(s) elapsed since last run %s).',
					$job_id,
					$cadence_days,
					$last_finished ?? 'never'
				)
			);
		}
	}

	/**
	 * Resolve the configured scheduled-mining cadence to a sane positive day
	 * count, clamped to [MIN_AUTO_MINING_CADENCE_DAYS, MAX_AUTO_MINING_CADENCE_DAYS].
	 * A stored zero / negative / non-numeric value falls back to the default so
	 * bad data never disables the scheduler or drives a sub-floor re-mine loop.
	 * Mirrors the BigCommerce resolveScheduleIntervalDays clamp.
	 */
	public function resolve_cadence_days(): int {
		$stored = (int) get_option( 'mbawoo_auto_mining_cadence_days', self::DEFAULT_AUTO_MINING_CADENCE_DAYS );
		if ( $stored < self::MIN_AUTO_MINING_CADENCE_DAYS ) {
			$stored = self::DEFAULT_AUTO_MINING_CADENCE_DAYS;
		}
		return min( self::MAX_AUTO_MINING_CADENCE_DAYS, max( self::MIN_AUTO_MINING_CADENCE_DAYS, $stored ) );
	}

	/**
	 * Whether the configured cadence has elapsed since the last completed run.
	 * A null reference (no job has ever finished) is always due; a reference in
	 * the future relative to "now minus cadence" (clock skew or a same-second
	 * finish) is not due. Compares UTC MySQL datetimes lexicographically, which
	 * is order-preserving for the fixed 'Y-m-d H:i:s' format. Mirrors the
	 * BigCommerce isIntervalElapsed branch (null reference => due, elapsed >=
	 * interval => due).
	 */
	public function is_cadence_elapsed( ?string $last_finished_gmt, int $cadence_days ): bool {
		if ( $last_finished_gmt === null || $last_finished_gmt === '' ) {
			return true;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $cadence_days * DAY_IN_SECONDS ) );
		return $last_finished_gmt <= $cutoff;
	}

	/**
	 * Order-velocity auto-mining trigger. When auto-mining is enabled and no
	 * job is already in flight, count the completed orders created since the
	 * last job finished and queue a fresh run once that count reaches the
	 * merchant's mbawoo_velocity_trigger_threshold. Mirrors the BigCommerce
	 * shouldTriggerVelocityMine gate (dirtyOrdersCount >= threshold) with the
	 * "no job in flight" guard the BigCommerce webhook handler enforces.
	 */
	private function run_velocity_trigger_if_due(): void {
		// Honor the master kill-switch and the auto-mining opt-in: the
		// velocity trigger is one of the auto-mining paths, so it stays off
		// until the merchant turns auto-mining on.
		if ( 'yes' !== (string) get_option( 'mbawoo_enabled', 'yes' ) ) {
			return;
		}
		if ( 'yes' !== (string) get_option( 'mbawoo_auto_mining_enabled', 'no' ) ) {
			return;
		}

		$wpdb = $this->wpdb();
		$jobs = new JobRepository( $wpdb );

		// Never stack a second run on top of an in-flight one.
		if ( $jobs->has_job_in_flight() ) {
			return;
		}

		$threshold = $this->resolve_velocity_trigger_threshold();

		// Count completed orders since the last job finished. With no prior
		// job, count the whole window so a brand-new store with enough
		// backlog still triggers its first run.
		$since      = $jobs->last_completed_finished_at();
		$new_orders = $this->completed_orders_since( $since );

		if ( $new_orders < $threshold ) {
			return;
		}

		$job_id = $this->queue_job( $jobs );
		if ( $job_id > 0 ) {
			$this->dispatch_async( $job_id );
			$this->logger->info(
				sprintf(
					'MBA order-velocity trigger queued job #%d (%d new orders >= threshold %d).',
					$job_id,
					$new_orders,
					$threshold
				)
			);
		}
	}

	/**
	 * Resolve the configured order-velocity threshold to a positive integer,
	 * defaulting to 50 on any non-positive stored value. Mirrors the
	 * BigCommerce resolveVelocityTriggerThreshold (truncate a positive value,
	 * otherwise fall back to the default so bad data never disables the
	 * trigger).
	 */
	public function resolve_velocity_trigger_threshold(): int {
		$stored = (int) get_option( 'mbawoo_velocity_trigger_threshold', self::DEFAULT_VELOCITY_TRIGGER_THRESHOLD );
		return $stored > 0 ? $stored : self::DEFAULT_VELOCITY_TRIGGER_THRESHOLD;
	}

	/**
	 * Count completed orders created strictly after the given UTC datetime
	 * (or all completed orders when null). Mirrors OrderExtractor's
	 * HPOS-vs-legacy branch so the count lines up with the corpus the miner
	 * ingests. Returns 0 when the WC analytics table is absent.
	 */
	private function completed_orders_since( ?string $since_gmt ): int {
		$wpdb         = $this->wpdb();
		$prefix       = $wpdb->prefix;
		$lookup_table = "{$prefix}wc_order_product_lookup";

		if ( ! $this->table_exists( $lookup_table ) ) {
			return 0;
		}

		$orders_table_hpos = "{$prefix}wc_orders";
		$has_hpos          = $this->table_exists( $orders_table_hpos );

		// A null "since" means no job has finished yet; count from the epoch
		// so the whole backlog is in scope for the first run.
		$since = ( $since_gmt === null || $since_gmt === '' )
			? '1970-01-01 00:00:00'
			: $since_gmt;

		$statuses  = self::COMPLETED_STATUSES;
		$status_in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $has_hpos ) {
			$sql  = "SELECT COUNT(DISTINCT lookup.order_id)
					FROM {$lookup_table} AS lookup
					INNER JOIN {$orders_table_hpos} AS o ON o.id = lookup.order_id
					WHERE o.status IN ({$status_in})
					  AND o.date_created_gmt > %s";
			$args = array_merge( $statuses, array( $since ) );
		} else {
			$statuses_wp = array_map( static fn ( string $s ): string => 'wc-' . $s, $statuses );
			$sql         = "SELECT COUNT(DISTINCT lookup.order_id)
					FROM {$lookup_table} AS lookup
					INNER JOIN {$wpdb->posts} AS p ON p.ID = lookup.order_id
					WHERE p.post_type = 'shop_order'
					  AND p.post_status IN ({$status_in})
					  AND p.post_date_gmt > %s";
			$args        = array_merge( $statuses_wp, array( $since ) );
		}
		// phpcs:enable

		$count = $wpdb->get_var( $wpdb->prepare( $sql, ...$args ) );
		return $count === null ? 0 : (int) $count;
	}

	/**
	 * Create a queued mining job from the merchant's configured defaults,
	 * the same option set JobsPage + OnboardingHub use. Returns the new
	 * job_id, or 0 on failure.
	 */
	private function queue_job( JobRepository $jobs ): int {
		$engine = $this->resolve_engine();
		$days   = max( 1, min( 730, (int) get_option( 'mbawoo_default_window_days', 90 ) ) );

		return $jobs->create(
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
	}

	/**
	 * The configured default engine, whitelisted exactly as
	 * JobsPage::handle_run_job and OnboardingHub::resolve_run_engine do, so
	 * the cron can never queue an engine this build cannot run.
	 */
	private function resolve_engine(): string {
		$engine  = (string) get_option( 'mbawoo_default_engine', 'fp_growth' );
		$allowed = \MarketBasketAnalysis\WooCommerce\Mining\EngineFactory::runnable();
		return in_array( $engine, $allowed, true ) ? $engine : 'fp_growth';
	}

	/**
	 * Enqueue the queued job on the SAME async runner the Jobs page uses
	 * (Action Scheduler when available, WP-Cron otherwise), so the job shows
	 * on the Jobs page and runs on JobsPage::run_job_async. No duplicate
	 * runner, no divergent path.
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

	private function run_retention_purge(): void {
		// v0.1: stub. A later wave will delete jobs older than
		// mbawoo_keep_jobs_days, cascading to rules and opportunities.
	}

	/** SHOW TABLES check (uncached; this runs at most once per cron tick). */
	private function table_exists( string $table ): bool {
		$wpdb  = $this->wpdb();
		$found = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
		);
		return ! ( $found === null || $found === '' );
	}

	/** Resolve the wpdb handle, preferring an injected one (tests). */
	private function wpdb(): \wpdb {
		if ( $this->wpdb instanceof \wpdb ) {
			return $this->wpdb;
		}
		global $wpdb;
		return $wpdb;
	}

	private function log_error( string $task, \Throwable $e ): void {
		$this->logger->error(
			sprintf( 'MBA cron task "%s" failed: %s', $task, $e->getMessage() )
		);
		// Forward to Sentry when MBAWOO_REPORTS_SENTRY_DSN /
		// mbawoo_sentry_dsn is configured. No-ops otherwise; safe to
		// call unconditionally because Sentry::capture_exception
		// checks the parsed DSN before sending anything.
		Sentry::capture_exception(
			$e,
			array(
				'tags' => array(
					'subsystem' => 'cron',
					'task'      => $task,
				),
			)
		);
	}
}
