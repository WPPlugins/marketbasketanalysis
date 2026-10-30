<?php
/**
 * Autonomous merchandising agent — planner loop.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Agent;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Repository\AgentApprovalRepository;
use MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlan;

/**
 * Ported from packages/shopify/app/services/assistant/ (the agent
 * orchestrator that runs the weekly-plan generator on a schedule and
 * queues drafts for merchant approval).
 *
 * Lifecycle of a tick:
 *   1. Read the configured autonomy level (manual|assisted|autonomous).
 *      "manual" short-circuits — the cron tick is a no-op, the merchant
 *      runs the planner from the admin UI by hand.
 *   2. Ask WeeklyPlan::get_or_generate(force_refresh=true) for a fresh
 *      plan. Falls back to the hardcoded plan if the LLM is unreachable;
 *      the loop still drains the fallback so the queue surfaces
 *      something rather than going silent.
 *   3. For every action in the plan, enqueue an AgentApproval row
 *      (idempotent via plan_id + action_index — a second tick that
 *      sees the same plan_id is a no-op).
 *   4. When autonomy_level === 'autonomous', immediately self-approve
 *      every row we just enqueued. Otherwise the merchant approves
 *      from the queue page.
 *   5. Expire queued rows older than the configured retention window
 *      so the queue can't grow without bound.
 *
 * Returns a structured result the cron handler can log:
 *   {
 *     plan_id, queued, auto_approved, skipped_existing, expired,
 *     is_fallback, autonomy_level
 *   }
 */
final class AutonomousAgent {

	/** Option prefix (per spec). */
	public const OPT_ENABLED        = 'mbawoo_reports_agent_enabled';
	public const OPT_AUTONOMY_LEVEL = 'mbawoo_reports_agent_autonomy_level';
	public const OPT_FREQUENCY      = 'mbawoo_reports_agent_frequency';
	public const OPT_RETENTION_DAYS = 'mbawoo_reports_agent_retention_days';

	public const LEVEL_MANUAL     = 'manual';
	public const LEVEL_ASSISTED   = 'assisted';
	public const LEVEL_AUTONOMOUS = 'autonomous';

	public const FREQ_HOURLY      = 'hourly';
	public const FREQ_TWICE_DAILY = 'twicedaily';
	public const FREQ_DAILY       = 'daily';
	public const FREQ_WEEKLY      = 'weekly';

	/** Either the production WeeklyPlan service or a test-shim callable. */
	private $plan_source;

	private AgentApprovalRepository $repo;

	/**
	 * @param WeeklyPlan|callable $plan_source Production: a WeeklyPlan instance
	 *                                         whose get_or_generate() returns
	 *                                         the plan envelope. Tests inject a
	 *                                         callable that returns the same
	 *                                         shape.
	 */
	public function __construct( $plan_source, AgentApprovalRepository $repo ) {
		if ( ! ( $plan_source instanceof WeeklyPlan ) && ! is_callable( $plan_source ) ) {
			throw new \InvalidArgumentException( 'plan_source must be WeeklyPlan or callable' );
		}
		$this->plan_source = $plan_source;
		$this->repo        = $repo;
	}

	/**
	 * Is the agent enabled? Wraps the option so tests don't need to
	 * recreate the option store.
	 */
	public static function is_enabled(): bool {
		return (string) get_option( self::OPT_ENABLED, 'no' ) === 'yes';
	}

	public static function autonomy_level(): string {
		$level = (string) get_option( self::OPT_AUTONOMY_LEVEL, self::LEVEL_ASSISTED );
		if ( ! in_array( $level, array( self::LEVEL_MANUAL, self::LEVEL_ASSISTED, self::LEVEL_AUTONOMOUS ), true ) ) {
			return self::LEVEL_ASSISTED;
		}
		return $level;
	}

	public static function frequency(): string {
		$freq    = (string) get_option( self::OPT_FREQUENCY, self::FREQ_DAILY );
		$allowed = array( self::FREQ_HOURLY, self::FREQ_TWICE_DAILY, self::FREQ_DAILY, self::FREQ_WEEKLY );
		return in_array( $freq, $allowed, true ) ? $freq : self::FREQ_DAILY;
	}

	public static function retention_seconds(): int {
		$days = (int) get_option( self::OPT_RETENTION_DAYS, 14 );
		if ( $days < 1 ) {
			$days = 14;
		}
		return $days * 86400;
	}

	/**
	 * Run one planner pass. Pure side-effects through the repository
	 * + WeeklyPlan service; no echo / no admin notices. The cron
	 * dispatcher fires this and logs the returned summary.
	 *
	 * @return array<string,mixed>
	 */
	public function tick( ?int $now_ts = null ): array {
		$now_ts = $now_ts ?? time();
		$level  = self::autonomy_level();

		if ( ! self::is_enabled() ) {
			return array(
				'plan_id'          => '',
				'queued'           => 0,
				'auto_approved'    => 0,
				'skipped_existing' => 0,
				'expired'          => 0,
				'is_fallback'      => false,
				'autonomy_level'   => $level,
				'status'           => 'disabled',
			);
		}
		if ( $level === self::LEVEL_MANUAL ) {
			return array(
				'plan_id'          => '',
				'queued'           => 0,
				'auto_approved'    => 0,
				'skipped_existing' => 0,
				'expired'          => 0,
				'is_fallback'      => false,
				'autonomy_level'   => $level,
				'status'           => 'manual_skipped',
			);
		}

		$expired = $this->repo->expire_stale( self::retention_seconds() );

		if ( $this->plan_source instanceof WeeklyPlan ) {
			$plan_bundle = $this->plan_source->get_or_generate( true, $now_ts );
		} else {
			$plan_bundle = ( $this->plan_source )( true, $now_ts );
		}
		if ( ! is_array( $plan_bundle ) ) {
			$plan_bundle = array(
				'plan'         => array(),
				'is_fallback'  => true,
				'generated_at' => $now_ts,
			);
		}
		$plan        = is_array( $plan_bundle['plan'] ?? null ) ? $plan_bundle['plan'] : array();
		$week_of     = isset( $plan['week_of'] ) ? (string) $plan['week_of'] : gmdate( 'Y-m-d', $now_ts );
		$is_fallback = (bool) ( $plan_bundle['is_fallback'] ?? false );
		$plan_id     = sprintf( 'plan_%s_%d', $week_of, $now_ts );

		$actions = isset( $plan['actions'] ) && is_array( $plan['actions'] ) ? $plan['actions'] : array();

		// Single SELECT for all (plan_id, action_index) pairs already
		// queued, then in-memory set membership per loop iteration.
		// Previous code did one COUNT(*) round-trip per action which
		// was O(N) DB calls on a hot cron path.
		$existing_idx = $this->repo->existing_indexes_for_plan( $plan_id );

		$queued           = 0;
		$skipped_existing = 0;
		$auto_approved    = 0;
		foreach ( $actions as $index => $action ) {
			if ( ! is_array( $action ) ) {
				continue;
			}
			$idx = (int) $index;
			if ( isset( $existing_idx[ $idx ] ) ) {
				++$skipped_existing;
				continue;
			}
			$payload = array(
				'title'     => (string) ( $action['title'] ?? '' ),
				'cta_label' => (string) ( $action['cta_label'] ?? '' ),
				'cta_link'  => (string) ( $action['cta_link'] ?? '' ),
			);
			$new_id  = $this->repo->enqueue(
				array(
					'plan_id'        => $plan_id,
					'action_index'   => $idx,
					'action_type'    => self::derive_action_type( $action ),
					'headline'       => (string) ( $action['title'] ?? 'Untitled' ),
					'rationale'      => (string) ( $action['rationale'] ?? '' ),
					'priority'       => self::normalize_priority( $action['priority'] ?? 'medium' ),
					'payload_json'   => (string) wp_json_encode( $payload ),
					'status'         => \MarketBasketAnalysis\WooCommerce\Database\AgentApprovalTable::STATUS_QUEUED,
					'autonomy_level' => $level,
				)
			);
			if ( $new_id > 0 ) {
				++$queued;
				$existing_idx[ $idx ] = true;
				if ( $level === self::LEVEL_AUTONOMOUS ) {
					if ( $this->repo->approve( $new_id, 0 ) ) {
						++$auto_approved;
						do_action( 'mbawoo_reports_agent_auto_approved', $new_id, $plan_id, $idx );
					}
				}
			}
		}

		do_action(
			'mbawoo_reports_agent_tick_completed',
			array(
				'plan_id'        => $plan_id,
				'queued'         => $queued,
				'auto_approved'  => $auto_approved,
				'autonomy_level' => $level,
				'is_fallback'    => $is_fallback,
			)
		);

		return array(
			'plan_id'          => $plan_id,
			'queued'           => $queued,
			'auto_approved'    => $auto_approved,
			'skipped_existing' => $skipped_existing,
			'expired'          => $expired,
			'is_fallback'      => $is_fallback,
			'autonomy_level'   => $level,
			'status'           => 'ok',
		);
	}

	private static function derive_action_type( array $action ): string {
		$cta = strtolower( (string) ( $action['cta_link'] ?? '' ) );
		if ( strpos( $cta, 'page=mbawoo-pricing' ) !== false ) {
			return 'pricing_review';
		}
		if ( strpos( $cta, 'page=mbawoo-bundle' ) !== false || strpos( $cta, 'bundle' ) !== false ) {
			return 'bundle_push';
		}
		if ( strpos( $cta, 'opportunit' ) !== false ) {
			return 'opportunity_review';
		}
		if ( strpos( $cta, 'feed' ) !== false ) {
			return 'feed_review';
		}
		return 'cross_sell';
	}

	private static function normalize_priority( $value ): string {
		$value = is_string( $value ) ? strtolower( $value ) : 'medium';
		if ( ! in_array( $value, array( 'low', 'medium', 'high' ), true ) ) {
			return 'medium';
		}
		return $value;
	}
}
