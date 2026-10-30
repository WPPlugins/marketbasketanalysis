<?php
/**
 * Contract for chat tools the orchestrator can call.
 *
 * Each tool is a single-shot read against the shop's data (top
 * opportunities, recent rules, forecast headroom, etc.). The
 * orchestrator advertises the available tool names + JSON schemas
 * to the LLM, then dispatches name -> ChatToolInterface::execute().
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Chat\Tools;

defined( 'ABSPATH' ) || exit;

interface ChatToolInterface {

	/** Tool name as advertised to the LLM (snake_case). */
	public function name(): string;

	/** Human-readable description for the LLM. */
	public function description(): string;

	/**
	 * JSON-schema-shaped input declaration. Mirrors Anthropic's
	 * tool input_schema (object type + properties + required).
	 *
	 * @return array<string,mixed>
	 */
	public function input_schema(): array;

	/**
	 * Run the tool against the given input map.
	 *
	 * @param array<string,mixed> $input
	 * @return array{ok:bool, result?:mixed, error?:string}
	 */
	public function execute( array $input ): array;
}
