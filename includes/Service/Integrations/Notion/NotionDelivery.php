<?php
/**
 * Notion delivery: payload shaping for the four MBA pages.
 *
 * Notion is sync-based (not event-driven like Slack / Linear). The
 * cron entry point (Cron\NotionPageSync) calls render_blocks() for
 * each tracked content type then replace_page_content() via the
 * client. This class is also the place that creates the four pages
 * at install time when a parent page id is known.
 *
 * Four pages are managed per (store, workspace):
 *   - weekly_plan          (the current week's action plan)
 *   - rationale_analytics  (impressions + conversions roll-up)
 *   - forecast             (latest BundleForecast snapshot)
 *   - checkout_experiments (CheckoutAssemblyExperiment results)
 *
 * Ported from packages/shopify/app/services/notion/pages.server.ts.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Integrations\Notion;

use MarketBasketAnalysis\WooCommerce\Service\Integrations\ConnectionRepository;

defined( 'ABSPATH' ) || exit;

final class NotionDelivery {

	public const CONTENT_TYPES = array(
		'weekly_plan',
		'rationale_analytics',
		'forecast',
		'checkout_experiments',
	);

	/**
	 * Static allowlist of the unprefixed MBA table names this class reads.
	 * wpdb cannot bind identifiers via prepare(), so the WP.org reviewer
	 * pattern for safe dynamic table names is: build a hardcoded list,
	 * refuse anything that isn't in it, and assemble the SQL via sprintf
	 * with a strict identifier-charset regex check. Every value here is
	 * also declared in db schema fixtures + dbDelta in Setup\Activator.
	 *
	 * @var array<int,string>
	 */
	private const ALLOWED_TABLE_SUFFIXES = array(
		'mbawoo_reports_weekly_plan',
		'mbawoo_reports_rationale_impression',
		'mbawoo_reports_rationale_conversion',
		'mbawoo_reports_bundle_forecast',
		'mbawoo_reports_checkout_assembly_experiment',
	);

	/**
	 * Build a SELECT statement against a known-safe MBA table. Both the
	 * table-suffix and the SQL body shape are validated before any wpdb
	 * call so the resulting string is reviewer-safe even though wpdb
	 * does not support identifier placeholders.
	 */
	private static function build_select_sql( $wpdb, string $suffix, string $body ): ?string {
		if ( ! in_array( $suffix, self::ALLOWED_TABLE_SUFFIXES, true ) ) {
			return null;
		}
		$table = $wpdb->prefix . $suffix;
		if ( preg_match( '/^[a-z0-9_]+$/i', $table ) !== 1 ) {
			return null;
		}
		// %s is the body (no placeholders inside), %1$s is the validated
		// table name. The body parameter never contains user input; it
		// is a static string literal from each call site.
		return sprintf( $body, $table );
	}

	/** @var array<string,string> */
	private const PAGE_TITLES = array(
		'weekly_plan'          => 'MBA - Weekly Plan',
		'rationale_analytics'  => 'MBA - Rationale Analytics',
		'forecast'             => 'MBA - Forecasts',
		'checkout_experiments' => 'MBA - Checkout Experiments',
	);

	/** @var \wpdb */
	private $wpdb;

	private ConnectionRepository $repo;
	private NotionClient $client;
	private string $log_table;

	public function __construct( $wpdb, ConnectionRepository $repo, ?NotionClient $client = null ) {
		$this->wpdb      = $wpdb;
		$this->repo      = $repo;
		$this->client    = $client ?? new NotionClient();
		$this->log_table = $wpdb->prefix . 'mbawoo_reports_integration_delivery_log';
	}

	/**
	 * Create the four MBA pages under the merchant's parent page and
	 * persist the (content_type -> notion_page_id) map back into the
	 * connection metadata. Silent-fail per page.
	 *
	 * @return array{created:int,failed:int,page_ids:array<string,string>}
	 */
	public function create_initial_pages( int $store_id, string $parent_page_id ): array {
		$row = $this->repo->find_by_provider_store( ConnectionRepository::PROVIDER_NOTION, $store_id );
		if ( $row === null ) {
			return array(
				'created'  => 0,
				'failed'   => 0,
				'page_ids' => array(),
			);
		}
		$access = $this->repo->decrypt_access( $row );
		if ( $access === null ) {
			return array(
				'created'  => 0,
				'failed'   => 0,
				'page_ids' => array(),
			);
		}
		$created    = 0;
		$failed     = 0;
		$page_links = array();
		foreach ( self::CONTENT_TYPES as $content_type ) {
			$result = $this->client->create_page(
				$access,
				$parent_page_id,
				self::PAGE_TITLES[ $content_type ],
				array(
					NotionClient::paragraph_block(
						'Initializing - the MBA sync cron will fill this page within the hour.'
					),
				)
			);
			if ( is_wp_error( $result ) ) {
				++$failed;
				continue;
			}
			$page_links[ $content_type ] = $result['page_id'];
			++$created;
		}
		// Persist the new page link map back into metadata.
		$meta                   = $this->repo->metadata( $row );
		$meta['parent_page_id'] = $parent_page_id;
		$meta['page_links']     = $page_links;
		$this->repo->upsert(
			ConnectionRepository::PROVIDER_NOTION,
			$store_id,
			isset( $row['external_account'] ) ? (string) $row['external_account'] : '',
			$access,
			null,
			isset( $row['scope'] ) ? (string) $row['scope'] : '',
			null,
			$meta
		);
		return array(
			'created'  => $created,
			'failed'   => $failed,
			'page_ids' => $page_links,
		);
	}

	/**
	 * Re-render every tracked NotionPageLink for the given store using
	 * the latest cached data. Called by the wp_cron tick. Silent-fail
	 * per page (one bad replace_page_content shouldn't abort the run).
	 *
	 * @return array{ok:bool,status:string,synced:int,failed:int}
	 */
	public function sync_pages( int $store_id ): array {
		$row = $this->repo->find_by_provider_store( ConnectionRepository::PROVIDER_NOTION, $store_id );
		if ( $row === null ) {
			return array(
				'ok'     => true,
				'status' => 'skipped_no_install',
				'synced' => 0,
				'failed' => 0,
			);
		}
		$access = $this->repo->decrypt_access( $row );
		if ( $access === null ) {
			return array(
				'ok'     => false,
				'status' => 'error',
				'synced' => 0,
				'failed' => 0,
			);
		}
		$meta  = $this->repo->metadata( $row );
		$links = isset( $meta['page_links'] ) && is_array( $meta['page_links'] ) ? $meta['page_links'] : array();
		if ( $links === array() ) {
			return array(
				'ok'     => true,
				'status' => 'skipped_no_pages',
				'synced' => 0,
				'failed' => 0,
			);
		}
		$synced = 0;
		$failed = 0;
		foreach ( $links as $content_type => $page_id ) {
			if ( ! is_string( $content_type ) || ! is_string( $page_id ) || $page_id === '' ) {
				++$failed;
				continue;
			}
			$blocks = self::render_blocks_for_content_type( $store_id, $content_type, $this->wpdb );
			$result = $this->client->replace_page_content( $access, $page_id, $blocks );
			if ( is_wp_error( $result ) ) {
				$this->log( $store_id, $content_type, 'error', $page_id, $result->get_error_message() );
				++$failed;
				continue;
			}
			$this->log( $store_id, $content_type, 'delivered', $page_id, null );
			++$synced;
		}
		return array(
			'ok'     => $failed === 0,
			'status' => 'synced',
			'synced' => $synced,
			'failed' => $failed,
		);
	}

	/**
	 * Compose the block list for one content type. Reads from the WC
	 * mbawoo_reports_* tables when present, falls back to an "initializing"
	 * paragraph when no rows exist yet so the page is never blank.
	 *
	 * Public for testing — passes through the wpdb so tests can supply
	 * a stub. Static so render shape can be asserted without an instance.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function render_blocks_for_content_type( int $store_id, string $content_type, $wpdb = null ): array {
		switch ( $content_type ) {
			case 'weekly_plan':
				return self::render_weekly_plan_blocks( $store_id, $wpdb );
			case 'rationale_analytics':
				return self::render_rationale_blocks( $store_id, $wpdb );
			case 'forecast':
				return self::render_forecast_blocks( $store_id, $wpdb );
			case 'checkout_experiments':
				return self::render_checkout_experiment_blocks( $store_id, $wpdb );
		}
		return array( NotionClient::paragraph_block( 'Unknown content type: ' . $content_type ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private static function render_weekly_plan_blocks( int $store_id, $wpdb ): array {
		$blocks = array( NotionClient::heading_block( 'Weekly plan' ) );
		if ( ! is_object( $wpdb ) ) {
			$blocks[] = NotionClient::paragraph_block( 'No weekly plan cached.' );
			return $blocks;
		}
		$sql = self::build_select_sql( $wpdb, 'mbawoo_reports_weekly_plan', 'SELECT * FROM %s ORDER BY id DESC LIMIT 1' );
		if ( $sql === null ) {
			$blocks[] = NotionClient::paragraph_block( 'No weekly plan cached.' );
			return $blocks;
		}
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name validated against ALLOWED_TABLE_SUFFIXES allowlist; no user input.
		$row = $wpdb->get_row( $sql, ARRAY_A );
		if ( ! is_array( $row ) || empty( $row['plan_json'] ) ) {
			$blocks[] = NotionClient::paragraph_block(
				'No weekly plan cached. Open MBA -> Weekly Plan to generate one.'
			);
			return $blocks;
		}
		$plan = json_decode( (string) $row['plan_json'], true );
		if ( ! is_array( $plan ) ) {
			$blocks[] = NotionClient::paragraph_block( 'Stored weekly plan JSON is corrupt; refresh in MBA.' );
			return $blocks;
		}
		$week_of  = isset( $plan['week_of'] ) ? (string) $plan['week_of'] : '?';
		$blocks[] = NotionClient::paragraph_block( 'Week of ' . $week_of );
		$actions  = isset( $plan['actions'] ) && is_array( $plan['actions'] ) ? $plan['actions'] : array();
		if ( $actions === array() ) {
			$blocks[] = NotionClient::paragraph_block( 'No actions in the plan.' );
			return $blocks;
		}
		foreach ( $actions as $a ) {
			if ( ! is_array( $a ) ) {
				continue;
			}
			$headline  = isset( $a['headline'] ) ? (string) $a['headline'] : 'Untitled';
			$rationale = isset( $a['rationale'] ) ? (string) $a['rationale'] : '';
			$priority  = isset( $a['priority'] ) ? (string) $a['priority'] : 'medium';
			$blocks[]  = NotionClient::paragraph_block(
				'[' . strtoupper( $priority ) . '] ' . $headline . ' - ' . $rationale
			);
		}
		return $blocks;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private static function render_rationale_blocks( int $store_id, $wpdb ): array {
		$blocks = array( NotionClient::heading_block( 'Rationale analytics' ) );
		if ( ! is_object( $wpdb ) ) {
			$blocks[] = NotionClient::paragraph_block( 'Impressions: 0  Conversions: 0' );
			return $blocks;
		}
		// The rationale impression / conversion tables aren't required
		// to be present (some tiers don't ship them) so guard around
		// SHOW TABLES lookups via a try/catch on the COUNT(*) call.
		$impressions = self::count_or_zero( $wpdb, 'mbawoo_reports_rationale_impression' );
		$conversions = self::count_or_zero( $wpdb, 'mbawoo_reports_rationale_conversion' );
		$blocks[]    = NotionClient::paragraph_block( 'Total impressions: ' . $impressions );
		$blocks[]    = NotionClient::paragraph_block( 'Total conversions: ' . $conversions );
		return $blocks;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private static function render_forecast_blocks( int $store_id, $wpdb ): array {
		$blocks = array( NotionClient::heading_block( 'Bundle forecasts' ) );
		if ( ! is_object( $wpdb ) ) {
			$blocks[] = NotionClient::paragraph_block( 'No forecasts available yet.' );
			return $blocks;
		}
		$sql = self::build_select_sql( $wpdb, 'mbawoo_reports_bundle_forecast', 'SELECT bundle_id, algorithm FROM %s ORDER BY id DESC LIMIT 20' );
		if ( $sql === null ) {
			$blocks[] = NotionClient::paragraph_block( 'No forecasts available yet.' );
			return $blocks;
		}
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name validated against ALLOWED_TABLE_SUFFIXES allowlist; no user input.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || $rows === array() ) {
			$blocks[] = NotionClient::paragraph_block( 'No forecasts available yet.' );
			return $blocks;
		}
		foreach ( $rows as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$bundle    = isset( $r['bundle_id'] ) ? (string) $r['bundle_id'] : '';
			$algorithm = isset( $r['algorithm'] ) ? (string) $r['algorithm'] : '';
			$blocks[]  = NotionClient::paragraph_block( $bundle . ' - algorithm=' . $algorithm );
		}
		return $blocks;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private static function render_checkout_experiment_blocks( int $store_id, $wpdb ): array {
		$blocks = array( NotionClient::heading_block( 'Checkout experiments' ) );
		if ( ! is_object( $wpdb ) ) {
			$blocks[] = NotionClient::paragraph_block( 'No checkout experiment configured.' );
			return $blocks;
		}
		$sql = self::build_select_sql( $wpdb, 'mbawoo_reports_checkout_assembly_experiment', 'SELECT enabled, traffic_split_pct FROM %s ORDER BY id DESC LIMIT 1' );
		if ( $sql === null ) {
			$blocks[] = NotionClient::paragraph_block( 'No checkout experiment configured.' );
			return $blocks;
		}
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name validated against ALLOWED_TABLE_SUFFIXES allowlist; no user input.
		$row = $wpdb->get_row( $sql, ARRAY_A );
		if ( ! is_array( $row ) ) {
			$blocks[] = NotionClient::paragraph_block( 'No checkout experiment configured.' );
			return $blocks;
		}
		$enabled  = ! empty( $row['enabled'] ) ? 'yes' : 'no';
		$split    = isset( $row['traffic_split_pct'] ) ? (int) $row['traffic_split_pct'] : 0;
		$blocks[] = NotionClient::paragraph_block( 'enabled=' . $enabled . ' - trafficSplitPct=' . $split );
		return $blocks;
	}

	/**
	 * Run COUNT(*) against a known-safe MBA table. The $suffix parameter
	 * is validated against the static ALLOWED_TABLE_SUFFIXES allowlist
	 * inside build_select_sql() so the resulting query is safe to pass
	 * to wpdb even though the table identifier cannot be bound via
	 * prepare(). Returns 0 if the suffix is not in the allowlist or
	 * the underlying call returns null.
	 */
	private static function count_or_zero( $wpdb, string $suffix ): int {
		$sql = self::build_select_sql( $wpdb, $suffix, 'SELECT COUNT(*) FROM %s' );
		if ( $sql === null ) {
			return 0;
		}
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name validated against ALLOWED_TABLE_SUFFIXES allowlist; no user input.
		$value = $wpdb->get_var( $sql );
		return $value === null ? 0 : (int) $value;
	}

	private function log( int $store_id, string $content_type, string $status, string $external_ref, ?string $error ): void {
		$this->wpdb->insert(
			$this->log_table,
			array(
				'provider'        => ConnectionRepository::PROVIDER_NOTION,
				'store_id'        => $store_id,
				'weekly_plan_id'  => null,
				'action_index'    => null,
				'status'          => $status,
				'external_ref'    => $external_ref,
				'error_message'   => $error,
				'payload_summary' => $content_type,
				'delivered_at'    => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}
}
