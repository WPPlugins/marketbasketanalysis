<?php
/**
 * Admin page: in-app feature request form.
 *
 * Lets a store operator send a feature request straight to the MBA
 * team. Submissions post to admin-post (nonced, manage_woocommerce
 * gated), then email brian@48x.ai via wp_mail() with store context
 * attached (store URL, plan/tier, plugin version, page, timestamp) so
 * each request is actionable without a round-trip.
 *
 * Mirrors the BigCommerce app's app.feature-request route. A ticket
 * system replaces the email destination later (only RECIPIENT + the
 * send() transport change).
 *
 * Graceful when mail can't go out: wp_mail() returning false surfaces
 * a friendly "email not configured" notice rather than a fatal.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;


defined( 'ABSPATH' ) || exit;

final class FeatureRequestPage {

	public const SLUG  = 'mbawoo-feature-request';
	public const NONCE = 'mbawoo_feature_request_action';

	/** Where feature requests are delivered. */
	private const RECIPIENT = 'brian@48x.ai';

	/** Human-facing app name used in the subject + body. */
	private const APP_NAME = 'WooCommerce';

	/** Hard cap on the request body, mirroring the BigCommerce route. */
	private const BODY_MAX = 5000;

	/** Minimum body length so blank/accidental submits are rejected. */
	private const BODY_MIN = 5;

	/** Title cap; longer titles are truncated for the subject line. */
	private const TITLE_MAX = 120;

	/**
	 * Suggested categories. Optional; an empty category is allowed and
	 * recorded as "(none)".
	 *
	 * @return array<int, string>
	 */
	private function categories(): array {
		return array(
			__( 'Mining / recommendations', 'marketbasketanalysis' ),
			__( 'Storefront widgets', 'marketbasketanalysis' ),
			__( 'Settings / configuration', 'marketbasketanalysis' ),
			__( 'Reporting / analytics', 'marketbasketanalysis' ),
			__( 'Integrations', 'marketbasketanalysis' ),
			__( 'Other', 'marketbasketanalysis' ),
		);
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 69 );
		add_action( 'admin_post_mbawoo_feature_request', array( $this, 'handle_submit' ) );
	}

	public function register_menu(): void {
		// Ordering is handled centrally by
		// AdminMenu::relocate_mbawoo_submenu() at priority 9999.
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Request a feature', 'marketbasketanalysis' ),
			__( 'MBA: Request a feature', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Handle the posted form: capability + nonce check, validate, email,
	 * then redirect back with a one-shot status flag.
	 */
	public function handle_submit(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to submit a feature request.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE );

		// check_admin_referer() above verifies the nonce one frame up, so
		// the raw reads below are safe; sanitize on input regardless.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$title    = isset( $_POST['fr_title'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['fr_title'] ) ) : '';
		$category = isset( $_POST['fr_category'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['fr_category'] ) ) : '';
		$body     = isset( $_POST['fr_body'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['fr_body'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$title = trim( $title );
		$body  = trim( $body );

		if ( strlen( $body ) < self::BODY_MIN ) {
			$this->redirect_with_status( 'empty' );
			return;
		}
		if ( strlen( $body ) > self::BODY_MAX ) {
			$this->redirect_with_status( 'toolong' );
			return;
		}

		// Title falls back to the first line of the body so the subject
		// is never blank.
		if ( $title === '' ) {
			$title = substr( $body, 0, 60 );
		}
		$title = substr( $title, 0, self::TITLE_MAX );

		$sent = $this->send( $title, $category, $body );


		$this->redirect_with_status( $sent ? 'sent' : 'mailfail' );
	}


	/**
	 * Build + dispatch the email. Returns wp_mail()'s success flag so the
	 * caller can show "email not configured" gracefully.
	 *
	 * An optional `mbawoo_feature_request_email_enabled` filter lets a
	 * deployment hard-disable outbound mail; when it returns false we
	 * report failure without attempting a send.
	 */
	private function send( string $title, string $category, string $body ): bool {
		/**
		 * Allow a deployment to disable feature-request email entirely
		 * (e.g. air-gapped installs). Defaults to enabled.
		 */
		$enabled = (bool) apply_filters( 'mbawoo_feature_request_email_enabled', true );
		if ( ! $enabled ) {
			return false;
		}

		$store_url    = home_url();
		$tier         = $this->plan_label();
		$submitted_at = gmdate( 'c' );
		$category     = $category !== '' ? $category : __( '(none)', 'marketbasketanalysis' );

		$subject = sprintf(
			/* translators: 1: app name, 2: request title */
			__( 'Feature request (%1$s): %2$s', 'marketbasketanalysis' ),
			self::APP_NAME,
			$title
		);

		$lines = array(
			__( 'New WooCommerce feature request', 'marketbasketanalysis' ),
			'',
			sprintf( /* translators: %s: title */ __( 'Title: %s', 'marketbasketanalysis' ), $title ),
			sprintf( /* translators: %s: category */ __( 'Category: %s', 'marketbasketanalysis' ), $category ),
			sprintf( /* translators: %s: store URL */ __( 'Store: %s', 'marketbasketanalysis' ), $store_url ),
			sprintf( /* translators: %s: plan/tier */ __( 'Plan/tier: %s', 'marketbasketanalysis' ), $tier ),
			sprintf( /* translators: %s: app name */ __( 'App: %s', 'marketbasketanalysis' ), self::APP_NAME ),
			sprintf( /* translators: %s: plugin version */ __( 'Plugin version: %s', 'marketbasketanalysis' ), MBAWOO_VERSION ),
			sprintf( /* translators: %s: admin page slug */ __( 'Page: %s', 'marketbasketanalysis' ), self::SLUG ),
			sprintf( /* translators: %s: ISO 8601 timestamp */ __( 'Submitted: %s', 'marketbasketanalysis' ), $submitted_at ),
			'',
			'----------',
			'',
			$body,
		);

		$message = implode( "\n", $lines );

		// wp_mail() returns false when the underlying mailer rejects the
		// send (no transport configured, phpmailer exception, etc.). We
		// surface that to the operator rather than swallowing it.
		return (bool) wp_mail( self::RECIPIENT, $subject, $message );
	}

	/**
	 * Human-readable edition label for the support email.
	 */
	private function plan_label(): string {
		$label = __( 'Free', 'marketbasketanalysis' );
		return $label;
	}

	private function redirect_with_status( string $status ): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::SLUG,
					'fr_status' => $status,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		// Read-only status flag set by our own redirect; no state change,
		// so a nonce is not required to read it.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['fr_status'] ) ? sanitize_key( (string) $_GET['fr_status'] ) : '';

		$action_url = admin_url( 'admin-post.php' );

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'Request a feature', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'Tell us what would make MarketBasketAnalysis better for your store. It goes straight to our team with your store context attached.', 'marketbasketanalysis' ) . '</p>';

		$this->render_notice( $status );

		// On success we keep the form hidden to confirm the submission,
		// matching the BigCommerce route's behavior.
		if ( $status === 'sent' ) {
			echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">'
				. esc_html__( 'Submit another request', 'marketbasketanalysis' ) . '</a></p>';
			echo '</div>';
			return;
		}

		echo '<form method="post" action="' . esc_url( $action_url ) . '">';
		echo '<input type="hidden" name="action" value="mbawoo_feature_request">';
		wp_nonce_field( self::NONCE );

		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="mbawoo_fr_title">'
			. esc_html__( 'Title (optional)', 'marketbasketanalysis' )
			. '</label></th><td>';
		echo '<input type="text" id="mbawoo_fr_title" name="fr_title" class="regular-text" maxlength="'
			. esc_attr( (string) self::TITLE_MAX ) . '" placeholder="'
			. esc_attr__( 'Short summary', 'marketbasketanalysis' ) . '">';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="mbawoo_fr_category">'
			. esc_html__( 'Category', 'marketbasketanalysis' )
			. '</label></th><td>';
		echo '<select id="mbawoo_fr_category" name="fr_category">';
		echo '<option value="">' . esc_html__( '(none)', 'marketbasketanalysis' ) . '</option>';
		foreach ( $this->categories() as $cat ) {
			echo '<option value="' . esc_attr( $cat ) . '">' . esc_html( $cat ) . '</option>';
		}
		echo '</select>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="mbawoo_fr_body">'
			. esc_html__( 'What would you like?', 'marketbasketanalysis' )
			. '</label></th><td>';
		echo '<textarea id="mbawoo_fr_body" name="fr_body" rows="6" class="large-text" required maxlength="'
			. esc_attr( (string) self::BODY_MAX ) . '" placeholder="'
			. esc_attr__( 'Describe the feature or improvement you would like to see.', 'marketbasketanalysis' )
			. '"></textarea>';
		echo '<p class="description">'
			. esc_html(
				sprintf(
					/* translators: %d: maximum characters */
					__( 'Up to %d characters.', 'marketbasketanalysis' ),
					self::BODY_MAX
				)
			)
			. '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';

		submit_button( __( 'Send request', 'marketbasketanalysis' ) );
		echo '</form>';
		echo '</div>';
	}

	private function render_notice( string $status ): void {
		switch ( $status ) {
			case 'sent':
				echo '<div class="notice notice-success"><p>'
					. esc_html__( 'Thanks. Your feature request was sent to our team.', 'marketbasketanalysis' )
					. '</p></div>';
				break;
			case 'empty':
				echo '<div class="notice notice-error"><p>'
					. esc_html__( 'Please describe the feature request (a few words at least).', 'marketbasketanalysis' )
					. '</p></div>';
				break;
			case 'toolong':
				echo '<div class="notice notice-error"><p>'
					. esc_html__( 'That is a bit long; please keep it under 5000 characters.', 'marketbasketanalysis' )
					. '</p></div>';
				break;
			case 'mailfail':
				echo '<div class="notice notice-warning"><p>'
					. esc_html__( 'Email is not configured on this site, so the request was not sent. Please contact support directly at brian@48x.ai.', 'marketbasketanalysis' )
					. '</p></div>';
				break;
		}
	}
}
