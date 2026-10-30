<?php
/**
 * Admin page: autonomous-agent approval queue.
 *
 * Lists the drafts the autonomous-merchandising agent has produced
 * and provides Approve / Reject buttons + a settings block (enable,
 * frequency, autonomy level, retention window).
 *
 * Hangs off the existing MBA submenu (parent = WooCommerce, matches
 * AdminMenu::relocate_mbawoo_submenu()'s expected slug prefix).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Repository\AgentApprovalRepository;
use MarketBasketAnalysis\WooCommerce\Service\Agent\AutonomousAgent;
use MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlan;

defined( 'ABSPATH' ) || exit;

final class AgentApprovalQueuePage {

	public const SLUG          = 'mbawoo-agent-queue';
	public const NONCE_ACTION  = 'mbawoo_agent_queue_action';
	public const NONCE_SETTING = 'mbawoo_agent_settings';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 66 );
		add_action( 'admin_post_mbawoo_agent_decision', array( $this, 'handle_decision' ) );
		add_action( 'admin_post_mbawoo_agent_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_mbawoo_agent_run_now', array( $this, 'handle_run_now' ) );
	}

	public function register_menu(): void {
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Agent Queue', 'marketbasketanalysis' ),
			__( 'MBA: Agent Queue', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function handle_decision(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE_ACTION );

		global $wpdb;
		$repo        = new AgentApprovalRepository( $wpdb );
		$approval_id = isset( $_POST['approval_id'] ) ? (int) $_POST['approval_id'] : 0;
		$decision    = isset( $_POST['decision'] ) ? sanitize_text_field( wp_unslash( $_POST['decision'] ) ) : '';
		$user_id     = (int) get_current_user_id();

		if ( $approval_id > 0 ) {
			if ( $decision === 'approve' ) {
				$repo->approve( $approval_id, $user_id );
				do_action( 'mbawoo_reports_agent_approved', $approval_id, $user_id );
			} elseif ( $decision === 'reject' ) {
				$repo->reject( $approval_id, $user_id );
				do_action( 'mbawoo_reports_agent_rejected', $approval_id, $user_id );
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	public function handle_save_settings(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE_SETTING );

		$enabled   = isset( $_POST['agent_enabled'] ) ? 'yes' : 'no';
		$level     = isset( $_POST['agent_autonomy'] ) ? sanitize_text_field( wp_unslash( $_POST['agent_autonomy'] ) ) : AutonomousAgent::LEVEL_ASSISTED;
		$freq      = isset( $_POST['agent_frequency'] ) ? sanitize_text_field( wp_unslash( $_POST['agent_frequency'] ) ) : AutonomousAgent::FREQ_DAILY;
		$retention = isset( $_POST['agent_retention_days'] ) ? max( 1, (int) $_POST['agent_retention_days'] ) : 14;

		$allowed_levels = array( AutonomousAgent::LEVEL_MANUAL, AutonomousAgent::LEVEL_ASSISTED, AutonomousAgent::LEVEL_AUTONOMOUS );
		if ( ! in_array( $level, $allowed_levels, true ) ) {
			$level = AutonomousAgent::LEVEL_ASSISTED;
		}
		$allowed_freq = array( AutonomousAgent::FREQ_HOURLY, AutonomousAgent::FREQ_TWICE_DAILY, AutonomousAgent::FREQ_DAILY, AutonomousAgent::FREQ_WEEKLY );
		if ( ! in_array( $freq, $allowed_freq, true ) ) {
			$freq = AutonomousAgent::FREQ_DAILY;
		}

		update_option( AutonomousAgent::OPT_ENABLED, $enabled );
		update_option( AutonomousAgent::OPT_AUTONOMY_LEVEL, $level );
		update_option( AutonomousAgent::OPT_FREQUENCY, $freq );
		update_option( AutonomousAgent::OPT_RETENTION_DAYS, $retention );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&saved=1' ) );
		exit;
	}

	public function handle_run_now(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE_SETTING );
		global $wpdb;
		$agent = new AutonomousAgent( new WeeklyPlan( $wpdb ), new AgentApprovalRepository( $wpdb ) );
		$agent->tick();
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&ran=1' ) );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			return;
		}

		global $wpdb;
		$repo   = new AgentApprovalRepository( $wpdb );
		$queued = $repo->list_by_status( \MarketBasketAnalysis\WooCommerce\Database\AgentApprovalTable::STATUS_QUEUED, 100 );
		$recent = $repo->list_by_status( \MarketBasketAnalysis\WooCommerce\Database\AgentApprovalTable::STATUS_APPROVED, 25 );
		$counts = $repo->counts_by_status();

		$enabled   = AutonomousAgent::is_enabled();
		$level     = AutonomousAgent::autonomy_level();
		$freq      = AutonomousAgent::frequency();
		$retention = (int) get_option( AutonomousAgent::OPT_RETENTION_DAYS, 14 );

		$page_slug  = self::SLUG;
		$action_url = admin_url( 'admin-post.php' );

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MBA Agent Approval Queue', 'marketbasketanalysis' ) . '</h1>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'marketbasketanalysis' ) . '</p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
		if ( isset( $_GET['ran'] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Agent planner pass completed.', 'marketbasketanalysis' ) . '</p></div>';
		}

		$nav_sections = array(
			array(
				'id'    => 'mbawoo-section-agent-settings',
				'label' => __( 'Settings', 'marketbasketanalysis' ),
			),
			array(
				'id'    => 'mbawoo-section-queued-drafts',
				'label' => __( 'Queued drafts', 'marketbasketanalysis' ),
			),
			array(
				'id'    => 'mbawoo-section-recently-approved',
				'label' => __( 'Recently approved', 'marketbasketanalysis' ),
			),
		);
		echo wp_kses( SectionNav::render( $nav_sections ), Kses::allowed() );

		echo '<h2 id="mbawoo-section-agent-settings" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">' . esc_html__( 'Settings', 'marketbasketanalysis' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( $action_url ) . '">';
		echo '<input type="hidden" name="action" value="mbawoo_agent_save_settings">';
		wp_nonce_field( self::NONCE_SETTING );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th><label for="agent_enabled">' . esc_html__( 'Enabled', 'marketbasketanalysis' ) . '</label></th>';
		echo '<td><input type="checkbox" name="agent_enabled" id="agent_enabled" value="1"' . checked( $enabled, true, false ) . '></td></tr>';
		echo '<tr><th><label for="agent_autonomy">' . esc_html__( 'Autonomy level', 'marketbasketanalysis' ) . '</label></th><td>';
		echo '<select name="agent_autonomy" id="agent_autonomy">';
		foreach ( array( AutonomousAgent::LEVEL_MANUAL, AutonomousAgent::LEVEL_ASSISTED, AutonomousAgent::LEVEL_AUTONOMOUS ) as $opt ) {
			echo '<option value="' . esc_attr( $opt ) . '"' . selected( $level, $opt, false ) . '>' . esc_html( ucfirst( $opt ) ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th><label for="agent_frequency">' . esc_html__( 'Frequency', 'marketbasketanalysis' ) . '</label></th><td>';
		echo '<select name="agent_frequency" id="agent_frequency">';
		foreach ( array(
			AutonomousAgent::FREQ_HOURLY      => 'Hourly',
			AutonomousAgent::FREQ_TWICE_DAILY => 'Twice daily',
			AutonomousAgent::FREQ_DAILY       => 'Daily',
			AutonomousAgent::FREQ_WEEKLY      => 'Weekly',
		) as $val => $label ) {
			echo '<option value="' . esc_attr( $val ) . '"' . selected( $freq, $val, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th><label for="agent_retention_days">' . esc_html__( 'Retention (days)', 'marketbasketanalysis' ) . '</label></th>';
		echo '<td><input type="number" min="1" max="365" name="agent_retention_days" id="agent_retention_days" value="' . esc_attr( (string) $retention ) . '"></td></tr>';
		echo '</tbody></table>';
		echo '<p class="submit">';
		submit_button( __( 'Save settings', 'marketbasketanalysis' ), 'primary', 'submit', false );
		echo '</p>';
		echo '</form>';

		echo '<form method="post" action="' . esc_url( $action_url ) . '" style="margin-top:1em">';
		echo '<input type="hidden" name="action" value="mbawoo_agent_run_now">';
		wp_nonce_field( self::NONCE_SETTING );
		submit_button( __( 'Run agent now', 'marketbasketanalysis' ), 'secondary', 'submit', false );
		echo '</form>';

		echo '<p>' . esc_html(
			sprintf(
				/* translators: %1$d queued; %2$d approved; %3$d rejected; %4$d expired */
				__( 'Queue: %1$d queued · %2$d approved · %3$d rejected · %4$d expired', 'marketbasketanalysis' ),
				(int) ( $counts[ \MarketBasketAnalysis\WooCommerce\Database\AgentApprovalTable::STATUS_QUEUED ] ?? 0 ),
				(int) ( $counts[ \MarketBasketAnalysis\WooCommerce\Database\AgentApprovalTable::STATUS_APPROVED ] ?? 0 ),
				(int) ( $counts[ \MarketBasketAnalysis\WooCommerce\Database\AgentApprovalTable::STATUS_REJECTED ] ?? 0 ),
				(int) ( $counts[ \MarketBasketAnalysis\WooCommerce\Database\AgentApprovalTable::STATUS_EXPIRED ] ?? 0 )
			)
		) . '</p>';

		echo '<h2 id="mbawoo-section-queued-drafts" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">' . esc_html__( 'Queued drafts', 'marketbasketanalysis' ) . '</h2>';
		if ( $queued === array() ) {
			echo '<p>' . esc_html__( 'No drafts pending. Enable the agent or run it manually to populate the queue.', 'marketbasketanalysis' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr>';
			echo '<th>' . esc_html__( 'Headline', 'marketbasketanalysis' ) . '</th>';
			echo '<th>' . esc_html__( 'Type', 'marketbasketanalysis' ) . '</th>';
			echo '<th>' . esc_html__( 'Priority', 'marketbasketanalysis' ) . '</th>';
			echo '<th>' . esc_html__( 'Rationale', 'marketbasketanalysis' ) . '</th>';
			echo '<th>' . esc_html__( 'Created', 'marketbasketanalysis' ) . '</th>';
			echo '<th>' . esc_html__( 'Actions', 'marketbasketanalysis' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $queued as $row ) {
				echo '<tr>';
				echo '<td>' . esc_html( (string) ( $row['headline'] ?? '' ) ) . '</td>';
				echo '<td><code>' . esc_html( (string) ( $row['action_type'] ?? '' ) ) . '</code></td>';
				echo '<td>' . esc_html( (string) ( $row['priority'] ?? '' ) ) . '</td>';
				echo '<td>' . esc_html( (string) ( $row['rationale'] ?? '' ) ) . '</td>';
				echo '<td>' . esc_html( (string) ( $row['created_at'] ?? '' ) ) . '</td>';
				echo '<td>';
				$this->render_decision_form( (int) $row['approval_id'], 'approve', $action_url, __( 'Approve', 'marketbasketanalysis' ) );
				echo ' ';
				$this->render_decision_form( (int) $row['approval_id'], 'reject', $action_url, __( 'Reject', 'marketbasketanalysis' ) );
				echo '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2 id="mbawoo-section-recently-approved" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">' . esc_html__( 'Recently approved', 'marketbasketanalysis' ) . '</h2>';
		if ( $recent === array() ) {
			echo '<p>' . esc_html__( 'No approvals yet.', 'marketbasketanalysis' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr>';
			echo '<th>' . esc_html__( 'Headline', 'marketbasketanalysis' ) . '</th>';
			echo '<th>' . esc_html__( 'Decided at', 'marketbasketanalysis' ) . '</th>';
			echo '<th>' . esc_html__( 'Decided by', 'marketbasketanalysis' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $recent as $row ) {
				echo '<tr>';
				echo '<td>' . esc_html( (string) ( $row['headline'] ?? '' ) ) . '</td>';
				echo '<td>' . esc_html( (string) ( $row['decided_at'] ?? '' ) ) . '</td>';
				echo '<td>' . esc_html( (string) ( $row['decided_by'] ?? '' ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		echo '</div>';
	}

	private function render_decision_form( int $approval_id, string $decision, string $action_url, string $label ): void {
		echo '<form method="post" action="' . esc_url( $action_url ) . '" style="display:inline">';
		echo '<input type="hidden" name="action" value="mbawoo_agent_decision">';
		echo '<input type="hidden" name="approval_id" value="' . esc_attr( (string) $approval_id ) . '">';
		echo '<input type="hidden" name="decision" value="' . esc_attr( $decision ) . '">';
		wp_nonce_field( self::NONCE_ACTION );
		echo '<button type="submit" class="button">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}
}
