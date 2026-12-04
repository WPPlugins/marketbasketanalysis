<?php
/**
 * WP-Cron entry that rewrites the four MBA Notion pages on a recurring
 * schedule.
 *
 * Notion is sync-based (not event-driven like Slack / Linear). On every
 * tick we resolve the connected install via the connection repository,
 * render the per-content-type blocks from the latest cached data, and
 * call replace_page_content() through the NotionClient.
 *
 * Schedule: hourly. Registered against its own hook (mbawoo_notion_sync_tick)
 * so the merchant can `wp cron event delete` / re-schedule independently
 * of the main dispatcher.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Cron;

use MarketBasketAnalysis\WooCommerce\FeatureFlags;
use MarketBasketAnalysis\WooCommerce\Observability\Sentry;
use MarketBasketAnalysis\WooCommerce\Service\Integrations\ConnectionRepository;
use MarketBasketAnalysis\WooCommerce\Service\Integrations\Notion\NotionDelivery;

defined( 'ABSPATH' ) || exit;

final class NotionPageSync {

	public const HOOK     = 'mbawoo_notion_sync_tick';
	public const SCHEDULE = 'hourly';

	public function register_hooks(): void {
		add_action( self::HOOK, array( $this, 'tick' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/**
	 * Make sure the recurring event is registered exactly once. Cheap to
	 * call on every request; wp_next_scheduled short-circuits when
	 * already booked.
	 */
	public function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, self::SCHEDULE, self::HOOK );
		}
	}

	/**
	 * Static helper so the Activator / Deactivator can clean up the
	 * scheduled event without booting the cron class.
	 */
	public static function unschedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( $next !== false ) {
			wp_unschedule_event( $next, self::HOOK );
		}
	}

	public function tick(): void {
		if ( ! FeatureFlags::integrations_enabled() ) {
			return;
		}
		global $wpdb;
		try {
			$repo     = new ConnectionRepository( $wpdb );
			$delivery = new NotionDelivery( $wpdb, $repo );
			// Singleton store on WC (store_id=0); multi-store deployments
			// can iterate stores via the same delivery API.
			$delivery->sync_pages( 0 );
		} catch ( \Throwable $e ) {
			Sentry::capture_exception(
				$e,
				array(
					'tags' => array(
						'subsystem' => 'cron',
						'task'      => 'notion_sync',
					),
				)
			);
			throw $e;
		}
	}
}
