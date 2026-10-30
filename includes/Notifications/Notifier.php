<?php
/**
 * Job-completion notifications: email and webhook.
 *
 * Listens on the `mbawoo_job_completed` and `mbawoo_job_failed` actions
 * fired by JobRunner and dispatches:
 *   - wp_mail() to the operator's alert address when set
 *   - wp_safe_remote_post() to the configured webhook URL
 *
 * Each channel is opt-in via the Settings page (Notifications
 * section). An empty option silences that channel; the listener
 * still fires but does nothing for that channel.
 *
 * Synchronous dispatch: email + webhook run inside the request
 * that completed the job (admin Run Now or wp-cron tick). This
 * adds 1-3s but keeps the architecture simple. Move to a
 * background queue if profiling shows we need to.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Notifications;


defined( 'ABSPATH' ) || exit;

final class Notifier {

	private const WEBHOOK_TIMEOUT_SECONDS = 5;

	public function register_hooks(): void {
		// Priority 10 (default) so any other listener in the same
		// hook can run before or after via different priorities.
		add_action( 'mbawoo_job_completed', array( $this, 'on_job_completed' ), 10, 2 );
		add_action( 'mbawoo_job_failed', array( $this, 'on_job_failed' ), 10, 2 );
	}

	/**
	 * @param array<string, mixed> $result JobRunner::run() shape
	 */
	public function on_job_completed( int $job_id, array $result ): void {
		$this->send_webhook( 'mba.job.completed', $job_id, $result );
		$this->send_completion_email_if_threshold( $job_id, $result );
	}

	/**
	 * @param array<string, mixed> $result JobRunner::run() shape
	 */
	public function on_job_failed( int $job_id, array $result ): void {
		$this->send_webhook( 'mba.job.failed', $job_id, $result );
		// Failures always email when the channel is configured;
		// the opportunity-score threshold doesn't apply to failures.
		$this->send_failure_email( $job_id, $result );
	}

	/**
	 * @param array<string, mixed> $result
	 */
	private function send_webhook( string $event, int $job_id, array $result ): void {
		$url = trim( (string) get_option( 'mbawoo_webhook_url', '' ) );
		if ( $url === '' ) {
			return;
		}

		$payload      = array(
			'event'   => $event,
			'job_id'  => $job_id,
			'site'    => get_site_url(),
			'result'  => $result,
			'sent_at' => gmdate( 'c' ),
		);
		$payload_json = (string) wp_json_encode( $payload );

		$headers = array(
			'Content-Type' => 'application/json',
			'User-Agent'   => 'MarketBasketAnalysis/' . MBAWOO_VERSION,
		);

		// HMAC the payload with the merchant's webhook secret so the
		// receiver can verify the request actually came from this
		// store (rather than a forged POST). Backward-compatible: if
		// the secret is empty, we skip the header. A settings warning
		// nudges the merchant to set one. Header shape mirrors common
		// / GitHub: "sha256=<hex>" so off-the-shelf verifiers work.
		$secret = trim( (string) get_option( 'mbawoo_notification_webhook_secret', '' ) );
		if ( $secret !== '' ) {
			$headers['X-MBA-Signature'] = 'sha256=' . hash_hmac( 'sha256', $payload_json, $secret );
		}

		// wp_safe_remote_post applies the host allowlist (filters
		// like http_request_host_is_external), which is correct
		// here because the merchant owns the URL.
		wp_safe_remote_post(
			$url,
			array(
				'timeout'  => self::WEBHOOK_TIMEOUT_SECONDS,
				'blocking' => true,
				'headers'  => $headers,
				'body'     => $payload_json,
			)
		);
	}

	/**
	 * @param array<string, mixed> $result
	 */
	private function send_completion_email_if_threshold( int $job_id, array $result ): void {
		$email = trim( (string) get_option( 'mbawoo_alert_email', '' ) );
		if ( $email === '' || ! is_email( $email ) ) {
			return;
		}

		$threshold = (float) get_option( 'mbawoo_min_opportunity_score', '0' );

		// Peek at the highest-scored opportunity from this job.
		// When the job emits nothing or the top score is below
		// threshold, skip the email but keep the webhook.
		global $wpdb;
		$opp_table = $wpdb->prefix . 'mbawoo_opportunities';
		$top_score = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(score) FROM %i WHERE job_id = %d',
				$opp_table,
				$job_id
			)
		);
		$top_score = $top_score === null ? 0.0 : (float) $top_score;

		if ( $top_score < $threshold ) {
			return;
		}

		$subject = sprintf(
			/* translators: 1: job ID, 2: formatted opportunity score */
			__( '[MBA] Job #%1$d completed, top opportunity score %2$s', 'marketbasketanalysis' ),
			$job_id,
			number_format( $top_score, 2 )
		);

		$body = sprintf(
			/* translators: 1: job ID, 2: score, 3: rules, 4: txns, 5: opportunities URL */
			__(
				"Good news: job %1\$d is done, and the top result clears your alert threshold.\n\nTop opportunity score: %2\$s\nRules emitted: %3\$d\nTransactions analyzed: %4\$d\n\nSee what your customers are pairing up: %5\$s",
				'marketbasketanalysis'
			),
			$job_id,
			number_format( $top_score, 2 ),
			(int) ( $result['rules_emitted'] ?? 0 ),
			(int) ( $result['transactions'] ?? 0 ),
			admin_url( 'admin.php?page=mbawoo-opportunities' )
		);

		wp_mail( $email, $subject, $body );
	}

	/**
	 * @param array<string, mixed> $result
	 */
	private function send_failure_email( int $job_id, array $result ): void {
		$email = trim( (string) get_option( 'mbawoo_alert_email', '' ) );
		if ( $email === '' || ! is_email( $email ) ) {
			return;
		}

		$subject = sprintf(
			/* translators: 1: job ID */
			__( '[MBA] Job #%d FAILED', 'marketbasketanalysis' ),
			$job_id
		);

		$body = sprintf(
			/* translators: 1: job ID, 2: error message, 3: runtime ms, 4: Jobs page URL */
			__(
				"Job %1\$d failed.\n\nError: %2\$s\nRuntime: %3\$d ms\n\nReview at: %4\$s",
				'marketbasketanalysis'
			),
			$job_id,
			(string) ( $result['error'] ?? 'unknown' ),
			(int) ( $result['runtime_ms'] ?? 0 ),
			admin_url( 'admin.php?page=mbawoo-jobs' )
		);

		wp_mail( $email, $subject, $body );
	}
}
