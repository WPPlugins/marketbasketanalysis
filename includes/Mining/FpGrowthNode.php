<?php
/**
 * FP-tree node — internal helper for FpGrowthEngine.
 *
 * Each node tracks an item id, a count, a parent pointer, child
 * pointers indexed by item id, and a "next" pointer that links it
 * into the header table's linked list (FP-Growth's classic data
 * structure for fast pattern-base extraction).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

final class FpGrowthNode {

	/**
	 * @var array<int, FpGrowthNode>
	 */
	private array $children = array();

	private int $count = 0;

	private ?FpGrowthNode $next = null;

	public function __construct(
		private readonly ?int $item_id,
		private readonly ?FpGrowthNode $parent
	) {}

	public function get_item_id(): ?int {
		return $this->item_id;
	}

	public function get_parent(): ?FpGrowthNode {
		return $this->parent;
	}

	public function get_count(): int {
		return $this->count;
	}

	public function increment_count( int $count ): void {
		$this->count += $count;
	}

	public function get_child( int $item_id ): ?FpGrowthNode {
		return $this->children[ $item_id ] ?? null;
	}

	public function set_child( int $item_id, FpGrowthNode $child ): void {
		$this->children[ $item_id ] = $child;
	}

	public function set_next( FpGrowthNode $next ): void {
		$this->next = $next;
	}

	public function get_next(): ?FpGrowthNode {
		return $this->next;
	}
}
