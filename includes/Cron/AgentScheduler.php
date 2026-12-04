<?php
/**
 * wp_cron registration for the autonomous merchandising agent.
 *
 * Registers a single event (`mbawoo_reports_agent_tick`) on the
 * configured recurrence. The recurrence is read from the
 * mbawoo_reports_agent_frequency option (default: daily). When the
 * frequency option changes, the scheduler reschedules on the next
 * plugins_loaded so the merchant's choice takes effect immediately.
 *
 * Keeps the cron registration out of Activator so the schedule can
 * adapt at runtime without a re-activation. Activator only seeds the
 * default option values.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Cron;

use MarketBasketAnalysis\WooCommerce\FeatureFlags;
use MarketBasketAnalysis\WooCommerce\Observability\Sentry;
use MarketBasketAnalysis\WooCommerce\Repository\AgentApprovalRepository;
use MarketBasketAnalysis\WooCommerce\Service\Agent\AutonomousAgent;
use MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlan;

defined( 'ABSPATH' ) || exit;

final class AgentScheduler {

	public const HOOK = 'mbawoo_reports_agent_tick';

	public function register_hooks(): void {
		add_action( 'plugins_loaded', array( $this, 'ensure_scheduled' ), 20 );
		add_action( 'update_option_' . AutonomousAgent::OPT_FREQUENCY, array( $this, 'reschedule_on_change' ), 10, 0 );
		add_action( 'update_option_' . AutonomousAgent::OPT_ENABLED, array( $this, 'reschedule_on_change' ), 10, 0 );
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	public function ensure_scheduled(): void {
		if ( ! AutonomousAgent::is_enabled() ) {
			$next = wp_next_scheduled( self::HOOK );
			if ( $next ) {
				wp_unschedule_event( $next, self::HOOK );
			}
			return;
		}
		$freq    = AutonomousAgent::frequency();
		$current = wp_get_scheduled_event( self::HOOK );
		if ( $current && isset( $current->schedule ) && $current->schedule === $freq ) {
			return;
		}
		if ( $current ) {
			wp_unschedule_event( $current->timestamp, self::HOOK );
		}
		wp_schedule_event( time() + 60, $freq, self::HOOK );
	}

	public function reschedule_on_change(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( $next ) {
			wp_unschedule_event( $next, self::HOOK );
		}
		$this->ensure_scheduled();
	}

	/**
	 * Cron tick handler. Builds the agent on demand so the wpdb
	 * global is fully populated by the time it runs (cron fires
	 * after plugins_loaded but before WP request lifecycle in the
	 * web path).
	 */
	public function run(): void {
		if ( ! FeatureFlags::autonomous_agent_enabled() ) {
			return;
		}
		global $wpdb;
		if ( ! $wpdb ) {
			return;
		}
		// Bubble exceptions up to Sentry (no-op when DSN unset) so a
		// failing agent tick doesn't go silent in cron logs.
		try {
			$repo  = new AgentApprovalRepository( $wpdb );
			$plan  = new WeeklyPlan( $wpdb );
			$agent = new AutonomousAgent( $plan, $repo );
			$agent->tick();
		} catch ( \Throwable $e ) {
			Sentry::capture_exception(
				$e,
				array(
					'tags' => array(
						'subsystem' => 'cron',
						'task'      => 'agent_tick',
					),
				)
			);
			throw $e;
		}
	}
}
