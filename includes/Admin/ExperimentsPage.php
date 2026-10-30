<?php
/**
 * Admin "Experiments" page: the merchant-facing A/B testing product.
 *
 * Renders the named Experiments surface that sits on top of the
 * per-feature measurement engines already in the plugin:
 *   - A create form (name, surface, hypothesis, goal metric, traffic
 *     split %).
 *   - A list of experiments with start / pause / stop / delete
 *     lifecycle actions.
 *   - A per-experiment results dashboard: per-arm impressions,
 *     conversions, conversion rate, AOV, revenue, plus lift % with a
 *     95% CI and the AOV delta, computed via the shared 2-proportion
 *     z-test (Service\Experiment\Analytics).
 *
 * The FBT recommendations widget (fbt_recs) is wired end to end: the
 * split is applied at storefront render time, impressions stream in via
 * the REST beacon, and conversions are joined on woocommerce_thankyou.
 * The checkout_bundle + rationale surfaces are measurement-only and
 * link out to their own configuration pages.
 *
 * Mirrors packages/shopify/app/routes/app.experiments.tsx with
 * WordPress admin chrome instead of Remix + Polaris.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Service\Experiment\Analytics;
use MarketBasketAnalysis\WooCommerce\Service\Experiment\Catalog;
use MarketBasketAnalysis\WooCommerce\Service\Experiment\Experiment;

defined( 'ABSPATH' ) || exit;

final class ExperimentsPage {

	public const SLUG         = 'mbawoo-experiments';
	public const NONCE_CREATE = 'mbawoo_experiment_create';
	public const NONCE_ACTION = 'mbawoo_experiment_action';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 63 );
		add_action( 'admin_post_mbawoo_experiment_create', array( $this, 'handle_create' ) );
		add_action( 'admin_post_mbawoo_experiment_action', array( $this, 'handle_action' ) );
	}

	public function register_menu(): void {
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Experiments', 'marketbasketanalysis' ),
			__( 'MBA: Experiments', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	// ─── Write handlers ──────────────────────────────────────────────

	public function handle_create(): void {
		$this->guard();
		check_admin_referer( self::NONCE_CREATE );

		$name    = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';
		$surface = isset( $_POST['surface'] ) ? sanitize_key( wp_unslash( (string) $_POST['surface'] ) ) : '';
		$hypoth  = isset( $_POST['hypothesis'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['hypothesis'] ) ) : '';
		$goal    = isset( $_POST['goal_metric'] ) ? sanitize_key( wp_unslash( (string) $_POST['goal_metric'] ) ) : '';
		$split   = isset( $_POST['traffic_split_pct'] ) ? (int) $_POST['traffic_split_pct'] : 50;

		global $wpdb;
		$experiments = new Experiment( $wpdb );
		$new_id      = $experiments->create(
			array(
				'name'              => $name,
				'surface'           => $surface,
				'hypothesis'        => $hypoth,
				'goal_metric'       => $goal,
				'traffic_split_pct' => $split,
			)
		);

		$this->redirect( $new_id > 0 ? array( 'created' => 1 ) : array( 'error' => 'create_failed' ) );
	}

	public function handle_action(): void {
		$this->guard();
		check_admin_referer( self::NONCE_ACTION );

		$action        = isset( $_POST['experiment_action'] ) ? sanitize_key( wp_unslash( (string) $_POST['experiment_action'] ) ) : '';
		$experiment_id = isset( $_POST['experiment_id'] ) ? (int) $_POST['experiment_id'] : 0;

		global $wpdb;
		$experiments = new Experiment( $wpdb );

		$notice = 'error';
		switch ( $action ) {
			case 'start':
				$notice = $experiments->start( $experiment_id ) ? 'started' : 'error';
				break;
			case 'pause':
				$notice = $experiments->pause( $experiment_id ) ? 'paused' : 'error';
				break;
			case 'stop':
				$notice = $experiments->stop( $experiment_id ) ? 'stopped' : 'error';
				break;
			case 'split':
				$pct    = isset( $_POST['traffic_split_pct'] ) ? (int) $_POST['traffic_split_pct'] : 50;
				$notice = $experiments->update_traffic_split( $experiment_id, $pct ) ? 'split' : 'error';
				break;
			case 'delete':
				$notice        = $experiments->delete( $experiment_id ) ? 'deleted' : 'error';
				$experiment_id = 0; // Land back on the list after a delete.
				break;
		}

		$args = 'error' === $notice ? array( 'error' => 'action_failed' ) : array( 'notice' => $notice );
		if ( $experiment_id > 0 && 'deleted' !== $notice ) {
			$args['experiment'] = $experiment_id;
		}
		$this->redirect( $args );
	}

	// ─── Render ──────────────────────────────────────────────────────

	public function render(): void {
		$this->guard( true );

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'Experiments', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_AB_TESTING, __( 'How A/B testing works', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</h1>';
		echo '<p>' . esc_html__(
			'Run A/B tests on your recommendation surfaces. Lift uses a 2-proportion z-test; significance is the 95% CI not spanning zero.',
			'marketbasketanalysis'
		) . '</p>';

		$this->render_notice();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selector.
		$detail_id = isset( $_GET['experiment'] ) ? (int) $_GET['experiment'] : 0;
		if ( $detail_id > 0 ) {
			$this->render_detail( $detail_id );
		} else {
			$nav_sections = array(
				array(
					'id'    => 'mbawoo-section-your-experiments',
					'label' => __( 'Your experiments', 'marketbasketanalysis' ),
				),
				array(
					'id'    => 'mbawoo-section-create-experiment',
					'label' => __( 'Create an experiment', 'marketbasketanalysis' ),
				),
			);
			echo wp_kses( SectionNav::render( $nav_sections ), Kses::allowed() );
			$this->render_list();
			$this->render_create_form();
		}

		echo '</div>';
	}

	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag from our own redirect.
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['notice'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$created = isset( $_GET['created'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['created'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error = isset( $_GET['error'] );

		if ( $created ) {
			$this->success_notice( __( 'Experiment created as a draft. Start it to begin splitting traffic.', 'marketbasketanalysis' ) );
		}
		$map = array(
			'started' => __( 'Experiment started. The FBT widget is now split for new shoppers.', 'marketbasketanalysis' ),
			'paused'  => __( 'Experiment paused. The widget falls back to showing every shopper the recommendations.', 'marketbasketanalysis' ),
			'stopped' => __( 'Experiment stopped. Its results window is now frozen.', 'marketbasketanalysis' ),
			'split'   => __( 'Traffic split updated.', 'marketbasketanalysis' ),
			'deleted' => __( 'Experiment deleted.', 'marketbasketanalysis' ),
		);
		if ( isset( $map[ $notice ] ) ) {
			$this->success_notice( $map[ $notice ] );
		}
		if ( $error ) {
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'That action could not be completed. Check the experiment name and surface and try again.', 'marketbasketanalysis' )
				. '</p></div>';
		}
	}

	private function success_notice( string $message ): void {
		echo '<div class="notice notice-success"><p>' . esc_html( $message ) . '</p></div>';
	}

	private function render_list(): void {
		global $wpdb;
		$experiments = ( new Experiment( $wpdb ) )->list_all();

		echo '<h2 id="mbawoo-section-your-experiments" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">' . esc_html__( 'Your experiments', 'marketbasketanalysis' ) . '</h2>';
		if ( array() === $experiments ) {
			echo '<p>' . esc_html__( 'No experiments yet. Create one below to start testing a recommendation surface.', 'marketbasketanalysis' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Name', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Surface', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Goal', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Split', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Actions', 'marketbasketanalysis' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $experiments as $exp ) {
			$detail_url = admin_url( 'admin.php?page=' . self::SLUG . '&experiment=' . (int) $exp['experiment_id'] );
			printf(
				'<tr><td><a href="%1$s">%2$s</a></td><td>%3$s</td><td>%4$s</td><td>%5$d%%</td><td>%6$s</td><td>%7$s</td></tr>',
				esc_url( $detail_url ),
				esc_html( (string) $exp['name'] ),
				esc_html( $this->surface_label( (string) $exp['surface'] ) ),
				esc_html( $this->goal_label( (string) $exp['goal_metric'] ) ),
				(int) $exp['traffic_split_pct'],
				esc_html( $this->status_label( (string) $exp['status'] ) ),
				wp_kses( $this->lifecycle_buttons( $exp ), Kses::allowed() )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * @param array<string, mixed> $exp
	 */
	private function lifecycle_buttons( array $exp ): string {
		$status = (string) $exp['status'];
		$id     = (int) $exp['experiment_id'];
		$out    = '';

		if ( Experiment::STATUS_RUNNING !== $status ) {
			$out .= $this->action_button( $id, 'start', __( 'Start', 'marketbasketanalysis' ), 'button-primary' );
		}
		if ( Experiment::STATUS_RUNNING === $status ) {
			$out .= $this->action_button( $id, 'pause', __( 'Pause', 'marketbasketanalysis' ), '' );
		}
		if ( Experiment::STATUS_STOPPED !== $status ) {
			$out .= $this->action_button( $id, 'stop', __( 'Stop', 'marketbasketanalysis' ), '' );
		}
		$out .= $this->action_button(
			$id,
			'delete',
			__( 'Delete', 'marketbasketanalysis' ),
			'',
			__( 'Delete this experiment and its recorded results?', 'marketbasketanalysis' )
		);
		return $out;
	}

	private function action_button( int $experiment_id, string $action, string $label, string $button_class = '', string $confirm = '' ): string {
		ob_start();
		if ( '' !== $confirm ) {
			// assets/js/admin-confirm.js prompts with this message on submit.
			AdminAssets::enqueue_script( AdminAssets::SCRIPT_CONFIRM );
			printf(
				'<form method="post" action="%1$s" style="display:inline-block;margin:0 2px 0 0;" data-mbawoo-confirm="%2$s">',
				esc_url( admin_url( 'admin-post.php' ) ),
				esc_attr( $confirm )
			);
		} else {
			printf(
				'<form method="post" action="%1$s" style="display:inline-block;margin:0 2px 0 0;">',
				esc_url( admin_url( 'admin-post.php' ) )
			);
		}
		echo '<input type="hidden" name="action" value="mbawoo_experiment_action" />';
		printf( '<input type="hidden" name="experiment_action" value="%s" />', esc_attr( $action ) );
		printf( '<input type="hidden" name="experiment_id" value="%d" />', (int) $experiment_id );
		wp_nonce_field( self::NONCE_ACTION );
		printf(
			'<button type="submit" class="button %1$s">%2$s</button>',
			esc_attr( $button_class ),
			esc_html( $label )
		);
		echo '</form>';
		return (string) ob_get_clean();
	}

	private function render_create_form(): void {
		echo '<h2 id="mbawoo-section-create-experiment" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">' . esc_html__( 'Create an experiment', 'marketbasketanalysis' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="card" style="max-width:680px;padding:1em 1.25em;">';
		echo '<input type="hidden" name="action" value="mbawoo_experiment_create" />';
		wp_nonce_field( self::NONCE_CREATE );

		echo '<p><label><strong>' . esc_html__( 'Name', 'marketbasketanalysis' ) . '</strong><br />';
		echo '<input type="text" name="name" class="regular-text" required maxlength="191" placeholder="'
			. esc_attr__( 'FBT widget on / off', 'marketbasketanalysis' ) . '" /></label></p>';

		echo '<p><label><strong>' . esc_html__( 'Surface', 'marketbasketanalysis' ) . '</strong><br />';
		echo '<select name="surface">';
		foreach ( Catalog::surfaces() as $surface ) {
			$meta   = Catalog::meta( $surface );
			$wired  = Catalog::WIRING_WIRED === $meta['wiring'];
			$suffix = $wired
				? __( ' (wired end to end)', 'marketbasketanalysis' )
				: __( ' (measurement only)', 'marketbasketanalysis' );
			printf(
				'<option value="%1$s"%2$s>%3$s%4$s</option>',
				esc_attr( $surface ),
				selected( $surface, Catalog::SURFACE_FBT_RECS, false ),
				esc_html( $this->surface_label( $surface ) ),
				esc_html( $suffix )
			);
		}
		echo '</select></label></p>';
		echo '<p class="description">' . esc_html__(
			'The FBT recommendations widget is wired end to end: control hides the widget, treatment shows the mined recommendations. The other surfaces are measurement only and are configured on their own pages.',
			'marketbasketanalysis'
		) . '</p>';

		echo '<p><label><strong>' . esc_html__( 'Goal metric', 'marketbasketanalysis' ) . '</strong><br />';
		echo '<select name="goal_metric">';
		foreach ( Catalog::goal_metrics() as $goal ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $goal ),
				selected( $goal, Catalog::GOAL_CONVERSION_RATE, false ),
				esc_html( $this->goal_label( $goal ) )
			);
		}
		echo '</select></label></p>';

		echo '<p><label><strong>' . esc_html__( 'Treatment traffic split (%)', 'marketbasketanalysis' ) . '</strong><br />';
		echo '<input type="number" name="traffic_split_pct" min="0" max="100" step="1" value="50" /></label></p>';

		echo '<p><label><strong>' . esc_html__( 'Hypothesis (optional)', 'marketbasketanalysis' ) . '</strong><br />';
		echo '<textarea name="hypothesis" rows="2" class="large-text" placeholder="'
			. esc_attr__( 'Showing the FBT widget lifts add-on conversion.', 'marketbasketanalysis' ) . '"></textarea></label></p>';

		echo '<p><button type="submit" class="button button-primary">'
			. esc_html__( 'Create experiment', 'marketbasketanalysis' ) . '</button></p>';
		echo '</form>';
	}

	private function render_detail( int $experiment_id ): void {
		global $wpdb;
		$experiments = new Experiment( $wpdb );
		$exp         = $experiments->get( $experiment_id );

		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">&larr; '
			. esc_html__( 'Back to all experiments', 'marketbasketanalysis' ) . '</a></p>';

		if ( null === $exp ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Experiment not found.', 'marketbasketanalysis' ) . '</p></div>';
			return;
		}

		$meta = Catalog::meta( (string) $exp['surface'] );

		echo '<h2>' . esc_html( (string) $exp['name'] ) . '</h2>';
		printf(
			'<p>%1$s &middot; %2$s &middot; %3$s</p>',
			esc_html( $this->surface_label( (string) $exp['surface'] ) ),
			esc_html( $this->goal_label( (string) $exp['goal_metric'] ) ),
			esc_html( $this->status_label( (string) $exp['status'] ) )
		);
		if ( '' !== (string) $exp['hypothesis'] ) {
			echo '<p><em>' . esc_html( (string) $exp['hypothesis'] ) . '</em></p>';
		}

		if ( Catalog::WIRING_WIRED !== $meta['wiring'] ) {
			$config_page = (string) $meta['config_page'];
			echo '<div class="notice notice-info inline"><p>'
				. esc_html__( 'This surface is measurement only. The split is configured on its own page; this dashboard reads its numbers.', 'marketbasketanalysis' );
			if ( '' !== $config_page ) {
				echo ' <a href="' . esc_url( admin_url( 'admin.php?page=' . $config_page ) ) . '">'
					. esc_html__( 'Open its settings', 'marketbasketanalysis' ) . '</a>';
			}
			echo '</p></div>';
		}

		// Results are only computed for the wired fbt_recs surface; the
		// measurement-only surfaces show a pointer to their own page.
		if ( Catalog::SURFACE_FBT_RECS === (string) $exp['surface'] ) {
			$this->render_results( $exp );
		}

		$this->render_detail_controls( $exp );
	}

	/**
	 * @param array<string, mixed> $exp
	 */
	private function render_results( array $exp ): void {
		global $wpdb;
		$analytics = new Analytics( $wpdb );
		$arms      = $analytics->get_arm_summary( $exp );

		$treatment = Analytics::find_arm( $arms, Analytics::ARM_TREATMENT );
		$control   = Analytics::find_arm( $arms, Analytics::ARM_CONTROL );
		$lift      = Analytics::two_prop_lift( $treatment, $control );
		$aov       = Analytics::aov_lift( $treatment, $control );

		echo '<h3>' . esc_html__( 'Results', 'marketbasketanalysis' ) . '</h3>';

		echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1em;margin:1em 0;">';
		$this->render_card(
			__( 'Lift (treatment vs control)', 'marketbasketanalysis' ),
			null === $lift
				? __( 'n/a', 'marketbasketanalysis' )
				: sprintf( '%s%.1f%%', $lift['lift_pct'] >= 0 ? '+' : '', $lift['lift_pct'] ),
			null === $lift
				? __( 'Not enough data yet', 'marketbasketanalysis' )
				: sprintf(
					/* translators: 1: lower CI bound, 2: upper CI bound, 3: significance label */
					__( '95%% CI: %1$.1f%% to %2$.1f%%, %3$s', 'marketbasketanalysis' ),
					$lift['lower_pct'],
					$lift['upper_pct'],
					$lift['significant'] ? __( 'significant', 'marketbasketanalysis' ) : __( 'not significant', 'marketbasketanalysis' )
				)
		);
		$this->render_card(
			__( 'AOV delta (treatment - control)', 'marketbasketanalysis' ),
			null === $aov
				? __( 'n/a', 'marketbasketanalysis' )
				: sprintf( '%s%.2f', $aov['aov_delta'] >= 0 ? '+' : '', $aov['aov_delta'] ),
			null === $aov
				? __( 'Need 2+ conversions per arm', 'marketbasketanalysis' )
				: sprintf(
					/* translators: 1: lower delta, 2: upper delta, 3: significance label */
					__( '95%% CI: %1$.2f to %2$.2f, %3$s', 'marketbasketanalysis' ),
					$aov['lower_delta'],
					$aov['upper_delta'],
					$aov['significant'] ? __( 'significant', 'marketbasketanalysis' ) : __( 'not significant', 'marketbasketanalysis' )
				)
		);
		echo '</div>';

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Arm', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Meaning', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Impressions', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Conversions', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Conversion rate', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'AOV', 'marketbasketanalysis' ) . '</th>';
		echo '<th>' . esc_html__( 'Revenue', 'marketbasketanalysis' ) . '</th>';
		echo '</tr></thead><tbody>';
		$surface_meta = Catalog::meta( (string) $exp['surface'] );
		foreach ( $arms as $row ) {
			$is_treatment = Analytics::ARM_TREATMENT === $row['arm'];
			$meaning      = $is_treatment ? $surface_meta['treatment_meaning'] : $surface_meta['control_meaning'];
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$d</td><td>%4$d</td><td>%5$.2f%%</td><td>%6$.2f</td><td>%7$.2f</td></tr>',
				esc_html( $is_treatment ? __( 'Treatment', 'marketbasketanalysis' ) : __( 'Control', 'marketbasketanalysis' ) ),
				esc_html( $this->arm_meaning_label( $meaning ) ),
				(int) $row['impressions'],
				(int) $row['conversions'],
				(float) ( ( (float) $row['conversion_rate'] ) * 100.0 ),
				(float) $row['aov'],
				(float) $row['revenue']
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * @param array<string, mixed> $exp
	 */
	private function render_detail_controls( array $exp ): void {
		echo '<h3>' . esc_html__( 'Controls', 'marketbasketanalysis' ) . '</h3>';
		echo '<p>' . wp_kses( $this->lifecycle_buttons( $exp ), Kses::allowed() ) . '</p>';

		// Inline split editor.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:1em;">';
		echo '<input type="hidden" name="action" value="mbawoo_experiment_action" />';
		echo '<input type="hidden" name="experiment_action" value="split" />';
		printf( '<input type="hidden" name="experiment_id" value="%d" />', (int) $exp['experiment_id'] );
		wp_nonce_field( self::NONCE_ACTION );
		echo '<label>' . esc_html__( 'Treatment traffic split (%):', 'marketbasketanalysis' ) . ' ';
		printf(
			'<input type="number" name="traffic_split_pct" min="0" max="100" step="1" value="%d" />',
			(int) $exp['traffic_split_pct']
		);
		echo '</label> <button type="submit" class="button">' . esc_html__( 'Update split', 'marketbasketanalysis' ) . '</button>';
		echo '</form>';
	}

	private function render_card( string $title, string $value, string $subtitle ): void {
		printf(
			'<div class="card" style="margin:0;padding:1em 1.25em;max-width:none;">'
			. '<div style="color:#646970;font-size:12px;text-transform:uppercase;letter-spacing:0.5px;">%1$s</div>'
			. '<div style="font-size:22px;font-weight:600;color:#1d2327;margin-top:6px;">%2$s</div>'
			. '<div style="color:#646970;font-size:12px;margin-top:6px;">%3$s</div>'
			. '</div>',
			esc_html( $title ),
			esc_html( $value ),
			esc_html( $subtitle )
		);
	}

	// ─── Label helpers (translate the Catalog's English source) ──────

	private function surface_label( string $surface ): string {
		switch ( $surface ) {
			case Catalog::SURFACE_CHECKOUT_BUNDLE:
				return __( 'Checkout bundle', 'marketbasketanalysis' );
			case Catalog::SURFACE_RATIONALE:
				return __( 'AI rationale copy', 'marketbasketanalysis' );
			case Catalog::SURFACE_FBT_RECS:
			default:
				return __( 'FBT recommendations widget', 'marketbasketanalysis' );
		}
	}

	private function goal_label( string $goal ): string {
		switch ( $goal ) {
			case Catalog::GOAL_AOV:
				return __( 'Average order value', 'marketbasketanalysis' );
			case Catalog::GOAL_REVENUE:
				return __( 'Attributed revenue', 'marketbasketanalysis' );
			case Catalog::GOAL_CONVERSION_RATE:
			default:
				return __( 'Conversion rate', 'marketbasketanalysis' );
		}
	}

	private function status_label( string $status ): string {
		switch ( $status ) {
			case Experiment::STATUS_RUNNING:
				return __( 'Running', 'marketbasketanalysis' );
			case Experiment::STATUS_PAUSED:
				return __( 'Paused', 'marketbasketanalysis' );
			case Experiment::STATUS_STOPPED:
				return __( 'Stopped', 'marketbasketanalysis' );
			case Experiment::STATUS_DRAFT:
			default:
				return __( 'Draft', 'marketbasketanalysis' );
		}
	}

	private function arm_meaning_label( string $meaning ): string {
		switch ( $meaning ) {
			case 'Widget hidden (no recommendations shown)':
				return __( 'Widget hidden (no recommendations shown)', 'marketbasketanalysis' );
			case 'Widget shown with recommendations':
				return __( 'Widget shown with recommendations', 'marketbasketanalysis' );
			case 'No checkout bundle pitched':
				return __( 'No checkout bundle pitched', 'marketbasketanalysis' );
			case 'AI checkout bundle pitched':
				return __( 'AI checkout bundle pitched', 'marketbasketanalysis' );
			case 'Recommendation card with no rationale sentence':
				return __( 'Recommendation card with no rationale sentence', 'marketbasketanalysis' );
			case 'Recommendation card with AI rationale sentence':
				return __( 'Recommendation card with AI rationale sentence', 'marketbasketanalysis' );
			default:
				return $meaning;
		}
	}

	// ─── Plumbing ────────────────────────────────────────────────────

	private function guard( bool $is_view = false ): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die(
				$is_view
					? esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' )
					: esc_html__( 'You do not have permission to manage experiments.', 'marketbasketanalysis' )
			);
		}
	}

	/**
	 * @param array<string, int|string> $args
	 */
	private function redirect( array $args ): void {
		$args['page'] = self::SLUG;
		wp_safe_redirect( admin_url( 'admin.php?' . http_build_query( $args ) ) );
		exit;
	}
}
