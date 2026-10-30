<?php
/**
 * Admin "Bundle Forecasts" page (#19 Phase 3, WC port).
 *
 * Renders:
 *   - Top 20 opportunities + their cached forecast (algorithm + 30d
 *     projected demand + reorder qty).
 *   - Active stockout alerts (banner at top).
 *   - Per-bundle detail when ?bundle_id=... is present, with "Re-forecast"
 *     and "Run backtest" POST handlers behind the manage_woocommerce cap.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\FeatureFlags;
use MarketBasketAnalysis\WooCommerce\Service\Forecast\Backtester;
use MarketBasketAnalysis\WooCommerce\Service\Forecast\Forecaster;
use MarketBasketAnalysis\WooCommerce\Service\Forecast\ReorderCalculator;

defined( 'ABSPATH' ) || exit;

final class ForecastsPage {

	public const SLUG         = 'mbawoo-forecasts';
	public const NONCE_ACTION = 'mbawoo_forecast_action';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 63 );
		add_action( 'admin_post_mbawoo_forecast_action', array( $this, 'handle_action' ) );
	}

	public function register_menu(): void {
		// Archived for BigCommerce parity. When the flag is off the
		// submenu row does not register (belt-and-suspenders with the
		// AdminMenu group filter). Flip FORECASTS_ENABLED to restore it.
		if ( ! FeatureFlags::forecasts_enabled() ) {
			return;
		}
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Forecasts', 'marketbasketanalysis' ),
			__( 'MBA: Forecasts', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * POST handler for Re-forecast / Run-backtest button submissions.
	 * Both intents redirect back to the per-bundle detail page after
	 * the action completes (PRG pattern).
	 */
	public function handle_action(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage forecasts.', 'marketbasketanalysis' ) );
		}
		// Archived for BigCommerce parity: refuse the dormant action and
		// bounce back to the dashboard when the flag is off.
		if ( ! FeatureFlags::forecasts_enabled() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . AdminMenu::SLUG_ROOT ) );
			exit;
		}
		check_admin_referer( self::NONCE_ACTION );

		$bundle_id = isset( $_POST['bundle_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['bundle_id'] ) ) : '';
		$intent    = isset( $_POST['intent'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['intent'] ) ) : '';
		if ( '' === $bundle_id || '' === $intent ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
			exit;
		}

		global $wpdb;
		$status = 'ok';
		try {
			if ( 'reforecast' === $intent ) {
				$forecaster = new Forecaster( $wpdb );
				$forecaster->forecast_bundle(
					array(
						'store_id'     => 0,
						'bundle_id'    => $bundle_id,
						'horizon_days' => 30,
						'force'        => true,
					)
				);
			} elseif ( 'backtest' === $intent ) {
				$backtester = new Backtester( $wpdb );
				$backtester->run_for_bundle( 0, $bundle_id );
			} else {
				$status = 'unknown_intent';
			}
		} catch ( \Throwable $e ) {
			$status = 'error';
		}

		wp_safe_redirect(
			admin_url(
				'admin.php?page=' . self::SLUG
				. '&bundle_id=' . rawurlencode( $bundle_id )
				. '&status=' . rawurlencode( $status )
			)
		);
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		// Archived for BigCommerce parity. A direct URL hit while the
		// flag is off shows a neutral "not available" screen instead of
		// the dormant page body.
		if ( ! FeatureFlags::forecasts_enabled() ) {
			AdminLayout::render_unavailable();
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter; no state change.
		$bundle_id = isset( $_GET['bundle_id'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['bundle_id'] ) ) : '';
		if ( '' !== $bundle_id ) {
			$this->render_detail( $bundle_id );
			return;
		}

		global $wpdb;
		$forecaster = new Forecaster( $wpdb );

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'Bundle forecasts', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'Projected 30-day demand and suggested reorder quantities for your top bundles, with stockout alerts.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_FORECASTS, __( 'How forecasts work', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		$alerts = $forecaster->get_active_alerts( 0 );
		if ( ! empty( $alerts ) ) {
			echo '<div class="notice notice-warning"><p><strong>'
				. esc_html(
					sprintf(
					/* translators: %d: number of bundles with stockout risk */
						__( '%d bundle(s) projected to exceed current inventory', 'marketbasketanalysis' ),
						count( $alerts )
					)
				)
				. '</strong></p><ul>';
			foreach ( array_slice( $alerts, 0, 5 ) as $a ) {
				echo '<li>'
					. esc_html(
						sprintf(
							'%s: projected %s vs inventory %d (%s)',
							(string) $a['bundle_id'],
							(string) $a['projected_demand'],
							(int) $a['current_inventory'],
							(string) $a['suggested_action']
						)
					)
					. '</li>';
			}
			echo '</ul></div>';
		}

		$rules_table = $wpdb->prefix . 'mbawoo_rules';
		$opps_table  = $wpdb->prefix . 'mbawoo_opportunities';
		$rows        = $wpdb->get_results(
			"SELECT o.rule_id, o.opportunity_score, o.est_monthly_revenue_lift,
				r.consequent_id, r.antecedent_json
				FROM {$opps_table} o
				JOIN {$rules_table} r ON r.rule_id = o.rule_id
				WHERE o.override_dismissed = 0
				ORDER BY o.opportunity_score DESC
				LIMIT 20",
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		echo '<table class="wp-list-table widefat striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Bundle', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Algorithm', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( '30d demand', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Reorder qty', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Score', 'marketbasketanalysis' ) . '</th>';
		echo '<th></th></tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No active bundles yet.', 'marketbasketanalysis' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$antecedents = json_decode( (string) $r['antecedent_json'], true );
			$product_a   = is_array( $antecedents ) && isset( $antecedents[0] ) ? 'item:' . (string) $antecedents[0] : 'item:?';
			$bundle_id   = (string) $r['rule_id'] . '::' . $product_a . '::item:' . (string) $r['consequent_id'];
			$latest      = $forecaster->get_latest_forecast( 0, $bundle_id );
			$algo        = $latest ? (string) $latest['forecast']['algorithm'] : '(no forecast)';
			if ( $latest ) {
				$reco   = ReorderCalculator::compute( array_slice( (array) $latest['forecast']['point'], 0, 30 ), 0 );
				$demand = (string) $reco['projected_demand'];
				$qty    = (string) $reco['suggested_qty'];
			} else {
				$demand = 'n/a';
				$qty    = 'n/a';
			}
			$detail_url = admin_url( 'admin.php?page=' . self::SLUG . '&bundle_id=' . rawurlencode( $bundle_id ) );
			echo '<tr>';
			echo '<td>' . esc_html( 'Item #' . (string) $r['consequent_id'] ) . '</td>';
			echo '<td>' . esc_html( $algo ) . '</td>';
			echo '<td>' . esc_html( $demand ) . '</td>';
			echo '<td>' . esc_html( $qty ) . '</td>';
			echo '<td>' . esc_html( (string) (int) ( $r['est_monthly_revenue_lift'] ?? 0 ) ) . '</td>';
			echo '<td><a href="' . esc_url( $detail_url ) . '">' . esc_html__( 'View', 'marketbasketanalysis' ) . '</a></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '</div>';
	}

	private function render_detail( string $bundle_id ): void {
		global $wpdb;
		$forecaster = new Forecaster( $wpdb );
		$latest     = $forecaster->get_latest_forecast( 0, $bundle_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter; no state change.
		$status = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['status'] ) ) : '';

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">&larr; '
			. esc_html__( 'All forecasts', 'marketbasketanalysis' ) . '</a></p>';
		echo '<h1>' . esc_html(
			sprintf(
			/* translators: %s: bundle identifier */
				__( 'Forecast: %s', 'marketbasketanalysis' ),
				$bundle_id
			)
		) . '</h1>';

		if ( 'ok' === $status ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Action completed.', 'marketbasketanalysis' ) . '</p></div>';
		} elseif ( 'error' === $status ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Action failed; check the error log.', 'marketbasketanalysis' ) . '</p></div>';
		}

		if ( $latest ) {
			$fc   = (array) $latest['forecast'];
			$mape = $fc['mape'] ?? null;
			echo '<p>';
			echo '<strong>' . esc_html__( 'Algorithm:', 'marketbasketanalysis' ) . '</strong> ' . esc_html( (string) $fc['algorithm'] ) . ' &nbsp; ';
			echo '<strong>' . esc_html__( 'MAPE:', 'marketbasketanalysis' ) . '</strong> ' . esc_html( null === $mape ? 'n/a' : sprintf( '%.2f%%', (float) $mape ) ) . ' &nbsp; ';
			echo '<strong>' . esc_html__( 'Generated:', 'marketbasketanalysis' ) . '</strong> ' . esc_html( (string) $latest['forecasted_at'] );
			echo '</p>';

			$reco = ReorderCalculator::compute( array_slice( (array) $fc['point'], 0, 30 ), 0 );
			echo '<p>' . esc_html(
				sprintf(
				/* translators: 1: projected demand, 2: safety stock, 3: suggested reorder qty */
					__( 'Projected 30-day demand: %1$d units. Safety stock: %2$d. Suggested reorder: %3$d.', 'marketbasketanalysis' ),
					(int) $reco['projected_demand'],
					(int) $reco['safety_stock'],
					(int) $reco['suggested_qty']
				)
			) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'No forecast yet. Click Re-forecast to generate one.', 'marketbasketanalysis' ) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::NONCE_ACTION );
		echo '<input type="hidden" name="action" value="mbawoo_forecast_action" />';
		echo '<input type="hidden" name="bundle_id" value="' . esc_attr( $bundle_id ) . '" />';
		echo '<button type="submit" name="intent" value="reforecast" class="button button-primary">' . esc_html__( 'Re-forecast', 'marketbasketanalysis' ) . '</button> ';
		echo '<button type="submit" name="intent" value="backtest" class="button"' . disabled( (bool) $latest, false, false ) . '>' . esc_html__( 'Run backtest', 'marketbasketanalysis' ) . '</button>';
		echo '</form>';
		echo '</div>';
	}
}
