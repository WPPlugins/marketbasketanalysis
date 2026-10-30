<?php
/**
 * Registry of chat tools the orchestrator can dispatch.
 *
 * Tools register themselves at construction. The orchestrator iterates
 * the registry to build the LLM tool catalog and to route tool calls
 * by name.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Chat\Tools;

defined( 'ABSPATH' ) || exit;

final class ToolRegistry {

	/** @var array<string, ChatToolInterface> */
	private array $tools = array();

	public function __construct( \wpdb $wpdb ) {
		$defaults = array(
			new TopOpportunitiesTool( $wpdb ),
			new WeeklyPlanSummaryTool( $wpdb ),
			new ForecastHeadroomTool( $wpdb ),
		);
		/**
		 * Filter the registered chat tools.
		 *
		 * @param ChatToolInterface[] $defaults
		 */
		$tools = function_exists( 'apply_filters' )
			? apply_filters( 'mbawoo_chat_tools', $defaults )
			: $defaults;
		foreach ( $tools as $t ) {
			if ( $t instanceof ChatToolInterface ) {
				$this->tools[ $t->name() ] = $t;
			}
		}
	}

	public function get( string $name ): ?ChatToolInterface {
		return $this->tools[ $name ] ?? null;
	}

	/**
	 * @return ChatToolInterface[]
	 */
	public function all(): array {
		return array_values( $this->tools );
	}

	/**
	 * JSON-schema advertisement of the tool catalog (the prompt-side
	 * payload the orchestrator hands to the LLM each turn).
	 *
	 * @return array<int, array{name:string, description:string, input_schema:array<string,mixed>}>
	 */
	public function catalog(): array {
		$out = array();
		foreach ( $this->tools as $t ) {
			$out[] = array(
				'name'         => $t->name(),
				'description'  => $t->description(),
				'input_schema' => $t->input_schema(),
			);
		}
		return $out;
	}

	/**
	 * Dispatch a tool call by name.
	 *
	 * @param array<string,mixed> $input
	 * @return array{ok:bool, result?:mixed, error?:string}
	 */
	public function dispatch( string $name, array $input ): array {
		$tool = $this->get( $name );
		if ( $tool === null ) {
			return array(
				'ok'    => false,
				'error' => 'Unknown tool: ' . $name,
			);
		}
		try {
			return $tool->execute( $input );
		} catch ( \Throwable $e ) {
			return array(
				'ok'    => false,
				'error' => 'Tool execution failed: ' . $e->getMessage(),
			);
		}
	}
}
