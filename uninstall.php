<?php
/**
 * Fires when the user deletes the plugin from the Plugins screen.
 *
 * Deactivation (separate path) keeps tables. Uninstall is destructive
 * by design — the merchant chose "Delete" in WP admin.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$mbawoo_prefix = $wpdb->prefix;

// Wave-0 tables: bare "{$prefix}mbawoo_*" names that predate the
// mbawoo_reports_ convention (packages/woocommerce/CLAUDE.md, "DB table
// prefix"). Each one is an inline CREATE TABLE string inside
// Setup\Activator::create_tables() rather than a MarketBasketAnalysis\WooCommerce\Database\*Table
// class, so there is nothing to introspect for these: this list has to
// stay in lockstep with Activator::create_tables() BY HAND. Add a bare
// mbawoo_* table there, add its name here too.
//
// mbawoo_api_keys / mbawoo_feed_tokens hold credential hashes. mbawoo_rationale_*
// holds cached LLM-generated copy, not credentials, but it is still
// merchant data that "Delete" must remove along with everything else
// here.
$mbawoo_bare_tables = array(
	"{$mbawoo_prefix}mbawoo_opportunities",
	"{$mbawoo_prefix}mbawoo_rules",
	"{$mbawoo_prefix}mbawoo_jobs",
	"{$mbawoo_prefix}mbawoo_api_keys",
	"{$mbawoo_prefix}mbawoo_substitutions",
	"{$mbawoo_prefix}mbawoo_feed_tokens",
	"{$mbawoo_prefix}mbawoo_rationale_cache",
	"{$mbawoo_prefix}mbawoo_rationale_usage_event",
	"{$mbawoo_prefix}mbawoo_rationale_experiment",
	"{$mbawoo_prefix}mbawoo_rationale_impression",
	"{$mbawoo_prefix}mbawoo_rationale_conversion",
);

// mbawoo_reports_* tables: every one of these is defined by exactly one
// MarketBasketAnalysis\WooCommerce\Database\*Table class, one file per table (includes/Database/).
// This used to be a second hand-written list here, which is how
// mbawoo_reports_integration_connection (AES-256-GCM encrypted
// connector OAuth tokens) got left behind
// on uninstall: a *Table class was added for the installer and nobody
// remembered to also add its name to this file.
//
// WordPress runs uninstall.php standalone: it does not load
// marketbasketanalysis.php for the uninstall.php convention, so neither
// the MBAWOO_PLUGIN_DIR constant nor the MarketBasketAnalysis\WooCommerce\ autoloader exists here. But
// every *Table.php class is a pure schema-string builder with no
// dependency beyond the same defined('ABSPATH') guard this file already
// relies on: no hooks, no options, no other MBA classes (checked by
// hand, not assumed). That makes it safe to require each one directly
// and ask it for its own CREATE TABLE statement, then read the table
// name back out of that string, so this list can no longer drift from
// the installer: a new *Table.php class is picked up the next time a
// merchant uninstalls, with no second edit required here.
$mbawoo_reports_tables = array();
$mbawoo_database_dir   = __DIR__ . '/includes/Database';
$mbawoo_charset        = $wpdb->get_charset_collate();

foreach ( (array) glob( $mbawoo_database_dir . '/*Table.php' ) as $mbawoo_table_file ) {
	try {
		$mbawoo_class = 'MarketBasketAnalysis\\WooCommerce\\Database\\' . basename( $mbawoo_table_file, '.php' );
		require_once $mbawoo_table_file;

		if ( ! class_exists( $mbawoo_class ) || ! method_exists( $mbawoo_class, 'create_table_sql' ) ) {
			continue;
		}

		$mbawoo_create_sql = $mbawoo_class::create_table_sql( $mbawoo_prefix, $mbawoo_charset );

		if ( 1 === preg_match( '/CREATE TABLE\s+([^\s(]+)\s*\(/', $mbawoo_create_sql, $mbawoo_matches ) ) {
			$mbawoo_reports_tables[] = $mbawoo_matches[1];
		}
	} catch ( Throwable $mbawoo_table_error ) {
		// A single non-conforming *Table class must not block every
		// other table (bare or derived) from being dropped.
		unset( $mbawoo_table_error );
	}
}

$mbawoo_tables = array_unique( array_merge( $mbawoo_bare_tables, $mbawoo_reports_tables ) );

foreach ( $mbawoo_tables as $mbawoo_table ) {
	// DROP TABLE with %i identifier (WP 6.2+) — $mbawoo_table is derived
	// from $wpdb->prefix and a literal name, but using prepare() is
	// the convention reviewers expect.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $mbawoo_table ) );
}

// Remove every plugin option and transient in one query each. Faster
// than N delete_option() calls on sites with deep options cache layers.
// Options are `mbawoo_*`; transients live under `_transient_mbawoo_*`
// and `_transient_timeout_mbawoo_*`.
foreach ( array( 'mbawoo_', '_transient_mbawoo_', '_transient_timeout_mbawoo_' ) as $mbawoo_option_prefix ) {
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( $mbawoo_option_prefix ) . '%'
		)
	);
}

// Remove the plugin's post, coupon, order, and user meta. Orders on
// legacy post storage keep their meta in postmeta, which
// delete_post_meta_by_key() covers; HPOS orders keep it in
// wc_orders_meta, handled below when that table exists.
foreach ( array( 'mbawoo_marketing_blurb', '_mbawoo_bundle_proposal_id', '_mbawoo_fbt_session' ) as $mbawoo_meta_key ) {
	delete_post_meta_by_key( $mbawoo_meta_key );
}
delete_metadata( 'user', 0, 'mbawoo_onboarding_dismissed', '', true );

$mbawoo_orders_meta = $wpdb->prefix . 'wc_orders_meta';
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $mbawoo_orders_meta ) ) ) === $mbawoo_orders_meta ) {
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $mbawoo_orders_meta, '_mbawoo_fbt_session' ) );
}

// Clear every cron hook the plugin schedules. wp_unschedule_hook()
// removes all events for a hook regardless of their arguments, which
// matters for mbawoo_run_job_async (scheduled with a job id).
$mbawoo_cron_hooks = array(
	'mbawoo_cron_hourly',
	'mbawoo_run_job_async',
	'mbawoo_post_install_email_t1',
	'mbawoo_post_install_email_t3',
	'mbawoo_post_install_email_t7',
	'mbawoo_reports_agent_tick',
	'mbawoo_reports_enrichment_scan_tick',
	'mbawoo_notion_sync_tick',
	'mbawoo_weekly_plan_email_tick',
);
foreach ( $mbawoo_cron_hooks as $mbawoo_cron_hook ) {
	wp_unschedule_hook( $mbawoo_cron_hook );
}
