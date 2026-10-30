<?php
/**
 * Admin "Subscription Insights" page (Tier 3, WC port of
 * packages/shopify/app/routes/app.subscription-insights.tsx).
 *
 * Surfaces the freshest cached churn predictions ordered by risk_score
 * DESC, with a per-row "suggested action" derived from the
 * ChurnPredictor::suggest_action() heuristic. Gracefully no-ops when
 * the WooCommerce Subscriptions plugin is not active: the page still
 * renders, but it shows an explanatory empty state and the three
 * subscription executors (win_back_subscriber, upgrade_subscription,
 * suggest_subscription_bundle) are inactive.
 *
 * Slug: `mbawoo-subscription-insights` (matches the deeplink target the
 * three executors build via admin_link()).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Service\SubscriptionIntelligence\ChurnPredictor;

defined( 'ABSPATH' ) || exit;

final class SubscriptionInsightsPage {

	public const SLUG = 'mbawoo-subscription-insights';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 65 );
	}

	public function register_menu(): void {
		// Runtime gate: only register the submenu row when WooCommerce
		// Subscriptions is active. This mirrors how the Shopify app hides
		// its "Subscription insights" link until the shop has subscriptions,
		// and is the belt-and-suspenders partner to AdminMenu's group
		// filter (which drops the slug from the relocated MBA block using
		// the same ChurnPredictor::unavailable() signal). Without a store
		// signal there is nothing to show but the "not active" notice, so a
		// subscription-free store never sees a dead nav row.
		global $wpdb;
		if ( ( new ChurnPredictor( $wpdb ) )->unavailable() ) {
			return;
		}

		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Subscription insights', 'marketbasketanalysis' ),
			__( 'MBA: Subscriptions', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		global $wpdb;
		$predictor = new ChurnPredictor( $wpdb );

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'Subscription insights', 'marketbasketanalysis' ) . '</h1>';

		if ( $predictor->unavailable() ) {
			$this->render_unavailable_notice();
			echo '</div>';
			return;
		}

		echo '<p>' . esc_html__(
			'Churn risk is a deterministic blend of failed renewal attempts, days since last successful charge, dormant engagement signals, and recent support tickets. Predictions are cached for 6 hours per subscription.',
			'marketbasketanalysis'
		) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_INSIGHTS, __( 'About subscription insights', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		$rows = $predictor->list_at_risk( 25 );
		$this->render_at_risk_table( $rows );

		echo '</div>';
	}

	private function render_unavailable_notice(): void {
		echo '<div class="notice notice-info"><p>';
		echo esc_html__(
			'WooCommerce Subscriptions is not active on this site. Subscription-specific weekly-plan actions (win_back_subscriber, upgrade_subscription, suggest_subscription_bundle) are inactive until the plugin is installed and at least one active subscription exists.',
			'marketbasketanalysis'
		);
		echo '</p></div>';
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 */
	private function render_at_risk_table( array $rows ): void {
		echo '<h2>' . esc_html(
			sprintf(
				/* translators: %d: number of at-risk subscribers */
				__( 'At-risk subscribers (%d)', 'marketbasketanalysis' ),
				count( $rows )
			)
		) . '</h2>';

		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__(
				'No subscribers above the risk threshold yet. Churn predictions populate on demand as the weekly plan + subscription cron run; revisit after the next mining job completes.',
				'marketbasketanalysis'
			) . '</p>';
			return;
		}

		echo '<table class="wp-list-table widefat striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Subscription', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Customer', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Risk', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Signals', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Suggested action', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Predicted', 'marketbasketanalysis' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$factors   = is_array( $row['factors'] ?? null ) ? $row['factors'] : array();
			$risk      = isset( $row['risk_score'] ) ? (float) $row['risk_score'] : 0.0;
			$action    = ChurnPredictor::suggest_action(
				array(
					'risk'    => $risk,
					'factors' => $factors,
				)
			);
			$sub_id    = (int) ( $row['subscription_id'] ?? 0 );
			$cust_id   = (int) ( $row['customer_id'] ?? 0 );
			$signals   = $this->summarize_factors( $factors );
			$predicted = (string) ( $row['predicted_at'] ?? '' );

			$sub_link = admin_url( 'post.php?post=' . $sub_id . '&action=edit' );

			echo '<tr>';
			echo '<td><a href="' . esc_url( $sub_link ) . '">#' . esc_html( (string) $sub_id ) . '</a></td>';
			echo '<td>' . esc_html( '#' . (string) $cust_id ) . '</td>';
			echo '<td>' . esc_html( number_format( $risk, 2 ) ) . '</td>';
			echo '<td>' . esc_html( $signals ) . '</td>';
			echo '<td><code>' . esc_html( $action ) . '</code></td>';
			echo '<td>' . esc_html( $predicted ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * @param array<string,int|null> $factors
	 */
	private function summarize_factors( array $factors ): string {
		$bits   = array();
		$failed = isset( $factors['failed_attempts'] ) ? (int) $factors['failed_attempts'] : 0;
		if ( $failed > 0 ) {
			$bits[] = sprintf(
				/* translators: %d: number of failed renewal attempts */
				_n( '%d failed renewal', '%d failed renewals', $failed, 'marketbasketanalysis' ),
				$failed
			);
		}

		$since_charge = $factors['days_since_last_charge'] ?? null;
		if ( is_int( $since_charge ) ) {
			$bits[] = sprintf(
				/* translators: %d: days since last successful renewal */
				__( '%dd since last charge', 'marketbasketanalysis' ),
				$since_charge
			);
		}

		$tickets = isset( $factors['recent_support_tickets'] ) ? (int) $factors['recent_support_tickets'] : 0;
		if ( $tickets > 0 ) {
			$bits[] = sprintf(
				/* translators: %d: number of recent open support tickets */
				_n( '%d open ticket', '%d open tickets', $tickets, 'marketbasketanalysis' ),
				$tickets
			);
		}

		$since_login = $factors['days_since_last_login'] ?? null;
		if ( is_int( $since_login ) && $since_login > 30 ) {
			$bits[] = __( 'dormant login', 'marketbasketanalysis' );
		}

		if ( empty( $bits ) ) {
			return (string) __( 'no specific signals', 'marketbasketanalysis' );
		}
		return implode( ', ', $bits );
	}
}
