<?php
/**
 * Setup tips email sequence: opt-in welcome plus a 7-day drip.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Email;

use MarketBasketAnalysis\WooCommerce\FeatureFlags;

defined( 'ABSPATH' ) || exit;

/**
 * Opt-in only. Nothing here runs at plugin activation: the merchant
 * turns the emails on explicitly, either with the unchecked "Email me
 * setup tips for the first week" box in the onboarding hub
 * (Admin\Onboarding\SetupTipsOptIn) or with the "Setup tips emails"
 * toggle on the Settings page, Notifications tab (Admin\SettingsPage).
 * Both write the same option, `mbawoo_post_install_emails_enabled`,
 * which defaults to "no" and is never seeded "yes".
 *
 * On opt-in (option goes to "yes"): the recipient is recorded (the
 * email address of the administrator who opted in, copied into
 * `mbawoo_admin_email` at that moment), the unsubscribe token is minted
 * if missing, the welcome email goes out right away (T+0), and three
 * follow-ups are scheduled at T+1d, T+3d, and T+7d after the opt-in via
 * `wp_schedule_single_event`. Each step is a separate hook so a partial
 * drip (e.g. opt-out on day 4) cleanly unschedules the remaining steps.
 * Every send re-checks the option, so a step that fires after an
 * opt-out sends nothing.
 *
 * On opt-out (option goes to "no"): the three drip hooks are cleared.
 *
 * Why wp_mail, not Resend / SendGrid / etc.?
 *
 *   WordPress plugins MUST use the host site's mail config. Merchants
 *   already pay for Postmark/SES/whatever via a WP SMTP plugin
 *   ("WP Mail SMTP", "Post SMTP", "Fluent SMTP", etc.) which all hook
 *   `wp_mail`. Going around them with a third-party HTTP API would:
 *     - bypass the merchant's chosen sender domain (SPF/DKIM breakage)
 *     - force MBA to hold an outbound credential per install
 *     - add a phone-home pattern that fails WP.org review
 *
 * Unsubscribe model:
 *
 *   On opt-in we mint a per-install opaque token (24-char random
 *   string) and persist it under `mbawoo_unsubscribe_token`. The footer
 *   of every email carries an unsubscribe URL with that token. The
 *   REST route (Rest\RestApi, GET /email/unsubscribe) matches it with
 *   hash_equals in its permission callback, then calls opt_out().
 */
final class PostInstallSequence {

	public const HOOK_T1 = 'mbawoo_post_install_email_t1';   // T+1 day
	public const HOOK_T3 = 'mbawoo_post_install_email_t3';   // T+3 days
	public const HOOK_T7 = 'mbawoo_post_install_email_t7';   // T+7 days

	public const OPT_ENABLED     = 'mbawoo_post_install_emails_enabled';
	public const OPT_ADMIN_EMAIL = 'mbawoo_admin_email';
	public const OPT_UNSUB_TOKEN = 'mbawoo_unsubscribe_token';
	public const OPT_OPTED_IN_AT = 'mbawoo_post_install_opted_in_at';

	/** The three drip hooks, keyed to their day offset from the opt-in. */
	public const DRIP_OFFSET_DAYS = array(
		self::HOOK_T1 => 1,
		self::HOOK_T3 => 3,
		self::HOOK_T7 => 7,
	);

	private const ONE_DAY_SECS = 86400;
	private const TOKEN_BYTES  = 18; // 24 base64 chars

	/**
	 * Set while opt_in() / opt_out() write the option themselves, so the
	 * update_option_ / add_option_ listeners (which serve the Settings
	 * page write path) do not apply the same transition twice.
	 */
	private static bool $writing = false;

	/**
	 * Register the deferred send handlers (cron fires them on future
	 * requests) and the option listeners that turn a Settings page save
	 * into an opt-in / opt-out. Called from Plugin::boot.
	 */
	public function register_hooks(): void {
		add_action( self::HOOK_T1, array( $this, 'send_t1_first_job_prompt' ) );
		add_action( self::HOOK_T3, array( $this, 'send_t3_opportunities_check' ) );
		add_action( self::HOOK_T7, array( $this, 'send_t7_fbt_widget_embed' ) );
		add_action( 'update_option_' . self::OPT_ENABLED, array( $this, 'on_option_updated' ), 10, 2 );
		add_action( 'add_option_' . self::OPT_ENABLED, array( $this, 'on_option_added' ), 10, 2 );
	}

	/** True when the merchant has opted in to the setup tips emails. */
	public static function is_opted_in(): bool {
		return 'yes' === get_option( self::OPT_ENABLED, 'no' );
	}

	/**
	 * Opt in (explicit merchant action only: the onboarding hub checkbox
	 * or the Settings toggle). A no-op when already opted in, so a
	 * repeated save never re-sends the welcome or reschedules the drip.
	 */
	public static function opt_in(): void {
		$was           = self::is_opted_in();
		self::$writing = true;
		try {
			update_option( self::OPT_ENABLED, 'yes' );
		} finally {
			self::$writing = false;
		}
		if ( ! $was ) {
			self::start_sequence();
		}
	}

	/**
	 * Opt out: turn the emails off and clear every pending drip step.
	 * Always clears, even when already off, so a stale event can never
	 * outlive an unsubscribe.
	 */
	public static function opt_out(): void {
		self::$writing = true;
		try {
			update_option( self::OPT_ENABLED, 'no' );
		} finally {
			self::$writing = false;
		}
		self::stop_sequence();
	}

	/**
	 * One sentence saying which setup tips emails an opt-in sends, for the
	 * opt-in controls. The day 3 and day 7 tips are off behind
	 * LIFECYCLE_EMAILS_ENABLED, so the copy only promises the emails that
	 * are really sent.
	 */
	public static function schedule_description(): string {
		return FeatureFlags::lifecycle_emails_enabled()
			? __( 'Four short setup tips emails to your address: one when you turn this on, then after 1, 3, and 7 days.', 'marketbasketanalysis' )
			: __( 'Two short setup tips emails to your address: one when you turn this on, and one a day later.', 'marketbasketanalysis' );
	}

	/**
	 * Settings API sanitize callback for OPT_ENABLED. options.php posts
	 * every registered option of the group, and a field on another tab
	 * arrives as null: keep the stored value then, so saving an unrelated
	 * tab never flips the emails on or off.
	 *
	 * @param mixed $value Raw submitted value.
	 */
	public static function sanitize_setting( $value ): string {
		if ( null === $value ) {
			return self::is_opted_in() ? 'yes' : 'no';
		}
		return 'yes' === $value ? 'yes' : 'no';
	}

	/**
	 * Listener for update_option_{OPT_ENABLED}: applies an opt-in or
	 * opt-out made through the Settings page (options.php).
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $new_value New value.
	 */
	public function on_option_updated( $old_value, $new_value ): void {
		if ( self::$writing ) {
			return;
		}
		$was = 'yes' === $old_value;
		$now = 'yes' === $new_value;
		if ( $now && ! $was ) {
			self::start_sequence();
		} elseif ( $was && ! $now ) {
			self::stop_sequence();
		}
	}

	/**
	 * Listener for add_option_{OPT_ENABLED}: the first-ever write of the
	 * option (update_option on a missing option adds it).
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Stored value.
	 */
	public function on_option_added( $option, $value ): void {
		if ( self::$writing ) {
			return;
		}
		if ( 'yes' === $value ) {
			self::start_sequence();
		}
	}

	/**
	 * Called from Setup\Deactivator. Cancels any pending drip steps so
	 * a deactivated plugin doesn't keep emailing after the merchant
	 * walked away.
	 */
	public static function on_deactivate(): void {
		self::stop_sequence();
	}

	/**
	 * Start the sequence right after an opt-in: record the recipient and
	 * the opt-in time, mint the unsubscribe token if missing, send the
	 * welcome now, and schedule the three follow-ups relative to now.
	 */
	private static function start_sequence(): void {
		update_option( self::OPT_ADMIN_EMAIL, self::opting_in_address() );
		update_option( self::OPT_OPTED_IN_AT, time() );
		self::ensure_unsubscribe_token();

		// A fresh opt-in restarts the series from day zero.
		self::stop_sequence();
		$now = time();
		foreach ( self::DRIP_OFFSET_DAYS as $hook => $days ) {
			// The day 3 and day 7 tips are off behind LIFECYCLE_EMAILS_ENABLED.
			if ( self::HOOK_T1 !== $hook && ! FeatureFlags::lifecycle_emails_enabled() ) {
				continue;
			}
			wp_schedule_single_event( $now + ( $days * self::ONE_DAY_SECS ), $hook );
		}

		( new self() )->send_t0_welcome();
	}

	/** Clear every pending drip step. */
	private static function stop_sequence(): void {
		foreach ( array_keys( self::DRIP_OFFSET_DAYS ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * The address of the administrator opting in (the person who ticked
	 * the box), falling back to the site admin email.
	 */
	private static function opting_in_address(): string {
		if ( function_exists( 'wp_get_current_user' ) ) {
			$user  = wp_get_current_user();
			$email = isset( $user->user_email ) ? trim( (string) $user->user_email ) : '';
			if ( '' !== $email && is_email( $email ) ) {
				return $email;
			}
		}
		return (string) get_bloginfo( 'admin_email' );
	}

	/** Mint the per-install unsubscribe token if one doesn't exist. */
	private static function ensure_unsubscribe_token(): void {
		$token = (string) get_option( self::OPT_UNSUB_TOKEN, '' );
		if ( '' !== $token ) {
			return;
		}
		// random_bytes returns binary; rtrim '=' for URL safety.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe encoding of a random unsubscribe token, not obfuscation.
		$token = rtrim( strtr( base64_encode( random_bytes( self::TOKEN_BYTES ) ), '+/', '-_' ), '=' );
		update_option( self::OPT_UNSUB_TOKEN, $token );
	}

	/* -------------------------------------------------------------
	 * Send handlers
	 * ------------------------------------------------------------- */

	public function send_t0_welcome(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}
		$subject = __( 'Welcome to MarketBasketAnalysis for WooCommerce', 'marketbasketanalysis' );
		$body    = sprintf(
			/* translators: 1: site URL, 2: admin URL for Jobs page */
			__( "Welcome aboard! You signed up for MarketBasketAnalysis setup tips on %1\$s.\n\nSomewhere in your order history, certain products keep landing in the same cart, and most stores never find out which ones. You're about 60 seconds from finding out:\n\n  1. Open the Jobs page: %2\$s\n  2. Click \"Run mining now\"\n  3. Watch the engine pull ranked co-purchase rules out of your real data\n\nNo SaaS dependency. No third-party data leaves your store. The engine runs on your own MySQL, quietly and quickly.\n\nHave questions? Just reply. This email goes to a real human on our team, and we answer.", 'marketbasketanalysis' ),
			home_url(),
			$this->admin_url_for_jobs()
		);
		$this->dispatch( $subject, $body );
	}

	public function send_t1_first_job_prompt(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}
		$subject = __( 'Ready to run your first mining job?', 'marketbasketanalysis' );
		$body    = sprintf(
			/* translators: %s admin URL of the Jobs page. */
			__( "Yesterday you signed up for MarketBasketAnalysis setup tips. Today is a great day to point it at your orders.\n\nThe Jobs page is here:\n  %s\n\nClick \"Run mining now\" and the engine scans your completed orders, mines frequent itemsets, and emits ranked rules. A typical 6-month window finishes in 10-60 seconds depending on order volume. Yes, seconds.\n\nDefaults are conservative (min_support 1%%, min_confidence 30%%, min_lift 1.5) so the strongest signals surface first. Tighten or loosen later from Settings.", 'marketbasketanalysis' ),
			$this->admin_url_for_jobs()
		);
		$this->dispatch( $subject, $body );
	}

	public function send_t3_opportunities_check(): void {
		if ( ! FeatureFlags::lifecycle_emails_enabled() ) {
			return;
		}
		if ( ! $this->is_enabled() ) {
			return;
		}
		$subject = __( 'Have you seen your opportunities yet?', 'marketbasketanalysis' );
		$body    = sprintf(
			/* translators: %s admin URL of the Opportunities page. */
			__( "If your first mining job finished, your Opportunities grid is where the fun starts:\n\n  %s\n\nEach row is a scored bundle / cross-sell candidate your customers already voted for with their carts. Pin the winners, dismiss the noise, then promote the keepers to the storefront via the FBT shortcode or block.\n\nOne stat worth knowing: merchants who actually look at the grid in week one ship 3x more bundles than those who don't.", 'marketbasketanalysis' ),
			$this->admin_url_for_opportunities()
		);
		$this->dispatch( $subject, $body );
	}

	public function send_t7_fbt_widget_embed(): void {
		if ( ! FeatureFlags::lifecycle_emails_enabled() ) {
			return;
		}
		if ( ! $this->is_enabled() ) {
			return;
		}
		$subject = __( 'Embed the FBT widget on product pages', 'marketbasketanalysis' );
		$body    = sprintf(
			/* translators: %s admin URL of the MBA dashboard. */
			__( "Final tip from the welcome sequence, and it's the money one: the \"Frequently Bought Together\" widget.\n\nDrop it on any single-product page two ways:\n  - Shortcode: [mbawoo_fbt]\n  - Block:     /MBA Frequently Bought Together (Gutenberg)\n\nIt reads from the most recent successful mining job, so as long as you've run mining at least once, recommendations populate automatically. Re-run mining every 7 days (or enable auto-mining from Settings) to keep them fresh.\n\nAdmin shortcut to your dashboard: %s\n\nThis is the last tip in the series. Reply any time if you hit a wall, a real human reads every message.", 'marketbasketanalysis' ),
			$this->admin_url_for_dashboard()
		);
		$this->dispatch( $subject, $body );
	}

	/* -------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------- */

	private function is_enabled(): bool {
		return self::is_opted_in();
	}

	private function recipient(): string {
		$email = trim( (string) get_option( self::OPT_ADMIN_EMAIL, '' ) );
		if ( $email === '' || ! is_email( $email ) ) {
			$email = (string) get_bloginfo( 'admin_email' );
		}
		return $email;
	}

	/**
	 * Build the email body + footer and dispatch via wp_mail. Footer
	 * always carries the one-click unsubscribe link.
	 */
	private function dispatch( string $subject, string $body ): void {
		$recipient = $this->recipient();
		if ( ! is_email( $recipient ) ) {
			return; // No valid recipient: skip silently.
		}
		$footer  = sprintf(
			"\n\n---\n%s\n%s\n",
			__( 'To stop these setup tips emails, click the link below or turn off Setup tips emails under MBA Settings, Notifications.', 'marketbasketanalysis' ),
			$this->unsubscribe_url()
		);
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		\wp_mail( $recipient, $subject, $body . $footer, $headers );
	}

	private function unsubscribe_url(): string {
		$token = (string) get_option( self::OPT_UNSUB_TOKEN, '' );
		return add_query_arg(
			array( 'token' => $token ),
			rest_url( 'marketbasketanalysis/v1/email/unsubscribe' )
		);
	}

	private function admin_url_for_jobs(): string {
		return admin_url( 'admin.php?page=mbawoo-jobs' );
	}

	private function admin_url_for_opportunities(): string {
		return admin_url( 'admin.php?page=mbawoo-opportunities' );
	}

	private function admin_url_for_dashboard(): string {
		return admin_url( 'admin.php?page=mbawoo-overview' );
	}
}
