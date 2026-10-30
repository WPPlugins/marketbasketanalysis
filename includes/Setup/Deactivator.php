<?php
/**
 * Plugin deactivation: unschedule cron, but DO NOT drop tables.
 *
 * Tables and options survive deactivation so users who toggle the
 * plugin off temporarily don't lose mining history. Uninstall is
 * separate (`uninstall.php`) and handles the destructive cleanup
 * only when the user explicitly chooses "delete" in the plugins
 * screen.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Setup;

defined( 'ABSPATH' ) || exit;

final class Deactivator {

	public static function deactivate(): void {
		// Unschedule every MBA cron event. wp_unschedule_event needs
		// the timestamp + hook, so we look up the next-scheduled
		// timestamp first.
		$timestamp = wp_next_scheduled( 'mbawoo_cron_hourly' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'mbawoo_cron_hourly' );
		}

		// Belt-and-braces: clear any other queued runs of our hook
		// (could exist if the user manually triggered a one-off).
		wp_clear_scheduled_hook( 'mbawoo_cron_hourly' );

		// Cancel any pending setup-tips drip steps so a deactivated
		// plugin doesn't keep emailing the merchant after they walk
		// away. Activation never restarts them (the sequence starts
		// only on an explicit opt-in).
		\MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence::on_deactivate();

		// Tear down the daily weekly-plan email tick. Same idempotent
		// pattern as the post-install drip.
		\MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlanEmailScheduler::on_deactivate();

		// Tear down the daily catalog-enrichment scan tick (Tier 2). Same
		// idempotent pattern: the EnrichmentScanCron self-schedules on the
		// next request when the merchant re-enables it.
		\MarketBasketAnalysis\WooCommerce\Cron\EnrichmentScanCron::on_deactivate();

		flush_rewrite_rules();
	}
}
