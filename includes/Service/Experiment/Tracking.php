<?php
/**
 * Impression tracking for the wired fbt_recs experiment surface, WC
 * port.
 *
 * record_impression() is called by the storefront beacon
 * (Rest\ExperimentImpressionController) on every split exposure of the
 * FBT widget. Deduped per (experiment, session, trigger) within 24h so
 * a PDP refresh or back-button replay does not inflate the arm's
 * impression count. Errors are swallowed by the caller: a tracking
 * failure must never break a storefront render.
 *
 * Mirrors recordFbtImpression in
 * packages/shopify/app/services/experiments/tracking.server.ts. The
 * order-to-impression conversion join lives in
 * Service\Experiment\Conversion (the woocommerce_thankyou owner).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Experiment;

defined( 'ABSPATH' ) || exit;

final class Tracking {

	private const DEDUP_WINDOW_SECONDS = 86400;

	public function __construct(
		private readonly \wpdb $wpdb
	) {}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_reports_recommendation_impression';
	}

	/**
	 * Record one FBT-widget impression for an experiment arm. Returns
	 * true if a row was written, false if the dedup window suppressed it
	 * or the write failed.
	 *
	 * @param array{
	 *   experiment_id?: int, store_id?: int, session_id?: string,
	 *   trigger_product_id?: int, arm_id?: string,
	 *   recommended_product_ids?: array<int, int|string>
	 * } $args All keys optional; the method validates the required ones
	 *         at runtime since the array is built by external callers.
	 */
	public function record_impression( array $args ): bool {
		$experiment_id      = (int) ( $args['experiment_id'] ?? 0 );
		$store_id           = (int) ( $args['store_id'] ?? 0 );
		$session_id         = trim( (string) ( $args['session_id'] ?? '' ) );
		$trigger_product_id = (int) ( $args['trigger_product_id'] ?? 0 );
		$arm_id             = (string) ( $args['arm_id'] ?? '' );

		if ( $experiment_id <= 0 || '' === $session_id || $trigger_product_id <= 0 ) {
			return false;
		}
		if ( Experiment::ARM_TREATMENT !== $arm_id && Experiment::ARM_CONTROL !== $arm_id ) {
			return false;
		}

		$table = $this->table();
		$since = gmdate( 'Y-m-d H:i:s', time() - self::DEDUP_WINDOW_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT impression_id FROM {$table}
				 WHERE experiment_id = %d AND session_id = %s
				   AND trigger_product_id = %d AND impressed_at >= %s
				 LIMIT 1",
				$experiment_id,
				$session_id,
				$trigger_product_id,
				$since
			)
		);
		if ( null !== $existing ) {
			return false;
		}

		$recommended = array();
		foreach ( (array) ( $args['recommended_product_ids'] ?? array() ) as $rec_id ) {
			$rec_id = (int) $rec_id;
			if ( $rec_id > 0 ) {
				$recommended[] = $rec_id;
			}
		}

		$ok = $this->wpdb->insert(
			$table,
			array(
				'store_id'                => $store_id,
				'experiment_id'           => $experiment_id,
				'session_id'              => $session_id,
				'trigger_product_id'      => $trigger_product_id,
				'arm_id'                  => $arm_id,
				'recommended_product_ids' => wp_json_encode( $recommended ),
				'impressed_at'            => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%s', '%d', '%s', '%s', '%s' )
		);
		return false !== $ok;
	}
}
