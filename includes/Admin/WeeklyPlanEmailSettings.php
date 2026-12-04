<?php
/**
 * Weekly Plan Email settings sub-section (#13 Phase 2B WC port).
 *
 * Wires three options into the existing SettingsPage General tab
 * (reachable on every plan) via WordPress's Settings API: toggle, recipient, timezone. The
 * options are read by:
 *   - WeeklyPlanEmailScheduler (toggle + recipient)
 *   - WeeklyPlan service       (timezone, future hook for the
 *                                "week of" label)
 *
 * The actual settings page lives in Admin\SettingsPage.php; this class
 * exists as a separate file because:
 *   1. Notifications already has a lot of fields; the new sub-section
 *      reads more naturally as its own header.
 *   2. The mailer + scheduler can read OPT_* constants from here so
 *      tests don't need to load the SettingsPage monolith.
 *
 * Registration: SettingsPage::register_settings calls
 * WeeklyPlanEmailSettings::register() during admin_init.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Service\Assistant\WeeklyPlanEmailScheduler;

defined( 'ABSPATH' ) || exit;

final class WeeklyPlanEmailSettings {

	public const SECTION = 'mbawoo_settings_section_weekly_plan_email';

	/**
	 * Register the three fields. Called from SettingsPage::register_settings
	 * so the existing Settings API call lifecycle drives field render.
	 *
	 * @param string $group Settings group name (SettingsPage::GROUP).
	 * @param string $slug  Settings page slug (SettingsPage::SLUG).
	 */
	public static function register( string $group, string $slug ): void {
		register_setting( $group, WeeklyPlanEmailScheduler::OPT_ENABLED, array( 'sanitize_callback' => array( self::class, 'sanitize_yes_no' ) ) );
		register_setting( $group, WeeklyPlanEmailScheduler::OPT_RECIPIENT, array( 'sanitize_callback' => 'sanitize_email' ) );
		register_setting( $group, WeeklyPlanEmailScheduler::OPT_TIMEZONE, array( 'sanitize_callback' => array( self::class, 'sanitize_timezone' ) ) );

		add_settings_section(
			self::SECTION,
			__( 'Weekly summary email', 'marketbasketanalysis' ),
			array( self::class, 'render_section_intro' ),
			$slug
		);

		add_settings_field(
			WeeklyPlanEmailScheduler::OPT_ENABLED,
			__( 'Send weekly summary email', 'marketbasketanalysis' ),
			array( self::class, 'render_enabled_field' ),
			$slug,
			self::SECTION
		);

		add_settings_field(
			WeeklyPlanEmailScheduler::OPT_RECIPIENT,
			__( 'Recipient', 'marketbasketanalysis' ),
			array( self::class, 'render_recipient_field' ),
			$slug,
			self::SECTION
		);

		add_settings_field(
			WeeklyPlanEmailScheduler::OPT_TIMEZONE,
			__( 'Timezone', 'marketbasketanalysis' ),
			array( self::class, 'render_timezone_field' ),
			$slug,
			self::SECTION
		);
	}

	public static function render_section_intro(): void {
		echo '<p id="weekly-plan-email">'
			. esc_html__( 'A weekly summary of profit earned and your top 3 opportunities, from your recent mining data. Sent about once every 7 days near 13:00 UTC.', 'marketbasketanalysis' )
			. ' '
			. wp_kses( Help::link( Help::CAMPAIGN_WEEKLY_PLAN, __( 'About the weekly summary email', 'marketbasketanalysis' ) ), Kses::allowed() )
			. '</p>';
	}

	public static function render_enabled_field(): void {
		$value = (string) get_option( WeeklyPlanEmailScheduler::OPT_ENABLED, 'no' );
		echo '<select name="' . esc_attr( WeeklyPlanEmailScheduler::OPT_ENABLED ) . '">';
		foreach ( array(
			'no'  => __( 'Off', 'marketbasketanalysis' ),
			'yes' => __( 'On', 'marketbasketanalysis' ),
		) as $opt => $label ) {
			$selected = $opt === $value ? ' selected' : '';
			echo '<option value="' . esc_attr( $opt ) . '"' . esc_attr( $selected ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Off by default. When on, the cron job sends the recipient one digest per 7-day window.', 'marketbasketanalysis' ) . '</p>';
	}

	public static function render_recipient_field(): void {
		$value = (string) get_option( WeeklyPlanEmailScheduler::OPT_RECIPIENT, '' );
		echo '<input type="email" class="regular-text" name="' . esc_attr( WeeklyPlanEmailScheduler::OPT_RECIPIENT ) . '" value="' . esc_attr( $value ) . '" />';
		echo '<p class="description">' . esc_html__( 'Recipient email address. Leave blank to disable the digest without flipping the toggle off.', 'marketbasketanalysis' ) . '</p>';
	}

	public static function render_timezone_field(): void {
		$value = (string) get_option( WeeklyPlanEmailScheduler::OPT_TIMEZONE, 'UTC' );
		$zones = self::supported_timezones();
		echo '<select name="' . esc_attr( WeeklyPlanEmailScheduler::OPT_TIMEZONE ) . '">';
		foreach ( $zones as $zone ) {
			$selected = $zone === $value ? ' selected' : '';
			echo '<option value="' . esc_attr( $zone ) . '"' . esc_attr( $selected ) . '>' . esc_html( $zone ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Used for the "week of" label in the email subject. The fire time is fixed at 13:00 UTC.', 'marketbasketanalysis' ) . '</p>';
	}

	/**
	 * Yes/no sanitizer matching SettingsPage convention. Anything not
	 * literally "yes" coerces to "no".
	 */
	public static function sanitize_yes_no( $raw ): string {
		return $raw === 'yes' ? 'yes' : 'no';
	}

	/**
	 * Restrict the timezone option to a known short list. Avoids the
	 * full ~600-entry tz database (overkill for a digest email) and
	 * prevents a malformed string from breaking strtotime() downstream.
	 */
	public static function sanitize_timezone( $raw ): string {
		$candidate = (string) $raw;
		$zones     = self::supported_timezones();
		return in_array( $candidate, $zones, true ) ? $candidate : 'UTC';
	}

	/**
	 * @return string[]
	 */
	public static function supported_timezones(): array {
		return array(
			'UTC',
			'America/Los_Angeles',
			'America/Denver',
			'America/Chicago',
			'America/New_York',
			'Europe/London',
			'Europe/Berlin',
			'Asia/Singapore',
			'Asia/Tokyo',
			'Australia/Sydney',
		);
	}
}
