<?php
/**
 * WP-CLI commands. Registered under the `mbawoo` namespace:
 *
 *   wp mbawoo run-job [--engine=<engine>] [--days=<n>]
 *   wp mbawoo purge-old-jobs
 *   wp mbawoo api-key create <label> [--scope=<scope>]
 *   wp mbawoo api-key list
 *   wp mbawoo api-key grant-scope <key_id> <scope>
 *   wp mbawoo api-key revoke-scope <key_id> <scope>
 *   wp mbawoo api-key revoke <key_id>
 *
 * Each command's docblock is parsed by WP-CLI for --help output;
 * keep them well-formatted (the parser is strict about indentation).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Cli;

use MarketBasketAnalysis\WooCommerce\Mining\EngineFactory;
use MarketBasketAnalysis\WooCommerce\Mining\JobRunner;
use MarketBasketAnalysis\WooCommerce\Mining\OrderExtractor;
use MarketBasketAnalysis\WooCommerce\Repository\ApiKeyRepository;
use MarketBasketAnalysis\WooCommerce\Repository\JobRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;
use MarketBasketAnalysis\WooCommerce\Repository\RuleRepository;
use MarketBasketAnalysis\WooCommerce\Repository\SubstitutionRepository;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

final class Commands {

	/**
	 * Run a mining job against the current store's order history.
	 *
	 * ## OPTIONS
	 *
	 * [--engine=<engine>]
	 * : Which engine to use. fp_growth supports 2-, 3-, and 4-item
	 * rules; sql_pairs is 2-item only but fastest at scale;
	 * seasonal_cohort weights co-occurrence by ordering season;
	 * return_aware discounts pairs by their return rate; hui ranks
	 * itemsets by total revenue contribution instead of co-occurrence
	 * count.
	 * ---
	 * default: fp_growth
	 * options:
	 *   - fp_growth
	 *   - sql_pairs
	 *   - seasonal_cohort
	 *   - return_aware
	 *   - hui
	 *   - ai_catalog
	 * ---
	 *
	 * [--days=<n>]
	 * : Window of order history to analyze, in days.
	 * ---
	 * default: 90
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp mbawoo run-job
	 *     wp mbawoo run-job --engine=sql_pairs --days=30
	 *
	 * @param array<int, string>           $args
	 * @param array<string, string|int>    $assoc_args
	 *
	 * @subcommand run-job
	 */
	public function run_job( array $args, array $assoc_args ): void {
		global $wpdb;

		$engine = (string) ( $assoc_args['engine'] ?? 'fp_growth' );
		// EngineFactory::supported() is the whitelist here;
		// JobRunner::resolve_engine makes the final call at execution
		// time. Keeping the CLI check at "supported" keeps this surface
		// symmetric with the admin engine dropdown.
		if ( ! in_array( $engine, EngineFactory::supported(), true ) ) {
			\WP_CLI::error( sprintf( 'Engine "%s" is not supported in this build.', $engine ) );
		}
		$days = max( 1, (int) ( $assoc_args['days'] ?? 90 ) );

		$jobs           = new JobRepository( $wpdb );
		$rules          = new RuleRepository( $wpdb );
		$opportunities  = new OpportunityRepository( $wpdb );
		$substitutions  = new SubstitutionRepository( $wpdb );
		$extractor      = new OrderExtractor( $wpdb );
		$engine_factory = new EngineFactory( $wpdb );
		$runner         = new JobRunner( $wpdb, $jobs, $rules, $opportunities, $substitutions, $extractor, $engine_factory );

		$job_id = $jobs->create(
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

		if ( $job_id === 0 ) {
			\WP_CLI::error( 'Failed to create mining job.' );
		}

		\WP_CLI::log( sprintf( 'Mining job #%d created. Running engine=%s window=%dd…', $job_id, $engine, $days ) );

		$result = $runner->run( $job_id );

		if ( $result['status'] === 'failed' ) {
			\WP_CLI::error(
				sprintf(
					'Job #%d failed after %dms: %s',
					$result['job_id'],
					$result['runtime_ms'],
					$result['error'] ?? 'unknown error'
				)
			);
		}

		\WP_CLI::success(
			sprintf(
				'Job #%d %s — %d rules from %d transactions in %dms.',
				$result['job_id'],
				$result['status'],
				$result['rules_emitted'],
				$result['transactions'],
				$result['runtime_ms']
			)
		);
	}

	/**
	 * Purge jobs older than the retention window.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mbawoo purge-old-jobs
	 *
	 * @subcommand purge-old-jobs
	 */
	public function purge_old_jobs(): void {
		\WP_CLI::log( 'Retention purge not yet shipped. v0.3.' );
	}

	/**
	 * Manage REST API keys (bearer credentials for the agent / MCP
	 * surface) and their scopes.
	 *
	 * Privileged customer-PII routes (customers/.../reorder-predictions)
	 * require the `customer_data` scope. Keys are created WITHOUT it by
	 * default — grant it explicitly only to integrations that genuinely
	 * need to read customer purchase history.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : The operation to perform.
	 * ---
	 * options:
	 *   - create
	 *   - list
	 *   - grant-scope
	 *   - revoke-scope
	 *   - revoke
	 * ---
	 *
	 * [<arg1>]
	 * : create: the key label. grant-scope/revoke-scope/revoke: the key id.
	 *
	 * [<arg2>]
	 * : grant-scope/revoke-scope: the scope slug (e.g. customer_data).
	 *
	 * [--scope=<scope>]
	 * : create only. Scope to grant at creation (e.g. customer_data).
	 * Repeatable via comma-separated values. Omit to mint an unscoped key.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mbawoo api-key create "Recharge integration" --scope=customer_data
	 *     wp mbawoo api-key list
	 *     wp mbawoo api-key grant-scope 7 customer_data
	 *     wp mbawoo api-key revoke-scope 7 customer_data
	 *     wp mbawoo api-key revoke 7
	 *
	 * @param array<int, string>        $args
	 * @param array<string, string|int> $assoc_args
	 *
	 * @subcommand api-key
	 */
	public function api_key( array $args, array $assoc_args ): void {
		global $wpdb;
		$repo   = new ApiKeyRepository( $wpdb );
		$action = (string) ( $args[0] ?? '' );

		switch ( $action ) {
			case 'create':
				$label = (string) ( $args[1] ?? '' );
				if ( $label === '' ) {
					\WP_CLI::error( 'A label is required: wp mbawoo api-key create "<label>"' );
				}
				$scopes = self::parse_scope_arg( (string) ( $assoc_args['scope'] ?? '' ) );
				$minted = $repo->mint( $label, $scopes );
				if ( $minted === null ) {
					\WP_CLI::error( 'Failed to mint API key.' );
				}
				\WP_CLI::success( sprintf( 'Created API key #%d (%s).', $minted['key_id'], $label ) );
				\WP_CLI::log( 'Scopes: ' . ( $minted['scopes'] !== '' ? $minted['scopes'] : '(none)' ) );
				\WP_CLI::log( '' );
				\WP_CLI::log( 'Plaintext key (shown once — store it now):' );
				\WP_CLI::log( '  ' . $minted['plaintext'] );
				break;

			case 'list':
				$rows = $repo->list_all();
				if ( $rows === array() ) {
					\WP_CLI::log( 'No API keys.' );
					break;
				}
				$display = array_map(
					static fn( array $r ): array => array(
						'id'      => $r['key_id'],
						'label'   => $r['label'],
						'prefix'  => $r['key_prefix'],
						'scopes'  => $r['scopes'] !== '' ? $r['scopes'] : '(none)',
						'last'    => $r['last_used_at'] ?? '-',
						'revoked' => $r['revoked_at'] ?? '-',
					),
					$rows
				);
				\WP_CLI\Utils\format_items( 'table', $display, array( 'id', 'label', 'prefix', 'scopes', 'last', 'revoked' ) );
				break;

			case 'grant-scope':
				$key_id = (int) ( $args[1] ?? 0 );
				$scope  = (string) ( $args[2] ?? '' );
				if ( ! ApiKeyRepository::is_valid_scope( $scope ) ) {
					\WP_CLI::error( sprintf( 'Unknown scope "%s". Allowed: %s', $scope, implode( ', ', ApiKeyRepository::ALLOWED_SCOPES ) ) );
				}
				$next = $repo->grant_scope( $key_id, $scope );
				if ( $next === null ) {
					\WP_CLI::error( sprintf( 'No active key #%d (or invalid scope).', $key_id ) );
				}
				\WP_CLI::success( sprintf( 'Granted "%s" to key #%d. Scopes now: %s', $scope, $key_id, $next !== '' ? $next : '(none)' ) );
				break;

			case 'revoke-scope':
				$key_id = (int) ( $args[1] ?? 0 );
				$scope  = (string) ( $args[2] ?? '' );
				$next   = $repo->revoke_scope( $key_id, $scope );
				if ( $next === null ) {
					\WP_CLI::error( sprintf( 'No active key #%d.', $key_id ) );
				}
				\WP_CLI::success( sprintf( 'Revoked "%s" from key #%d. Scopes now: %s', $scope, $key_id, $next !== '' ? $next : '(none)' ) );
				break;

			case 'revoke':
				$key_id = (int) ( $args[1] ?? 0 );
				if ( $repo->revoke_by_id( $key_id ) ) {
					\WP_CLI::success( sprintf( 'Revoked key #%d.', $key_id ) );
				} else {
					\WP_CLI::error( sprintf( 'No active key #%d to revoke.', $key_id ) );
				}
				break;

			default:
				\WP_CLI::error( 'Unknown action. Use: create | list | grant-scope | revoke-scope | revoke' );
		}
	}

	/**
	 * Split a `--scope=a,b` CLI value into a clean list.
	 *
	 * @return string[]
	 */
	private static function parse_scope_arg( string $raw ): array {
		if ( trim( $raw ) === '' ) {
			return array();
		}
		return array_values(
			array_filter(
				array_map( 'trim', explode( ',', $raw ) ),
				static fn( string $s ): bool => $s !== ''
			)
		);
	}
}
