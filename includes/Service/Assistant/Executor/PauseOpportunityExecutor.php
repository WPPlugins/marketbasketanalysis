<?php
/**
 * pause_opportunity executor.
 *
 * Flips the opportunity's status to "do_not_push" via a direct UPDATE
 * on wp_mbawoo_opportunities. Idempotent: re-pausing an already-paused
 * opportunity returns ok with a noop summary.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant\Executor;

defined( 'ABSPATH' ) || exit;

final class PauseOpportunityExecutor extends AbstractDeeplinkExecutor {

	public function __construct( private readonly \wpdb $wpdb ) {}

	public function action_type(): string {
		return 'pause_opportunity';
	}

	public function execute( array $params ): array {
		$missing = $this->missing_required( $params, array( 'opportunityId', 'reason' ) );
		if ( $missing !== null ) {
			return $this->fail( $missing );
		}

		$opportunity_id = (int) $params['opportunityId'];
		$reason         = (string) $params['reason'];
		if ( $opportunity_id <= 0 ) {
			return $this->fail( 'action_params.opportunityId must be a positive integer.' );
		}

		$table   = $this->wpdb->prefix . 'mbawoo_opportunities';
		$updated = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$table} SET status = %s WHERE opportunity_id = %d",
				'do_not_push',
				$opportunity_id
			)
		);

		if ( $updated === false ) {
			return $this->fail( 'DB error while pausing opportunity: ' . (string) $this->wpdb->last_error );
		}
		if ( $updated === 0 ) {
			// No-op if status already matches OR row doesn't exist; we
			// can't differentiate cheaply here. Treat as success since
			// the desired end state is reached either way.
			return array(
				'ok'      => true,
				'summary' => sprintf( 'Opportunity %d already paused or absent.', $opportunity_id ),
				'url'     => $this->admin_link( 'mbawoo-opportunities' ),
				'detail'  => array(
					'opportunityId'     => $opportunity_id,
					'reason'            => $reason,
					'newOperatorStatus' => 'do_not_push',
					'noop'              => true,
				),
			);
		}

		return array(
			'ok'      => true,
			'summary' => sprintf( 'Paused opportunity %d (%s).', $opportunity_id, $reason ),
			'url'     => $this->admin_link( 'mbawoo-opportunities' ),
			'detail'  => array(
				'opportunityId'     => $opportunity_id,
				'reason'            => $reason,
				'newOperatorStatus' => 'do_not_push',
			),
		);
	}
}
