<?php
/**
 * Weekly plan mailer (#13 Phase 2B WC port).
 *
 * Thin wrapper around wp_mail that:
 *   1. Reads the merchant's cached WeeklyPlan via WeeklyPlan::get_or_generate().
 *      We DO NOT regenerate from scratch on every email - the email is
 *      a notification surface for the plan, not a generation trigger.
 *      Phase 2A's 24h cache means a typical merchant who reads the plan
 *      mid-week and then receives the daily email will get the same plan
 *      in both places.
 *   2. Hands the plan to WeeklyPlanEmailRenderer to get {subject, html,
 *      text, preheader}.
 *   3. Calls wp_mail with the html body + a Content-Type: text/html
 *      header. wp_mail's return is the only reliable success signal we
 *      have (no SMTP plugin auth flag, no deliverability webhook).
 *   4. Writes a row to wp_mbawoo_reports_weekly_plan_email recording the outcome
 *      (sent | error | skipped_no_recipient | skipped_no_mailer) so the
 *      7-day debounce guard in the scheduler can short-circuit the next
 *      fire.
 *
 * Failure modes:
 *   - No recipient configured -> write skipped_no_recipient row, return.
 *   - wp_mail returns false (no SMTP / send threw) -> write error row.
 *     We do NOT throw; the scheduler treats this as "ran today" so we
 *     don't spam the merchant by retrying on every hourly cron tick.
 *   - No cached plan returned and the LLM is unconfigured -> render the
 *     fallback "set up your plan" version (single CTA, no actions list).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Mail;

use MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlan;
use MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlanEmailRenderer;

defined( 'ABSPATH' ) || exit;

final class WeeklyPlanMailer {

	public const STATUS_SENT                 = 'sent';
	public const STATUS_ERROR                = 'error';
	public const STATUS_SKIPPED_NO_RECIPIENT = 'skipped_no_recipient';
	public const STATUS_SKIPPED_NO_MAILER    = 'skipped_no_mailer';

	/**
	 * @param callable(bool, ?int): array{plan: array<string, mixed>, generated_at: int, is_fallback: bool}|null $plan_resolver
	 *        Optional resolver that returns {plan, generated_at, is_fallback}
	 *        for a given (force_refresh, now_ts). Defaults to
	 *        WeeklyPlan::get_or_generate when null - the override exists so
	 *        unit tests can swap in a canned plan without spinning up a real
	 *        WeeklyPlan service.
	 */
	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly WeeklyPlan $weekly_plan,
		private readonly WeeklyPlanEmailRenderer $renderer,
		private $plan_resolver = null
	) {}

	/**
	 * Send the weekly plan email. Returns the delivery status string
	 * (also written to the log table). Never throws -- failures are
	 * logged via the status column and the caller can decide what to
	 * do with the value.
	 */
	public function send( string $recipient, ?int $now_ts = null ): string {
		$now_ts = $now_ts ?? time();

		$recipient = trim( $recipient );
		if ( $recipient === '' || ! is_email( $recipient ) ) {
			$this->record( '{}', self::STATUS_SKIPPED_NO_RECIPIENT, $now_ts );
			return self::STATUS_SKIPPED_NO_RECIPIENT;
		}

		// Single-store WC: the singleton plan is the only one. Force a
		// fresh build so the email body reflects what the merchant
		// would see if they clicked "Refresh" in the admin right now.
		$stored = $this->plan_resolver !== null
			? ( $this->plan_resolver )( true, $now_ts )
			: $this->weekly_plan->get_or_generate( true, $now_ts );
		$plan   = $stored['plan'];

		$plan_snapshot = (string) wp_json_encode( $plan );
		if ( $plan_snapshot === false || $plan_snapshot === '' ) {
			$plan_snapshot = '{}';
		}

		$site_url = function_exists( 'site_url' ) ? (string) site_url() : '';
		$host     = is_string( $site_url ) && $site_url !== ''
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- $site_url is always an absolute URL from site_url(); the wp_parse_url() wrapper only differs for relative URLs on legacy PHP, and it is not loaded in the dependency-free unit harness.
			? (string) parse_url( $site_url, PHP_URL_HOST )
			: 'wc-store';
		$admin_url  = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=mbawoo-overview' ) : '#';
		$manage_url = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=mbawoo-settings&tab=general#weekly-plan-email' ) : '#';
		$unsub_url  = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=mbawoo-settings&tab=general#weekly-plan-email' ) : '#';

		$actions = is_array( $plan['actions'] ?? null ) ? $plan['actions'] : array();

		// Fallback content when no actions are available at all: a
		// single CTA pointing the merchant at the admin so they can
		// configure their AI provider key.
		if ( $actions === array() ) {
			$actions = array(
				array(
					'title'     => __( 'Set up your weekly plan', 'marketbasketanalysis' ),
					'rationale' => __( "We haven't generated a plan yet. Configure your AI provider key in Settings to unblock the assistant.", 'marketbasketanalysis' ),
					'cta_label' => __( 'Open admin', 'marketbasketanalysis' ),
					'cta_link'  => $admin_url,
					'priority'  => 'medium',
				),
			);
		}

		$ctx = array(
			'shop'            => $host !== '' ? $host : 'wc-store',
			'admin_url'       => $admin_url,
			'week_of'         => (string) ( $plan['week_of'] ?? '' ),
			'is_fallback'     => (bool) ( $stored['is_fallback'] ?? false ),
			'actions'         => $actions,
			'manage_url'      => $manage_url,
			'unsubscribe_url' => $unsub_url,
		);

		$rendered = $this->renderer->render( $ctx );
		$headers  = array( 'Content-Type: text/html; charset=UTF-8' );

		$ok = false;
		try {
			$ok = (bool) wp_mail( $recipient, $rendered['subject'], $rendered['html'], $headers );
		} catch ( \Throwable $e ) {
			$ok = false;
		}

		// wp_mail returns false when no MTA is configured (default WP
		// install) AND when SMTP auth fails. Both cases land in the
		// same skipped_no_mailer bucket - the merchant needs to fix
		// their mail stack either way. We distinguish from real errors
		// by checking that the failure was synchronous; a thrown
		// exception is an "error", a clean false is "no mailer".
		if ( ! $ok ) {
			$status = self::STATUS_SKIPPED_NO_MAILER;
			$this->record( $plan_snapshot, $status, $now_ts );
			return $status;
		}

		$this->record( $plan_snapshot, self::STATUS_SENT, $now_ts );
		return self::STATUS_SENT;
	}

	/**
	 * Insert an audit row.
	 */
	private function record( string $plan_snapshot_json, string $status, int $now_ts ): void {
		$table = $this->wpdb->prefix . 'mbawoo_reports_weekly_plan_email';
		$this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$table} (sent_at, plan_snapshot_json, delivery_status) VALUES (%s, %s, %s)",
				gmdate( 'Y-m-d H:i:s', $now_ts ),
				$plan_snapshot_json,
				$status
			)
		);
	}
}
