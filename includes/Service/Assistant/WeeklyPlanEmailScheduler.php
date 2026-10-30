<?php
/**
 * Weekly plan email scheduler (#13 Phase 2B WC port).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Service\Mail\WeeklyPlanMailer;

/**
 * Registers a wp_cron event (`mbawoo_weekly_plan_email_tick`) that fires
 * daily and:
 *   1. Reads the merchant's settings (enabled toggle + recipient + TZ).
 *      Bails when the toggle is off or no recipient is configured.
 *   2. Checks the 7-day debounce: if the most recent row in
 *      wp_mbawoo_reports_weekly_plan_email is younger than 7 days, skips this fire.
 *      This is what makes the cron "weekly" given a daily tick.
 *   3. Delegates to WeeklyPlanMailer::send() for the actual dispatch.
 *      The mailer writes its own log row regardless of outcome (sent,
 *      error, skipped_no_recipient, skipped_no_mailer) - that row is
 *      what the next tick reads to debounce.
 *
 * Why a daily tick (vs a wp_schedule_event(weekly))?
 *   WP-Cron's "weekly" interval is a 7-day pulse from the moment of
 *   first registration, which makes the actual send time drift across
 *   timezones and reactivations. A daily tick + a 7-day-since-last-send
 *   guard is the same pattern the BC port uses (PR #70) and the Shopify
 *   reference (PR #61); it keeps "the email arrives ~weekly, near the
 *   configured TZ's 13:00" without depending on wp_schedule_event's
 *   internal accounting.
 *
 * Timezone handling:
 *   wp_cron has no built-in TZ awareness; the scheduled event fires at
 *   roughly UTC 13:00 (one hour cushion either side because traffic
 *   drives WP-Cron). The merchant's configured TZ is only used for the
 *   "week of" label in the email body via WeeklyPlan::iso_date_monday().
 */
final class WeeklyPlanEmailScheduler {

	public const HOOK = 'mbawoo_weekly_plan_email_tick';

	public const OPT_ENABLED   = 'mbawoo_weekly_plan_email_enabled';
	public const OPT_RECIPIENT = 'mbawoo_weekly_plan_email_recipient';
	public const OPT_TIMEZONE  = 'mbawoo_weekly_plan_email_timezone';

	/** 7-day debounce. */
	private const SEVEN_DAYS_SECS = 7 * 86400;

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly WeeklyPlanMailer $mailer
	) {}

	/**
	 * Register the cron hook + ensure the event is scheduled. Called
	 * from Plugin::boot on every request; both calls are idempotent
	 * (wp_schedule_event no-ops if the hook is already on the queue).
	 */
	public function register_hooks(): void {
		add_action( self::HOOK, array( $this, 'tick' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/**
	 * Ensure the daily tick is on the wp_cron queue. Safe to call on
	 * every request - wp_next_scheduled short-circuits the duplicate
	 * registration.
	 */
	public function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			// Schedule to fire close to 13:00 UTC. wp_cron is
			// request-driven so the actual fire time will drift, but
			// 13:00 UTC is the target the BC + Shopify reference uses.
			$next_13_utc = $this->next_13_utc_after( time() );
			wp_schedule_event( $next_13_utc, 'daily', self::HOOK );
		}
	}

	/**
	 * One scheduled execution. Public for the tests and for wp_cron's
	 * dispatcher.
	 */
	public function tick( ?int $now_ts = null ): string {
		$now_ts = $now_ts ?? time();

		if ( ! $this->is_enabled() ) {
			return 'disabled';
		}

		$recipient = trim( (string) get_option( self::OPT_RECIPIENT, '' ) );
		if ( $recipient === '' ) {
			return 'no_recipient';
		}

		if ( $this->was_sent_recently( $now_ts ) ) {
			return 'debounced';
		}

		return $this->mailer->send( $recipient, $now_ts );
	}

	/**
	 * Reads the toggle. Defaults to "no" so a fresh install doesn't
	 * surprise the merchant with an email they never opted into.
	 */
	private function is_enabled(): bool {
		return get_option( self::OPT_ENABLED, 'no' ) === 'yes';
	}

	/**
	 * Has any row been written to wp_mbawoo_reports_weekly_plan_email in the last
	 * 7 days? Any status counts (sent, error, skipped_*) - the goal is
	 * "do not retry the send N times a day if today's attempt already
	 * happened."
	 */
	public function was_sent_recently( int $now_ts ): bool {
		$table  = $this->wpdb->prefix . 'mbawoo_reports_weekly_plan_email';
		$cutoff = gmdate( 'Y-m-d H:i:s', $now_ts - self::SEVEN_DAYS_SECS );
		$count  = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE sent_at >= %s",
				$cutoff
			)
		);
		return $count > 0;
	}

	/**
	 * Compute the next 13:00 UTC strictly after the given timestamp.
	 * Used by ensure_scheduled() so the first fire is at a predictable
	 * wall-clock time.
	 */
	private function next_13_utc_after( int $now_ts ): int {
		$today_13 = strtotime( gmdate( 'Y-m-d 13:00:00', $now_ts ) . ' UTC' );
		if ( $today_13 === false ) {
			// strtotime can't fail on these inputs, but defensively
			// fall back to +1h so we never return a past timestamp.
			return $now_ts + 3600;
		}
		if ( $today_13 <= $now_ts ) {
			$today_13 += 86400;
		}
		return $today_13;
	}

	/**
	 * Tear down on deactivation. Called from Setup\Deactivator.
	 */
	public static function on_deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
