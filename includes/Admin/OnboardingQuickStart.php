<?php
/**
 * First-run "Quick Start" panel rendered at the top of the MBA
 * Overview page. Walks new merchants through the three steps that get
 * them from a fresh install to live recommendations on their PDP.
 *
 * The panel hides itself when EITHER:
 *   - the merchant explicitly dismissed it (per-user-meta flag), OR
 *   - the data shows they've already finished the journey (one
 *     completed mining job AND at least one active opportunity).
 *
 * Dismissal is per-WP-user, not site-wide. The merchant who installed
 * MBA might be a different user than the store owner who eventually
 * runs the mining job, and we want each operator to see the guidance
 * exactly once.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

final class OnboardingQuickStart {

	public const NONCE       = 'mbawoo_dismiss_onboarding_nonce';
	public const META_KEY    = 'mbawoo_onboarding_dismissed';
	public const POST_ACTION = 'mbawoo_dismiss_onboarding';

	public function register_hooks(): void {
		add_action( 'admin_post_' . self::POST_ACTION, array( $this, 'handle_dismiss' ) );
	}

	public function handle_dismiss(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE );

		update_user_meta( get_current_user_id(), self::META_KEY, '1' );

		// Bounce back to the Overview. wp_safe_redirect rejects
		// off-site URLs so we don't have to manually validate.
		wp_safe_redirect( admin_url( 'admin.php?page=' . AdminMenu::SLUG_ROOT ) );
		exit;
	}

	/**
	 * Render the panel. Caller has already verified capability for
	 * the page itself; we re-check on dismiss only.
	 *
	 * @param bool $has_completed_job  whether a completed mining job exists
	 * @param int  $active_opps        count of opportunities not dismissed
	 * @param bool $llm_key_configured whether the merchant's BYO LLM key
	 *                                 is set. When false, an extra
	 *                                 "set up your AI provider key" step
	 *                                 is shown. Computed by the caller via
	 *                                 the canonical
	 *                                 AiClientFactory::is_configured()
	 *                                 check so onboarding and the Weekly
	 *                                 Plan agree.
	 */
	public function render( bool $has_completed_job, int $active_opps, bool $llm_key_configured = true ): void {
		if ( $this->should_hide( $has_completed_job, $active_opps ) ) {
			return;
		}

		$step1_done = $has_completed_job;
		$step2_done = $has_completed_job && $active_opps > 0;

		// Optional LLM-key step. Inserted only when the key is missing,
		// after the two data steps (mining + opportunities) and before
		// the storefront-embed step, so the merchant has a plan to act on
		// once they have configured the key. It is "done" exactly when
		// the key is configured (which, when shown, it is not).
		$show_llm_step = ! $llm_key_configured;

		// Progress reflects only the always-present data steps, so the
		// bar reads consistently whether or not the LLM step appears.
		$progress = $step2_done ? 66 : ( $step1_done ? 33 : 0 );

		$dismiss_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::POST_ACTION ),
			self::NONCE
		);

		$mining_url   = admin_url( 'admin.php?page=' . JobsPage::SLUG );
		$opps_url     = admin_url( 'admin.php?page=' . OpportunitiesPage::SLUG );
		$settings_url = LlmKeyWalkthrough::settings_url();
		$docs_pdp_url = 'https://www.marketbasketanalysis.com/docs/woocommerce#frequently-bought-together-block';
		$help_url     = 'https://www.marketbasketanalysis.com/docs/woocommerce';

		// Build the ordered step list first so the numbers stay correct
		// regardless of whether the optional LLM step is present.
		$step_n = 0;

		?>
		<div class="card mbawoo-quickstart" style="padding:1.5em 1.75em;margin:1em 0 1.5em;max-width:none;">
			<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1em;">
				<div>
					<div style="display:flex;align-items:center;gap:0.5em;">
						<h2 style="margin:0;font-size:18px;"><?php esc_html_e( 'Quick start', 'marketbasketanalysis' ); ?></h2>
						<span style="display:inline-block;padding:2px 8px;background:#e7f5ea;color:#00641d;border-radius:999px;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:0.04em;"><?php esc_html_e( 'Setup', 'marketbasketanalysis' ); ?></span>
					</div>
					<p style="margin:0.5em 0 0;color:#646970;">
						<?php
						esc_html_e( 'Three steps from a fresh install to live cross-sells on your storefront.', 'marketbasketanalysis' );
						echo ' ';
						echo wp_kses( Help::link( Help::CAMPAIGN_ONBOARDING, __( 'Quick start guide', 'marketbasketanalysis' ) ), Kses::allowed() );
						?>
					</p>
				</div>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" style="color:#646970;text-decoration:none;font-size:13px;">
					<?php esc_html_e( 'Dismiss', 'marketbasketanalysis' ); ?>
				</a>
			</div>

			<div style="margin:1em 0 1.5em;height:6px;background:#f0f0f1;border-radius:3px;overflow:hidden;">
				<div style="width:<?php echo (int) $progress; ?>%;height:100%;background:#008c11;transition:width 0.3s ease;"></div>
			</div>

			<div style="display:flex;flex-direction:column;gap:1em;">
				<?php
				$this->render_step(
					++$step_n,
					__( 'Run your first mining job', 'marketbasketanalysis' ),
					__( 'We scan your last 90 days of orders and surface co-purchase rules ranked by support, confidence, and lift.', 'marketbasketanalysis' ),
					$step1_done,
					false,
					$step1_done ? null : array(
						'label'   => __( 'Run analysis', 'marketbasketanalysis' ),
						'url'     => $mining_url,
						'primary' => true,
					)
				);
				$this->render_step(
					++$step_n,
					__( 'Review your top opportunities', 'marketbasketanalysis' ),
					__( 'Each opportunity is a co-purchase pair ranked by profit lift. Inspect the rule and approve the ones you want to surface to shoppers.', 'marketbasketanalysis' ),
					$step2_done,
					! $step1_done,
					$step1_done ? array(
						'label'   => __( 'View opportunities', 'marketbasketanalysis' ),
						'url'     => $opps_url,
						'primary' => ! $step2_done,
					) : null
				);
				if ( $show_llm_step ) {
					$this->render_step(
						++$step_n,
						__( 'Set up your AI provider key', 'marketbasketanalysis' ),
						__( 'Your weekly plan is written by an AI model using your own Anthropic or OpenAI key, so your data and spend stay yours. Get a key from the provider, then paste it into Settings, on the AI tab under "Advanced: Use your own AI key instead", and Save.', 'marketbasketanalysis' ),
						false,
						! $step2_done,
						array(
							'label'   => __( 'Open Settings', 'marketbasketanalysis' ),
							'url'     => $settings_url,
							'primary' => $step2_done,
						)
					);
				}
				$this->render_step(
					++$step_n,
					__( 'Add the Frequently Bought Together block to your PDP', 'marketbasketanalysis' ),
					__( 'Drop the Gutenberg block on your single-product template (or wire the shortcode in classic themes). Recommendations render server-side, no JS bloat.', 'marketbasketanalysis' ),
					false,
					! $step2_done,
					$step2_done ? array(
						'label'   => __( 'Open setup guide', 'marketbasketanalysis' ),
						'url'     => $docs_pdp_url,
						'primary' => true,
					) : null
				);
				?>
			</div>

			<p style="margin:1.25em 0 0;color:#646970;font-size:13px;">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %1$s: link to quick start docs, %2$s: link to help center */
						esc_html__( 'New to MBA? Read the %1$s or browse the %2$s.', 'marketbasketanalysis' ),
						'<a href="https://www.marketbasketanalysis.com/docs/woocommerce" target="_blank" rel="noopener">' . esc_html__( 'WooCommerce quick start', 'marketbasketanalysis' ) . '</a>',
						'<a href="' . esc_url( $help_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'help center', 'marketbasketanalysis' ) . '</a>'
					),
					Kses::allowed()
				);
				?>
			</p>
		</div>
		<?php
	}

	private function should_hide( bool $has_completed_job, int $active_opps ): bool {
		$user_dismissed = '1' === get_user_meta( get_current_user_id(), self::META_KEY, true );
		if ( $user_dismissed ) {
			return true;
		}
		// Auto-graduate once the merchant has run mining AND seen
		// real opportunities surface. We don't have a "block embedded
		// on PDP" signal here (theme integration is out-of-band), so
		// this is the strongest derivable graduation condition.
		return $has_completed_job && $active_opps > 0;
	}

	/**
	 * @param int                                                                       $n
	 * @param string                                                                    $title
	 * @param string                                                                    $body
	 * @param bool                                                                      $done
	 * @param bool                                                                      $locked
	 * @param array{ label: string, url: string, primary: bool }|null                   $cta
	 */
	private function render_step( int $n, string $title, string $body, bool $done, bool $locked, ?array $cta ): void {
		$badge_bg    = $done ? '#008c11' : ( $locked ? '#dcdcde' : '#1d2327' );
		$badge_color = ( $locked && ! $done ) ? '#646970' : '#fff';
		$title_color = ( $locked && ! $done ) ? '#646970' : '#1d2327';

		echo '<div style="display:flex;gap:1em;align-items:flex-start;">';

		printf(
			'<span aria-hidden="true" style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:50%%;background:%s;color:%s;font-weight:700;font-size:13px;flex-shrink:0;">%s</span>',
			esc_attr( $badge_bg ),
			esc_attr( $badge_color ),
			esc_html( $done ? '&#10003;' : (string) (int) $n )
		);

		echo '<div style="flex:1;">';
		printf(
			'<div style="font-size:14px;font-weight:600;color:%s;margin-bottom:0.25em;">%s</div>',
			esc_attr( $title_color ),
			esc_html( $title )
		);
		echo '<div style="color:#646970;font-size:13px;line-height:1.5;">' . esc_html( $body ) . '</div>';

		if ( null !== $cta ) {
			printf(
				'<p style="margin:0.75em 0 0;"><a href="%s" class="button %s">%s</a></p>',
				esc_url( $cta['url'] ),
				esc_attr( $cta['primary'] ? 'button-primary' : '' ),
				esc_html( $cta['label'] )
			);
		}

		echo '</div></div>';
	}
}
