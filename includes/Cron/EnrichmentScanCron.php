<?php
/**
 * WP-Cron worker for periodic catalog enrichment scans (Tier 2).
 *
 * WooCommerce port of
 * packages/bigcommerce/app/services/enrichment/scanCron.server.ts. The
 * BigCommerce worker iterates every paid store; on WooCommerce there is
 * exactly one store per install, so this schedules a single daily tick that
 * runs CatalogScanner for this site when it is eligible.
 *
 * Eligibility (both gates match the manual "Scan catalog" admin action, so
 * the cron never spends where the in-page button would refuse):
 *   - the merchant opted the scheduled scan in (mbawoo_enrichment_scan_enabled),
 *   - a BYO LLM key is configured (the enricher's client is_configured()).
 *
 * Idempotency: CatalogScanner upserts pending cache rows and skips cache
 * hits without spending tokens, so a re-scan refreshes rather than
 * duplicates. The token budget gate stops the scan cold once the monthly
 * cap is reached, so a daily cron can never burn past the cap.
 *
 * Cron registration lives here (not the Activator) so the schedule can adapt
 * at runtime when the merchant flips the opt-in, matching the AgentScheduler
 * pattern. The Activator only seeds the default option value.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Cron;

use MarketBasketAnalysis\WooCommerce\FeatureFlags;
use MarketBasketAnalysis\WooCommerce\Observability\Sentry;
use MarketBasketAnalysis\WooCommerce\Ai\ClaudeClient;
use MarketBasketAnalysis\WooCommerce\Service\Enrichment\CatalogScanner;
use MarketBasketAnalysis\WooCommerce\Service\Enrichment\Enricher;

defined( 'ABSPATH' ) || exit;

final class EnrichmentScanCron {

	public const HOOK = 'mbawoo_reports_enrichment_scan_tick';

	/** Opt-in toggle for the scheduled scan. Off by default. */
	public const OPT_ENABLED = 'mbawoo_enrichment_scan_enabled';

	public function register_hooks(): void {
		add_action( 'plugins_loaded', array( $this, 'ensure_scheduled' ), 20 );
		add_action( 'update_option_' . self::OPT_ENABLED, array( $this, 'reschedule_on_change' ), 10, 0 );
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/** Whether the merchant opted the scheduled scan in. */
	public static function is_enabled(): bool {
		return 'yes' === (string) get_option( self::OPT_ENABLED, 'no' );
	}

	/**
	 * Register (or tear down) the daily tick to match the opt-in. When the
	 * scan is disabled, any existing schedule is unscheduled so a toggled-off
	 * site stops scanning on the next request.
	 */
	public function ensure_scheduled(): void {
		if ( ! self::is_enabled() ) {
			$next = wp_next_scheduled( self::HOOK );
			if ( $next ) {
				wp_unschedule_event( $next, self::HOOK );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'daily', self::HOOK );
		}
	}

	public function reschedule_on_change(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( $next ) {
			wp_unschedule_event( $next, self::HOOK );
		}
		$this->ensure_scheduled();
	}

	/**
	 * Daily tick. Re-checks every eligibility gate at run time (the opt-in
	 * could have flipped, the key could have been removed, the plan could
	 * have lapsed) so the cron never spends where the manual action would
	 * refuse. Bubbles exceptions to Sentry (no-op when DSN unset) so a
	 * failing scan does not go silent in cron logs.
	 */
	public function run(): void {
		if ( ! FeatureFlags::catalog_tools_enabled() ) {
			return;
		}
		if ( ! self::is_enabled() ) {
			return;
		}
		if ( ! ( new ClaudeClient() )->is_configured() ) {
			return;
		}

		try {
			( new CatalogScanner() )->scan();
		} catch ( \Throwable $e ) {
			Sentry::capture_exception(
				$e,
				array(
					'tags' => array(
						'subsystem' => 'cron',
						'task'      => 'enrichment_scan',
					),
				)
			);
			throw $e;
		}
	}

	/**
	 * Unschedule the tick. Called from the Deactivator so a deactivated
	 * plugin stops scanning. Idempotent.
	 */
	public static function on_deactivate(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( $next ) {
			wp_unschedule_event( $next, self::HOOK );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}
}
