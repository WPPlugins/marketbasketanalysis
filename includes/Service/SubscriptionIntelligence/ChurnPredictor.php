<?php
/**
 * Subscription churn-risk predictor (Tier 3, WC port).
 *
 * Mirrors packages/shopify/app/services/subscription/subscriptionResolver.server.ts.
 * Returns a deterministic risk-score blend in [0.0, 1.0] per
 * WC_Subscription, derived from three signal families:
 *
 *   - failed renewal attempts on the subscription (cap 5)         0.10 each
 *   - days since last successful renewal:
 *       > 14d                                                     +0.20
 *       > 30d                                                     +0.20
 *     (no successful renewal ever recorded)                       +0.15 prior
 *   - dormant engagement (last login / order / email open > 60d) +0.10 each
 *                                                                 cap 0.30
 *   - recent support tickets (>= 1)                               +0.10
 *
 * Cached for 6h per (site_id, subscription_id) in
 * wp_mbawoo_reports_subscription_churn_prediction. Cache misses recompute
 * and INSERT ... ON DUPLICATE KEY UPDATE the row.
 *
 * Graceful degrade: when WooCommerce Subscriptions is not active the
 * predictor reports unavailable() === true and predict()/predict_all()
 * return null / [] respectively. The admin page + executors check
 * unavailable() and render an empty state instead of erroring.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\SubscriptionIntelligence;

use MarketBasketAnalysis\WooCommerce\Database\SubscriptionChurnPredictionTable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class ChurnPredictor {

	/** Number of seconds in a day, used by the dormancy / staleness math. */
	private const SECONDS_PER_DAY = 86400;

	/** Dormancy threshold for engagement signals (matches Shopify port). */
	private const DORMANCY_WINDOW_DAYS = 60;

	/** Cache TTL in seconds. Mirrors the Shopify port's CACHE_TTL_MS. */
	private const CACHE_TTL_SECONDS = SubscriptionChurnPredictionTable::CACHE_TTL_SECONDS;

	/** @var \wpdb */
	private $wpdb;

	private string $table;

	private int $site_id;

	public function __construct( $wpdb, int $site_id = 0 ) {
		$this->wpdb    = $wpdb;
		$this->site_id = $site_id;
		$this->table   = SubscriptionChurnPredictionTable::table_name( $wpdb->prefix );
	}

	/**
	 * Is the WooCommerce Subscriptions plugin active? When false, all
	 * predict()* methods short-circuit. Callers (admin page, action
	 * executors) MUST treat the no-op result as "feature unavailable".
	 */
	public function unavailable(): bool {
		if ( class_exists( 'WC_Subscriptions' ) ) {
			return false;
		}
		if ( function_exists( 'is_plugin_active' ) && is_plugin_active( 'woocommerce-subscriptions/woocommerce-subscriptions.php' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Predict churn risk for a single subscription. Returns null when
	 * the plugin is not active or the subscription cannot be loaded.
	 *
	 * @param int                 $subscription_id WC_Subscription post id.
	 * @param array<string,mixed> $engagement      Optional engagement signals:
	 *   - last_login_at:    int|null UNIX seconds
	 *   - last_order_at:    int|null UNIX seconds
	 *   - last_email_open_at: int|null UNIX seconds
	 *   - recent_support_tickets: int>=0
	 * @param int|null            $now_ts          UNIX seconds (testing override).
	 *
	 * @return array{risk:float,factors:array<string,int|null>}|WP_Error|null
	 */
	public function predict( int $subscription_id, array $engagement = array(), ?int $now_ts = null ) {
		if ( $this->unavailable() ) {
			return null;
		}
		if ( $subscription_id <= 0 ) {
			return new WP_Error( 'mbawoo_invalid_subscription', 'subscription_id must be a positive integer' );
		}

		$now = $now_ts ?? time();

		// Cache lookup — 6h TTL enforced in application code so we can
		// shorten it for high-risk rows in a future iteration without
		// a schema change.
		$cached = $this->fetch_cached( $subscription_id, $now );
		if ( null !== $cached ) {
			return $cached;
		}

		$signals = $this->load_subscription_signals( $subscription_id );
		if ( is_wp_error( $signals ) ) {
			return $signals;
		}
		if ( null === $signals ) {
			return null;
		}

		$prediction = $this->compute( $signals, $engagement, $now );
		$this->upsert_cache( $subscription_id, (int) ( $signals['customer_id'] ?? 0 ), $prediction, $now );
		return $prediction;
	}

	/**
	 * Return the freshest cached predictions ordered by risk DESC.
	 * Used by the admin dashboard. Includes only rows where
	 * expires_at > NOW() (i.e. still fresh). Callers that want stale
	 * rows for a "predicted_at" trend should query the table directly.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list_at_risk( int $limit = 25, ?int $now_ts = null ): array {
		if ( $this->unavailable() ) {
			return array();
		}
		$limit = max( 1, min( 500, $limit ) );
		$now   = gmdate( 'Y-m-d H:i:s', $now_ts ?? time() );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT prediction_id, subscription_id, customer_id, risk_score, factors_json, predicted_at, expires_at
                 FROM %i
                 WHERE site_id = %d AND expires_at > %s
                 ORDER BY risk_score DESC, predicted_at DESC
                 LIMIT %d',
				$this->table,
				$this->site_id,
				$now,
				$limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			$factors = $this->decode_factors( (string) ( $row['factors_json'] ?? '' ) );
			$out[]   = array(
				'prediction_id'   => (int) ( $row['prediction_id'] ?? 0 ),
				'subscription_id' => (int) ( $row['subscription_id'] ?? 0 ),
				'customer_id'     => (int) ( $row['customer_id'] ?? 0 ),
				'risk_score'      => (float) ( $row['risk_score'] ?? 0 ),
				'factors'         => $factors,
				'predicted_at'    => (string) ( $row['predicted_at'] ?? '' ),
				'expires_at'      => (string) ( $row['expires_at'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Suggest an executor action for a single risk row. Used by the
	 * three subscription executors (win_back_subscriber,
	 * upgrade_subscription, suggest_subscription_bundle) so they share
	 * the same risk-aware suggestion table.
	 *
	 * Returns one of:
	 *   - 'win_back_subscriber'        risk >= 0.70 OR > 1 failed renewal
	 *   - 'upgrade_subscription'       risk between 0.30 and 0.70 AND
	 *                                  no failed renewals (stable, ripe for upsell)
	 *   - 'suggest_subscription_bundle' otherwise (low risk, sticky)
	 *
	 * @param array{risk:float,factors:array<string,int|null>} $prediction
	 */
	public static function suggest_action( array $prediction ): string {
		$risk    = isset( $prediction['risk'] ) ? (float) $prediction['risk'] : 0.0;
		$factors = isset( $prediction['factors'] ) && is_array( $prediction['factors'] ) ? $prediction['factors'] : array();
		$failed  = isset( $factors['failed_attempts'] ) ? (int) $factors['failed_attempts'] : 0;

		if ( $risk >= 0.70 || $failed >= 2 ) {
			return 'win_back_subscriber';
		}
		if ( $risk >= 0.30 && $failed === 0 ) {
			return 'upgrade_subscription';
		}
		return 'suggest_subscription_bundle';
	}

	/**
	 * Pure deterministic blend, exported so the test suite can lock the
	 * arithmetic without exercising the DB cache.
	 *
	 * @param array{
	 *     failed_attempts:int,
	 *     last_successful_charge_at:int|null,
	 *     customer_id:int
	 * } $signals
	 * @param array<string,mixed> $engagement
	 *
	 * @return array{risk:float,factors:array<string,int|null>}
	 */
	public function compute( array $signals, array $engagement, int $now ): array {
		$failed_attempts = max( 0, (int) ( $signals['failed_attempts'] ?? 0 ) );
		$last_charge     = isset( $signals['last_successful_charge_at'] ) && is_int( $signals['last_successful_charge_at'] )
			? $signals['last_successful_charge_at']
			: null;

		$failed_capped = min( 5, $failed_attempts );
		$risk          = $failed_capped * 0.10;

		$days_since_last_charge = null;
		if ( null === $last_charge ) {
			// Never had a successful renewal at all -> moderate prior.
			$risk += 0.15;
		} else {
			$days_since_last_charge = (int) max( 0, floor( ( $now - $last_charge ) / self::SECONDS_PER_DAY ) );
			if ( $days_since_last_charge > 14 ) {
				$risk += 0.20;
			}
			if ( $days_since_last_charge > 30 ) {
				$risk += 0.20;
			}
		}

		$dormancy = $this->count_dormancy_signals( $engagement, $now );
		$risk    += min( 0.30, $dormancy * 0.10 );

		$recent_tickets = isset( $engagement['recent_support_tickets'] ) ? (int) $engagement['recent_support_tickets'] : 0;
		if ( $recent_tickets >= 1 ) {
			$risk += 0.10;
		}

		// Clamp.
		if ( $risk < 0.0 ) {
			$risk = 0.0;
		}
		if ( $risk > 1.0 ) {
			$risk = 1.0;
		}

		$factors = array(
			'failed_attempts'            => $failed_attempts,
			'days_since_last_charge'     => $days_since_last_charge,
			'recent_support_tickets'     => $recent_tickets,
			'days_since_last_login'      => $this->days_since( $engagement, 'last_login_at', $now ),
			'days_since_last_order'      => $this->days_since( $engagement, 'last_order_at', $now ),
			'days_since_last_email_open' => $this->days_since( $engagement, 'last_email_open_at', $now ),
		);

		return array(
			'risk'    => round( $risk, 4 ),
			'factors' => $factors,
		);
	}

	/* ─── private ────────────────────────────────────────────────────── */

	/**
	 * Pull the active WC_Subscription's renewal signals via the public
	 * WCS_* helpers. Defensive: any exception or missing helper returns
	 * null so the predictor never throws upstream.
	 *
	 * @return array{failed_attempts:int,last_successful_charge_at:int|null,customer_id:int}|WP_Error|null
	 */
	private function load_subscription_signals( int $subscription_id ) {
		if ( ! function_exists( 'wcs_get_subscription' ) ) {
			return null;
		}
		try {
			/** @var mixed $sub */
			$sub = call_user_func( 'wcs_get_subscription', $subscription_id );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'mbawoo_subscription_load_failed', $e->getMessage() );
		}
		if ( ! is_object( $sub ) ) {
			return null;
		}

		$failed       = 0;
		$last_success = null;
		$customer_id  = 0;

		if ( method_exists( $sub, 'get_customer_id' ) ) {
			$customer_id = (int) $sub->get_customer_id();
		}

		// WCS exposes get_failed_payment_count() on WC_Subscription >= 2.0.
		if ( method_exists( $sub, 'get_failed_payment_count' ) ) {
			try {
				$failed = (int) $sub->get_failed_payment_count();
			} catch ( \Throwable $e ) {
				$failed = 0;
			}
		}

		// Last successful renewal timestamp. WCS exposes
		// get_last_payment_date( 'gmt' ); also try get_date( 'last_payment' )
		// for forward compat.
		$raw_date = '';
		if ( method_exists( $sub, 'get_last_payment_date' ) ) {
			try {
				$raw_date = (string) $sub->get_last_payment_date( 'gmt' );
			} catch ( \Throwable $e ) {
				$raw_date = '';
			}
		}
		if ( '' === $raw_date && method_exists( $sub, 'get_date' ) ) {
			try {
				$raw_date = (string) $sub->get_date( 'last_payment', 'gmt' );
			} catch ( \Throwable $e ) {
				$raw_date = '';
			}
		}
		if ( '' !== $raw_date ) {
			$parsed = strtotime( $raw_date . ' UTC' );
			if ( false !== $parsed && $parsed > 0 ) {
				$last_success = $parsed;
			}
		}

		return array(
			'failed_attempts'           => $failed,
			'last_successful_charge_at' => $last_success,
			'customer_id'               => $customer_id,
		);
	}

	/**
	 * @return array{risk:float,factors:array<string,int|null>}|null
	 */
	private function fetch_cached( int $subscription_id, int $now ) {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT risk_score, factors_json, expires_at
                 FROM %i
                 WHERE site_id = %d AND subscription_id = %d
                 LIMIT 1',
				$this->table,
				$this->site_id,
				$subscription_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		$expires = isset( $row['expires_at'] ) ? strtotime( (string) $row['expires_at'] . ' UTC' ) : false;
		if ( false === $expires || $expires <= $now ) {
			return null;
		}
		return array(
			'risk'    => (float) ( $row['risk_score'] ?? 0 ),
			'factors' => $this->decode_factors( (string) ( $row['factors_json'] ?? '' ) ),
		);
	}

	/**
	 * @param array{risk:float,factors:array<string,int|null>} $prediction
	 */
	private function upsert_cache( int $subscription_id, int $customer_id, array $prediction, int $now ): void {
		$factors_json = wp_json_encode( $prediction['factors'] );
		if ( ! is_string( $factors_json ) ) {
			$factors_json = '{}';
		}
		$predicted_at = gmdate( 'Y-m-d H:i:s', $now );
		$expires_at   = gmdate( 'Y-m-d H:i:s', $now + self::CACHE_TTL_SECONDS );

		// INSERT ... ON DUPLICATE KEY UPDATE preserves the surrogate
		// prediction_id while refreshing the score / TTL. The unique
		// index on (site_id, subscription_id) makes the upsert atomic.
		$sql = $this->wpdb->prepare(
			'INSERT INTO %i (site_id, subscription_id, customer_id, risk_score, factors_json, predicted_at, expires_at)
             VALUES (%d, %d, %d, %f, %s, %s, %s)
             ON DUPLICATE KEY UPDATE
                customer_id = VALUES(customer_id),
                risk_score = VALUES(risk_score),
                factors_json = VALUES(factors_json),
                predicted_at = VALUES(predicted_at),
                expires_at = VALUES(expires_at)',
			$this->table,
			$this->site_id,
			$subscription_id,
			$customer_id,
			$prediction['risk'],
			$factors_json,
			$predicted_at,
			$expires_at
		);
		if ( is_string( $sql ) ) {
			$this->wpdb->query( $sql );
		}
	}

	/**
	 * @param array<string,mixed> $engagement
	 */
	private function count_dormancy_signals( array $engagement, int $now ): int {
		$window = self::DORMANCY_WINDOW_DAYS * self::SECONDS_PER_DAY;
		$count  = 0;
		foreach ( array( 'last_login_at', 'last_order_at', 'last_email_open_at' ) as $key ) {
			if ( isset( $engagement[ $key ] ) && is_int( $engagement[ $key ] ) && $engagement[ $key ] > 0 ) {
				if ( ( $now - (int) $engagement[ $key ] ) > $window ) {
					++$count;
				}
			}
		}
		return $count;
	}

	/**
	 * @param array<string,mixed> $engagement
	 */
	private function days_since( array $engagement, string $key, int $now ): ?int {
		if ( ! isset( $engagement[ $key ] ) || ! is_int( $engagement[ $key ] ) || $engagement[ $key ] <= 0 ) {
			return null;
		}
		return (int) max( 0, floor( ( $now - (int) $engagement[ $key ] ) / self::SECONDS_PER_DAY ) );
	}

	/**
	 * @return array<string,int|null>
	 */
	private function decode_factors( string $json ): array {
		$defaults = array(
			'failed_attempts'            => 0,
			'days_since_last_charge'     => null,
			'recent_support_tickets'     => 0,
			'days_since_last_login'      => null,
			'days_since_last_order'      => null,
			'days_since_last_email_open' => null,
		);
		if ( '' === $json ) {
			return $defaults;
		}
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			return $defaults;
		}
		$out = $defaults;
		foreach ( $defaults as $key => $default ) {
			if ( ! array_key_exists( $key, $decoded ) ) {
				continue;
			}
			$value = $decoded[ $key ];
			if ( null === $value ) {
				$out[ $key ] = null;
				continue;
			}
			if ( is_int( $value ) ) {
				$out[ $key ] = $value;
				continue;
			}
			if ( is_numeric( $value ) ) {
				$out[ $key ] = (int) $value;
			}
		}
		return $out;
	}
}
