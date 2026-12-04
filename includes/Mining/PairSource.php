<?php
/**
 * Where a stored pair comes from: the store's orders, or an AI suggestion.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

defined( 'ABSPATH' ) || exit;

/**
 * Every row of wp_mbawoo_rules carries a `source`:
 *
 *   orders  mined from the store's own orders. Its support, confidence and
 *           lift are measured, and "Bought together N times" is a real count.
 *   ai      suggested by AI from catalog text (name, category, price). It
 *           has no order evidence, so its support and lift are 0 and it
 *           never shows an order count or a profit per month figure. Its
 *           `confidence` is the model's own confidence in the suggestion,
 *           and `ai_reason` holds the one sentence that explains it.
 *
 * A row stored before the column existed reads as `orders`; the upgrade
 * marks the rows of AI catalog runs as `ai` (Setup\Activator).
 *
 * Order-based rows may also carry the AI sense check: `ai_verdict` is
 * VERDICT_MAKES_SENSE or VERDICT_CHECK, with the reason in `ai_reason`.
 *
 * Pure: no WordPress or WooCommerce calls.
 */
final class PairSource {

	public const ORDERS = 'orders';
	public const AI     = 'ai';

	public const VERDICT_MAKES_SENSE = 'makes_sense';
	public const VERDICT_CHECK       = 'check';

	/**
	 * True when a rule or opportunity row is an AI suggestion.
	 *
	 * @param array<string, mixed> $row A row carrying `source`.
	 */
	public static function is_ai( array $row ): bool {
		return self::AI === (string) ( $row['source'] ?? self::ORDERS );
	}

	/** A stored or wire verdict, or '' when it is neither known value. */
	public static function normalise_verdict( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return in_array( $raw, array( self::VERDICT_MAKES_SENSE, self::VERDICT_CHECK ), true ) ? $raw : '';
	}
}
