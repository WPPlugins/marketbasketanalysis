<?php
/**
 * Contract for typed weekly-plan action executors (#13 Phase 2B,
 * wave 2 parity).
 *
 * Mirrors the Magento `ActionExecutorInterface` so the typed-action
 * plumbing has identical semantics across platforms. Each concrete
 * executor handles exactly one action_type from
 * {@see \MarketBasketAnalysis\WooCommerce\Service\Assistant\PromptBuilder::VALID_ACTION_TYPES}.
 * The dispatcher routes a single action row to the matching executor
 * based on actionType().
 *
 * Why an interface instead of a switch in the dispatcher: the executor
 * list is open-ended (B2B, pricing, subscription, multi-store...) and
 * we want each executor to remain unit-testable in isolation. The
 * dispatcher just iterates the registered executors looking for a
 * match.
 *
 * Side-effect contract: executors return a deeplink + summary; the WC
 * admin UI surfaces the deeplink and the merchant confirms in the
 * appropriate dashboard. Executors must NOT mutate WooCommerce-owned
 * resources (price, inventory, orders) without an operator confirm
 * step elsewhere in the UI.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

interface ActionExecutorInterface {

	/**
	 * Action type identifier the executor handles. Must match one of
	 * {@see \MarketBasketAnalysis\WooCommerce\Service\Assistant\PromptBuilder::VALID_ACTION_TYPES}
	 * exactly.
	 */
	public function action_type(): string;

	/**
	 * Execute the typed action.
	 *
	 * @param array<string,mixed> $params Decoded action `payload` from
	 *                                    the parsed plan row.
	 * @return array{ok:bool, summary:string, url?:string, detail?:array<string,mixed>, error?:string}
	 */
	public function execute( array $params ): array;
}
