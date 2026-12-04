<?php
/**
 * Shared "set up your LLM provider key" walkthrough.
 *
 * Rendered in two places so the merchant sees the same friendly,
 * step-by-step guidance whether they land on the Weekly Plan with no
 * key configured, or are still inside the first-run onboarding:
 *
 *   - {@see WeeklyPlanPage}: shown prominently in place of the generic
 *     "no plan available" fallback when the BYO LLM key is missing.
 *   - {@see OnboardingHub}: shown inside the merged "run" opener (the
 *     optional AI pairing card and the low-order fork's "Use AI to
 *     suggest bundles" choice) in the resumable setup hub.
 *
 * Detection of "is the key configured" is NOT done here. The caller's
 * loader computes it once via the canonical
 * {@see \MarketBasketAnalysis\WooCommerce\Ai\AiClientFactory::is_configured()} check and passes
 * the resulting markup decision down. This component is render-only.
 *
 * The provider sign-up links are the providers' own API-keys pages and
 * open in a new tab. The "Open Settings" button deep-links to this
 * plugin's Settings page, AI tab (?tab=ai), which is
 * where the provider select + per-provider key fields live.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

final class LlmKeyWalkthrough {

	/** Provider API-keys pages. Linked from step 2, opened in a new tab. */
	public const ANTHROPIC_KEYS_URL = 'https://console.anthropic.com/settings/keys';
	public const OPENAI_KEYS_URL    = 'https://platform.openai.com/api-keys';

	/**
	 * Deep-link to the AI settings tab. The tab query
	 * var is this platform's anchor mechanism for the AI/LLM section;
	 * there is no in-page DOM anchor, so ?tab=ai is the closest the
	 * settings page exposes.
	 */
	public static function settings_url(): string {
		return admin_url( 'admin.php?page=' . SettingsPage::SLUG . '&tab=ai' );
	}

	/**
	 * Render the walkthrough card.
	 *
	 * @param array{
	 *   heading?: string,
	 *   intro?: string,
	 *   skip_url?: string|null,
	 *   refresh_note?: bool
	 * } $args
	 *   heading      Card title. Defaults to the Weekly-Plan-oriented copy.
	 *   intro        One-line lede under the title. Optional.
	 *   skip_url     When set, renders a secondary "Skip for now" link to
	 *                this URL. Null / omitted hides the control (the
	 *                onboarding flow has its own Dismiss + Skip controls).
	 *   refresh_note When true, step 4 ends with "come back here and
	 *                Refresh" (Weekly Plan). When false, the step reads
	 *                generically so it fits the onboarding context.
	 */
	public static function render( array $args = array() ): void {
		$heading      = isset( $args['heading'] ) && $args['heading'] !== ''
			? (string) $args['heading']
			: __( 'Set up your AI provider key to unlock your weekly plan', 'marketbasketanalysis' );
		$intro        = isset( $args['intro'] ) ? (string) $args['intro'] : '';
		$skip_url     = $args['skip_url'] ?? null;
		$refresh_note = (bool) ( $args['refresh_note'] ?? true );

		$settings_url = self::settings_url();

		// Native WP `.card` (white surface, border, radius, shadow); inline
		// styles add only the WP-accent left border that flags this as a
		// setup/action panel and the roomier padding the card token lacks.
		echo '<div class="card mbawoo-llm-walkthrough" style="border-left:4px solid #2271b1;padding:1.5em 1.75em;margin:1em 0 1.5em;">';

		echo '<h2 style="margin:0 0 0.25em;font-size:18px;color:#1d2327;">' . esc_html( $heading ) . '</h2>';

		if ( $intro !== '' ) {
			echo '<p style="margin:0 0 1em;color:#646970;">' . esc_html( $intro ) . '</p>';
		} else {
			echo '<p style="margin:0 0 1em;color:#646970;">'
				. esc_html__( 'Your weekly plan is written by an AI model using your own provider key, so your data and your spend stay yours. Four quick steps:', 'marketbasketanalysis' )
				. '</p>';
		}

		echo '<ol style="margin:0 0 1.25em;padding-left:1.25em;color:#3c434a;line-height:1.6;">';

		// Step 1: choose a provider.
		echo '<li style="margin-bottom:0.6em;">'
			. esc_html__( 'Choose your AI provider, Anthropic or OpenAI. We use your own key so your data and spend stay yours.', 'marketbasketanalysis' )
			. '</li>';

		// Step 2: get an API key (links open in a new tab).
		echo '<li style="margin-bottom:0.6em;">';
		echo wp_kses(
			sprintf(
				/* translators: 1: Anthropic API keys link, 2: OpenAI API keys link */
				esc_html__( 'Get an API key from that provider: %1$s or %2$s.', 'marketbasketanalysis' ),
				'<a href="' . esc_url( self::ANTHROPIC_KEYS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Anthropic API keys', 'marketbasketanalysis' ) . '</a>',
				'<a href="' . esc_url( self::OPENAI_KEYS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'OpenAI API keys', 'marketbasketanalysis' ) . '</a>'
			),
			Kses::allowed()
		);
		echo '</li>';

		// Step 3: paste it into Settings (deep-link is the primary button below).
		echo '<li style="margin-bottom:0.6em;">'
			. esc_html__( 'Paste it into Settings, on the AI tab under "Advanced: Use your own AI key instead", for the provider you picked.', 'marketbasketanalysis' )
			. '</li>';

		// Step 4: save + refresh / save.
		echo '<li>';
		if ( $refresh_note ) {
			echo esc_html__( 'Save, then come back here and click Refresh.', 'marketbasketanalysis' );
		} else {
			echo esc_html__( 'Save, and your weekly plan starts generating from your store data.', 'marketbasketanalysis' );
		}
		echo '</li>';

		echo '</ol>';

		// Primary CTA: deep-link straight to the AI/LLM settings section.
		echo '<p style="margin:0;display:flex;align-items:center;gap:0.75em;flex-wrap:wrap;">';
		echo '<a class="button button-primary" href="' . esc_url( $settings_url ) . '">'
			. esc_html__( 'Open Settings', 'marketbasketanalysis' )
			. '</a>';

		if ( is_string( $skip_url ) && $skip_url !== '' ) {
			echo '<a href="' . esc_url( $skip_url ) . '" style="color:#646970;text-decoration:none;font-size:13px;">'
				. esc_html__( 'Skip for now', 'marketbasketanalysis' )
				. '</a>';
		}
		echo '</p>';

		echo '</div>';
	}
}
