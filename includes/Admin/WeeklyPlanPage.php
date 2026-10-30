<?php
/**
 * Weekly action plan admin page.
 *
 * Renders the cached plan + a Refresh button. POST handler:
 *   admin_post_mbawoo_refresh_weekly_plan
 *
 * The plan is fetched via the {@see \MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlan}
 * service which transparently regenerates when the cached row is older
 * than 24h. The Refresh button POSTs intent=refresh which forces
 * regeneration even when the cache is still fresh.
 *
 * Output sanitization:
 *   - All title / rationale / cta_label fields come from an LLM and
 *     are escaped with esc_html() before render.
 *   - cta_link is restricted by validate_action() to admin URLs
 *     starting with "admin.php?page=mbawoo-" and built into the final
 *     href via admin_url() + esc_url().
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Ai\AiClientFactory;
use MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlan;

defined( 'ABSPATH' ) || exit;

final class WeeklyPlanPage {

	public const SLUG         = 'mbawoo-weekly-plan';
	public const NONCE_ACTION = 'mbawoo_refresh_weekly_plan';

	/** Skip-for-now control. Session-scoped, per-user, no schema change. */
	public const SKIP_ACTION = 'mbawoo_skip_weekly_plan_walkthrough';
	public const SKIP_NONCE  = 'mbawoo_skip_weekly_plan_walkthrough_nonce';

	/**
	 * Per-user transient that suppresses the LLM-key walkthrough for the
	 * rest of the session. We deliberately use a short-lived transient
	 * (not user-meta) so "Skip for now" means exactly that: the
	 * walkthrough returns on the next session rather than being
	 * permanently dismissed while the key is still missing. Two hours
	 * comfortably covers a single admin session without persisting.
	 */
	private const SKIP_TRANSIENT_PREFIX = 'mbawoo_wp_walkthrough_skipped_';
	private const SKIP_TTL_SECONDS      = 7200;

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 62 );
		add_action( 'admin_post_mbawoo_refresh_weekly_plan', array( $this, 'handle_refresh' ) );
		add_action( 'admin_post_' . self::SKIP_ACTION, array( $this, 'handle_skip_walkthrough' ) );
	}

	public function register_menu(): void {
		// Ordering is handled centrally by AdminMenu::relocate_mbawoo_submenu
		// at priority 9999. We register at 62 so the page appears in
		// the WC submenu before the relocator runs.
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Weekly Plan', 'marketbasketanalysis' ),
			__( 'MBA: Weekly Plan', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Refresh handler. Forces a regeneration of the plan and redirects
	 * back to the page. Authenticated by manage_woocommerce + nonce.
	 */
	public function handle_refresh(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to refresh the weekly plan.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE_ACTION );

		global $wpdb;
		$service = new WeeklyPlan( $wpdb );
		try {
			$service->get_or_generate( true );
			$query_arg = 'refreshed';
		} catch ( \Throwable $e ) {
			$query_arg = 'refresh_failed';
		}

		wp_safe_redirect(
			admin_url( 'admin.php?page=' . self::SLUG . '&status=' . rawurlencode( $query_arg ) )
		);
		exit;
	}

	/**
	 * "Skip for now" handler for the LLM-key walkthrough. Sets a
	 * short-lived per-user transient so the walkthrough is suppressed for
	 * the rest of the session, then bounces back to the page. Does not
	 * block anything: the generic fallback plan stays usable.
	 */
	public function handle_skip_walkthrough(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::SKIP_NONCE );

		set_transient(
			self::SKIP_TRANSIENT_PREFIX . get_current_user_id(),
			'1',
			self::SKIP_TTL_SECONDS
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Whether the current user has skipped the walkthrough this session.
	 */
	private function walkthrough_skipped(): bool {
		return '1' === get_transient( self::SKIP_TRANSIENT_PREFIX . get_current_user_id() );
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		global $wpdb;
		$service = new WeeklyPlan( $wpdb );
		try {
			$result = $service->get_or_generate( false );
		} catch ( \Throwable $e ) {
			$result = array(
				'plan'         => \MarketBasketAnalysis\WooCommerce\Service\Assistant\PromptBuilder::FALLBACK_PLAN,
				'generated_at' => time(),
				'is_fallback'  => true,
			);
		}

		$plan         = is_array( $result['plan'] ?? null ) ? $result['plan'] : array();
		$generated_at = (int) ( $result['generated_at'] ?? 0 );
		$is_fallback  = (bool) ( $result['is_fallback'] ?? false );

		// Root-cause detection: when the merchant has not configured a BYO
		// LLM key, the plan can never be real, so a friendly setup
		// walkthrough is far more useful than the generic fallback notice.
		// Canonical check: the per-tenant LLM client's is_configured(),
		// which reads the selected provider + that provider's key option.
		$llm_key_configured = ( new AiClientFactory() )->is_configured();
		$show_walkthrough   = ! $llm_key_configured && ! $this->walkthrough_skipped();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter; no state change.
		$status = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['status'] ) ) : '';

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MarketBasketAnalysis: Weekly Plan', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'A short list of suggested actions, generated from your recent mining + opportunity data and cached for 24 hours.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_WEEKLY_PLAN, __( 'About the weekly plan', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		if ( $status === 'refreshed' ) {
			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html__( 'Weekly plan refreshed.', 'marketbasketanalysis' )
				. '</p></div>';
		} elseif ( $status === 'refresh_failed' ) {
			echo '<div class="notice notice-error is-dismissible"><p>'
				. esc_html__( 'Refresh failed. Check your LLM provider configuration under Settings.', 'marketbasketanalysis' )
				. '</p></div>';
		}

		// LLM-key setup walkthrough. Shown prominently (above the plan)
		// when the BYO key is missing, with a "Skip for now" that keeps
		// the fallback plan usable. Reuses the shared LlmKeyWalkthrough
		// component so this matches the onboarding step exactly.
		if ( $show_walkthrough ) {
			$skip_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=' . self::SKIP_ACTION ),
				self::SKIP_NONCE
			);
			LlmKeyWalkthrough::render(
				array(
					'skip_url'     => $skip_url,
					'refresh_note' => true,
				)
			);
		}

		// Header card: week_of + Generated <relative time> + Refresh button.
		$week_of = isset( $plan['week_of'] ) ? (string) $plan['week_of'] : '';
		echo '<div class="card" style="padding:1em 1.25em;margin:1em 0;max-width:none;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:1em;">';
		echo '<div>';
		echo '<div style="font-size:18px;font-weight:600;color:#1d2327;">'
			. esc_html__( 'This week\'s action plan', 'marketbasketanalysis' )
			. '</div>';
		echo '<div style="color:#646970;font-size:13px;margin-top:4px;">';
		echo esc_html(
			sprintf(
			/* translators: 1: relative time, 2: week of date */
				__( 'Generated %1$s · week of %2$s', 'marketbasketanalysis' ),
				self::relative_time( $generated_at ),
				$week_of
			)
		);
		echo '</div>';
		echo '</div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;">';
		echo '<input type="hidden" name="action" value="mbawoo_refresh_weekly_plan" />';
		wp_nonce_field( self::NONCE_ACTION );
		echo '<button type="submit" class="button button-primary">'
			. esc_html__( 'Refresh', 'marketbasketanalysis' )
			. '</button>';
		echo '</form>';
		echo '</div>';

		// Generic fallback notice: only when the key IS configured (a
		// transient/parse error). When the key is missing, the
		// walkthrough above is the clearer message and replaces this.
		if ( $is_fallback && $llm_key_configured ) {
			echo '<div class="notice notice-warning"><p>'
				. esc_html__( 'Fallback plan shown. We couldn\'t generate a fresh plan from your store data. Confirm your LLM provider key is set under Settings, then click Refresh to try again.', 'marketbasketanalysis' )
				. '</p></div>';
		}

		$actions = isset( $plan['actions'] ) && is_array( $plan['actions'] ) ? $plan['actions'] : array();
		if ( $actions === array() ) {
			echo '<div class="card" style="padding:1em 1.25em;max-width:none;">';
			echo '<p>' . esc_html__( 'No actions yet. Run a mining job and check back.', 'marketbasketanalysis' ) . '</p>';
			echo '</div>';
			echo '</div>';
			return;
		}

		foreach ( $actions as $idx => $action ) {
			$this->render_action_card( (int) $idx + 1, count( $actions ), is_array( $action ) ? $action : array() );
		}

		echo '</div>';
	}

	/**
	 * Render one action card. All LLM-emitted strings escaped before
	 * being interpolated into the markup.
	 *
	 * @param array<string, mixed> $action
	 */
	private function render_action_card( int $index, int $total, array $action ): void {
		$priority  = isset( $action['priority'] ) ? (string) $action['priority'] : 'low';
		$title     = isset( $action['title'] ) ? (string) $action['title'] : '';
		$rationale = isset( $action['rationale'] ) ? (string) $action['rationale'] : '';
		$cta_label = isset( $action['cta_label'] ) ? (string) $action['cta_label'] : '';
		$cta_link  = isset( $action['cta_link'] ) ? (string) $action['cta_link'] : '';

		[ $badge_bg, $badge_label ] = self::priority_badge( $priority );

		echo '<div class="card" style="padding:1.25em;margin-bottom:1em;max-width:none;">';
		echo '<div style="display:flex;align-items:center;gap:0.5em;margin-bottom:0.75em;">';
		printf(
			'<span style="display:inline-block;padding:2px 10px;border-radius:999px;background:%s;color:#1d2327;font-size:12px;font-weight:600;">%s</span>',
			esc_attr( $badge_bg ),
			esc_html( $badge_label )
		);
		echo '<span style="color:#646970;font-size:12px;">'
			. esc_html(
				sprintf(
				/* translators: 1: current action index, 2: total action count */
					__( 'Action %1$d of %2$d', 'marketbasketanalysis' ),
					$index,
					$total
				)
			)
			. '</span>';
		echo '</div>';
		echo '<h2 style="font-size:18px;margin:0 0 0.5em 0;color:#1d2327;">' . esc_html( $title ) . '</h2>';
		echo '<p style="margin:0 0 1em 0;color:#3c434a;">' . esc_html( $rationale ) . '</p>';
		if ( $cta_label !== '' && $cta_link !== '' ) {
			echo '<a class="button button-primary" href="' . esc_url( admin_url( $cta_link ) ) . '">'
				. esc_html( $cta_label )
				. '</a>';
		}
		echo '</div>';
	}

	/**
	 * Map a priority string to a (background colour, label) pair.
	 * Unknown priorities fall back to the "low" styling.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function priority_badge( string $priority ): array {
		switch ( $priority ) {
			case 'high':
				return array( '#fcecea', __( 'High priority', 'marketbasketanalysis' ) );
			case 'medium':
				return array( '#fcf0d4', __( 'Medium priority', 'marketbasketanalysis' ) );
			default:
				return array( '#e0e6ec', __( 'Low priority', 'marketbasketanalysis' ) );
		}
	}

	/**
	 * Humanise a timestamp as "just now" / "5m ago" / "3d ago".
	 * Coarse buckets, matching the home-dashboard formatter on the
	 * Shopify port so the two surfaces feel consistent.
	 */
	private static function relative_time( int $ts ): string {
		if ( $ts <= 0 ) {
			return __( 'never', 'marketbasketanalysis' );
		}
		$delta = time() - $ts;
		if ( $delta < 60 ) {
			return __( 'just now', 'marketbasketanalysis' );
		}
		if ( $delta < 3600 ) {
			return sprintf(
				/* translators: %d: minutes ago */
				__( '%dm ago', 'marketbasketanalysis' ),
				(int) floor( $delta / 60 )
			);
		}
		if ( $delta < 86400 ) {
			return sprintf(
				/* translators: %d: hours ago */
				__( '%dh ago', 'marketbasketanalysis' ),
				(int) floor( $delta / 3600 )
			);
		}
		$days = (int) floor( $delta / 86400 );
		return sprintf(
			/* translators: %d: days ago */
			__( '%dd ago', 'marketbasketanalysis' ),
			$days
		);
	}
}
