<?php
/**
 * Onboarding hub opt-in for the setup tips emails.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin\Onboarding;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Admin\AdminMenu;
use MarketBasketAnalysis\WooCommerce\Admin\OnboardingHub;
use MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence;

/**
 * The "Email me setup tips for the first week" checkbox on the first
 * onboarding step. It is unchecked by default, and nothing is emailed
 * until the merchant ticks it and saves: the form posts to admin-post.php
 * (nonce + manage_woocommerce), and the handler calls
 * PostInstallSequence::opt_in() or ::opt_out(). The same option is also
 * editable from the Settings page, Notifications tab.
 */
final class SetupTipsOptIn {

	/** admin-post action name. */
	public const ACTION = 'mbawoo_setup_tips_opt_in';

	/** Nonce action for the form. */
	public const NONCE = 'mbawoo_setup_tips_opt_in_nonce';

	/** Checkbox field name. */
	public const FIELD = 'mbawoo_setup_tips';

	public function register_hooks(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Save the checkbox: checked opts in (welcome now, three follow-ups
	 * over the week), unchecked opts out. Then back to the hub.
	 */
	public function handle(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE );

		$checked = isset( $_POST[ self::FIELD ] ) && 'yes' === sanitize_key( wp_unslash( (string) $_POST[ self::FIELD ] ) );
		if ( $checked ) {
			PostInstallSequence::opt_in();
		} else {
			PostInstallSequence::opt_out();
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => OnboardingHub::SLUG,
					'mbawoo_tips' => $checked ? 'on' : 'off',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/** Print the opt-in form. The checkbox reflects the saved choice (off by default). */
	public function render(): void {
		$opted_in = PostInstallSequence::is_opted_in();
		$id       = 'mbawoo-setup-tips-opt-in';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mbawoo-setup-tips-opt-in" style="margin-top:1.25em;padding:0.75em 1em;background:#f6f7f7;border-radius:4px;display:flex;align-items:center;gap:0.75em;flex-wrap:wrap;">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<label for="' . esc_attr( $id ) . '" style="display:flex;align-items:center;gap:0.5em;">';
		echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD ) . '" value="yes"';
		checked( $opted_in );
		echo ' />';
		echo esc_html__( 'Email me setup tips for the first week', 'marketbasketanalysis' );
		echo '</label>';
		echo '<button type="submit" class="button">' . esc_html__( 'Save', 'marketbasketanalysis' ) . '</button>';
		echo '<span style="color:#646970;font-size:13px;flex-basis:100%;">';
		if ( $opted_in ) {
			echo esc_html(
				sprintf(
					/* translators: %s: email address the setup tips go to. */
					__( 'Setup tips are on and go to %s. Every email has a one-click unsubscribe link.', 'marketbasketanalysis' ),
					(string) get_option( PostInstallSequence::OPT_ADMIN_EMAIL, '' )
				)
			);
		} else {
			echo esc_html__( 'Four short emails to your address: one now, then after 1, 3, and 7 days. Off unless you check the box.', 'marketbasketanalysis' );
		}
		echo '</span>';
		echo '</form>';
	}
}
