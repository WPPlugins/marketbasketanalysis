<?php
/**
 * Per-site A/B experiment plumbing for the rationale feature.
 *
 * Ported from packages/shopify/app/services/rationale/experiment.server.ts
 * (#12 Phase 2B, multi-platform parity).
 *
 * Two responsibilities:
 *   - assign_arm(session_id): deterministic djb2 hash, 50/50.
 *   - get_experiment() / is_experiment_enabled():
 *     reads from the rationale_experiment table; WC is single-site so
 *     the singleton row (id=1) is the natural shape.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Rationale;

defined( 'ABSPATH' ) || exit;

final class Experiment {

	public const ARM_TREATMENT = 'treatment';
	public const ARM_CONTROL   = 'control';

	public function __construct(
		private readonly \wpdb $wpdb
	) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_rationale_experiment';
	}

	/**
	 * Deterministic 50/50 arm assignment keyed by session_id. Same
	 * session always gets the same arm -- the impression endpoint and
	 * the conversion join both compute it the same way.
	 *
	 * @return string ARM_TREATMENT | ARM_CONTROL
	 */
	public static function assign_arm( string $session_id ): string {
		$key  = 'wc::' . $session_id;
		$hash = 5381;
		$len  = strlen( $key );
		for ( $i = 0; $i < $len; $i++ ) {
			$hash = ( ( ( $hash << 5 ) + $hash + ord( $key[ $i ] ) ) ) & 0xFFFFFFFF;
		}
		return ( ( $hash & 1 ) === 0 ) ? self::ARM_TREATMENT : self::ARM_CONTROL;
	}

	/**
	 * Read the singleton experiment row. Returns null on missing row
	 * or DB error (rationale render must not be blocked by a misread).
	 *
	 * @return array{
	 *   enabled: bool,
	 *   started_at: string,
	 *   treatment_arm: string,
	 *   control_arm: string
	 * }|null
	 */
	public function get_experiment(): ?array {
		$row = $this->wpdb->get_row(
			"SELECT enabled, started_at, treatment_arm, control_arm
			 FROM {$this->table()}
			 LIMIT 1",
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'enabled'       => (bool) (int) ( $row['enabled'] ?? 0 ),
			'started_at'    => (string) ( $row['started_at'] ?? '' ),
			'treatment_arm' => (string) ( $row['treatment_arm'] ?? 'rationale' ),
			'control_arm'   => (string) ( $row['control_arm'] ?? 'baseline' ),
		);
	}

	public function is_experiment_enabled(): bool {
		$row = $this->get_experiment();
		return null !== $row && true === $row['enabled'];
	}
}
