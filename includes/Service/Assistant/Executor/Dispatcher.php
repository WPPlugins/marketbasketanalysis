<?php
/**
 * Typed-action dispatcher.
 *
 * The admin "Execute" button on a weekly-plan action card POSTs to a
 * REST endpoint that calls {@see Dispatcher::dispatch()} with the
 * parsed action shape. We look up the right executor by action type
 * and forward the payload to it.
 *
 * Why a registry instead of a switch statement: the executor list is
 * platform-extensible (plugins can register their own arms by filtering
 * `mbawoo_assistant_executors`) and unit-testable in isolation. Each
 * executor stays a single-responsibility class.
 *
 * Persistence: dispatching an action writes a
 * `wp_mbawoo_reports_weekly_plan_action_execution` row with the executor result
 * + the payload (json), so the attribution worker can later credit
 * line-item revenue to this execution within the 14-day window. The
 * dispatcher itself doesn't touch attribution; the persistence row is
 * the handoff.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class Dispatcher {

	/** @var array<string, ActionExecutorInterface> */
	private array $executors = array();

	public function __construct( private readonly \wpdb $wpdb ) {
		$this->register_defaults();
	}

	/**
	 * Register the default executor set. Filterable so a host site can
	 * extend the registry without forking this class.
	 */
	private function register_defaults(): void {
		$defaults = array(
			new PushBundleExecutor(),
			new PauseOpportunityExecutor( $this->wpdb ),
			new EmailSegmentExecutor(),
			new AdjustInventoryThresholdExecutor( $this->wpdb ),
			new ProposeVolumeTierExecutor(),
			new RenewContractExecutor(),
			new WinBackDormantAccountExecutor(),
			new ProposePaymentTermExtensionExecutor(),
			new AdjustPriceExecutor(),
			new RunPriceTestExecutor(),
			new MatchCompetitorPriceExecutor(),
			new EnrichProductsExecutor(),
			new ArchiveDeadSkuExecutor(),
			new MergeDuplicateExecutor(),
			new SetInventoryThresholdExecutor( $this->wpdb ),
			new WinBackSubscriberExecutor(),
			new UpgradeSubscriptionExecutor(),
			new SuggestSubscriptionBundleExecutor(),
			new CrossStoreBundleExecutor(),
		);

		/**
		 * Filter the list of registered weekly-plan executors.
		 *
		 * @param ActionExecutorInterface[] $defaults
		 */
		$executors = function_exists( 'apply_filters' )
			? apply_filters( 'mbawoo_assistant_executors', $defaults )
			: $defaults;

		foreach ( $executors as $e ) {
			if ( $e instanceof ActionExecutorInterface ) {
				$this->executors[ $e->action_type() ] = $e;
			}
		}
	}

	/**
	 * @return string[] Sorted list of registered action types.
	 */
	public function registered_types(): array {
		$keys = array_keys( $this->executors );
		sort( $keys );
		return $keys;
	}

	public function get( string $action_type ): ?ActionExecutorInterface {
		return $this->executors[ $action_type ] ?? null;
	}

	/**
	 * Dispatch a parsed action. Caller is responsible for parsing the
	 * structured-action JSON (type/headline/rationale/payload) before
	 * passing it in.
	 *
	 * @param array{type:string, payload?:array<string,mixed>, headline?:string} $action
	 * @return array{ok:bool, summary:string, url?:string, detail?:array<string,mixed>, error?:string, execution_id?:int}
	 */
	public function dispatch( array $action ): array {
		$type = $action['type'] ?? '';
		if ( ! is_string( $type ) || $type === '' ) {
			return array(
				'ok'      => false,
				'summary' => 'Missing action.type',
				'error'   => 'Missing action.type',
			);
		}
		$executor = $this->get( $type );
		if ( $executor === null ) {
			return array(
				'ok'      => false,
				'summary' => 'No executor registered for action type ' . $type,
				'error'   => 'no_executor:' . $type,
			);
		}

		$payload = isset( $action['payload'] ) && is_array( $action['payload'] )
			? $action['payload']
			: array();

		$result = $executor->execute( $payload );

		// Best-effort audit row. A failure to write the audit row must
		// NOT fail the executor result — the merchant-visible outcome is
		// what matters; the audit is for the "last week's performance"
		// panel and the attribution worker.
		$execution_id = $this->persist_execution( $type, $action, $result );
		if ( $execution_id !== null ) {
			$result['execution_id'] = $execution_id;
		}

		return $result;
	}

	/**
	 * Write a wp_mbawoo_reports_weekly_plan_action_execution audit row. Returns
	 * the inserted id or null on failure.
	 *
	 * @param array<string,mixed> $action
	 * @param array<string,mixed> $result
	 */
	private function persist_execution( string $type, array $action, array $result ): ?int {
		$table = $this->wpdb->prefix . 'mbawoo_reports_weekly_plan_action_execution';
		$ok    = (bool) ( $result['ok'] ?? false );

		$notes = wp_json_encode(
			array(
				'headline' => isset( $action['headline'] ) && is_string( $action['headline'] ) ? $action['headline'] : null,
				'payload'  => $action['payload'] ?? array(),
				'detail'   => $result['detail'] ?? null,
				'url'      => $result['url'] ?? null,
			)
		);

		$inserted = $this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT INTO {$table}
					(action_type, outcome_status, executed_at, executed_by, notes, revenue_delta_14d)
				 VALUES (%s, %s, %s, %s, %s, NULL)",
				$type,
				$ok ? 'pending' : 'failed',
				gmdate( 'Y-m-d H:i:s' ),
				function_exists( 'get_current_user_id' ) ? (string) get_current_user_id() : '0',
				is_string( $notes ) ? $notes : '{}'
			)
		);

		if ( $inserted === false || $inserted === 0 ) {
			return null;
		}
		$insert_id = (int) $this->wpdb->insert_id;
		return $insert_id > 0 ? $insert_id : null;
	}
}
