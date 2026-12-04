<?php
/**
 * Settings page using the WordPress Settings API. Renders the form,
 * registers fields, and sanitizes input. Stored as discrete options
 * (mbawoo_*) rather than a serialized blob, easier to audit, easier
 * for wp-cli to query, and avoids serialization quirks on upgrades.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Cron\Dispatcher;
use MarketBasketAnalysis\WooCommerce\Frontend\BundleTypes;
use MarketBasketAnalysis\WooCommerce\Pro\LicenseGate;
use MarketBasketAnalysis\WooCommerce\Pro\PlanSteps;

defined( 'ABSPATH' ) || exit;

final class SettingsPage {

	public const SLUG                   = 'mbawoo-settings';
	public const SECTION_GENERAL        = 'mbawoo_settings_section_general';
	public const SECTION_POST_PURCHASE  = 'mbawoo_settings_section_post_purchase';
	public const SECTION_CART_DRAWER    = 'mbawoo_settings_section_cart_drawer';
	public const SECTION                = 'mbawoo_settings_section_defaults';
	public const SECTION_BUNDLE         = 'mbawoo_settings_section_bundle';
	public const SECTION_BUNDLE_BUILDER = 'mbawoo_settings_section_bundle_builder';
	public const SECTION_AUTOMINE       = 'mbawoo_settings_section_automine';
	public const SECTION_RETENTION      = 'mbawoo_settings_section_retention';
	public const SECTION_NOTIFICATIONS  = 'mbawoo_settings_section_notifications';
	public const SECTION_COST           = 'mbawoo_settings_section_cost';
	public const SECTION_SCORING        = 'mbawoo_settings_section_scoring';
	public const SECTION_AI             = 'mbawoo_settings_section_ai';
	public const SECTION_AI_OWN         = 'mbawoo_settings_section_ai_own';
	public const SECTION_PLACEMENT      = 'mbawoo_settings_section_placement';
	public const SECTION_PRO            = 'mbawoo_settings_section_pro';
	public const GROUP                  = 'mbawoo_settings_group';

	/**
	 * Tab nav structure. Order here is the order tabs render.
	 * Each value is the user-visible label; key is the URL slug
	 * (?tab=<key>). Sections get mapped to a tab below.
	 *
	 * @var array<string, string>
	 */
	private const TABS = array(
		'general'       => 'General',
		'mining'        => 'Mining',
		'bundles'       => 'Bundles',
		'cost-scoring'  => 'Scoring',
		'notifications' => 'Notifications',
		'ai'            => 'AI',
	);

	/**
	 * Which tab each registered section belongs to. Sections not
	 * listed here render on every tab, which we never want, so the
	 * filter in render_for_tab() defaults to "skip" for unknowns.
	 *
	 * @var array<string, string>
	 */
	private const SECTION_TO_TAB = array(
		self::SECTION_GENERAL        => 'general',
		self::SECTION_PLACEMENT      => 'general',
		self::SECTION_POST_PURCHASE  => 'general',
		self::SECTION_CART_DRAWER    => 'general',
		self::SECTION_PRO            => 'general',
		self::SECTION_RETENTION      => 'general',
		self::SECTION                => 'mining',
		self::SECTION_AUTOMINE       => 'mining',
		self::SECTION_BUNDLE         => 'bundles',
		self::SECTION_BUNDLE_BUILDER => 'bundles',
		// Product cost sits on General, which every plan can open: the Free
		// plan shows a profit figure on the top opportunities, and that
		// needs the cost source. Only Scoring stays on the Plus tab.
		self::SECTION_COST           => 'general',
		self::SECTION_SCORING        => 'cost-scoring',
		self::SECTION_NOTIFICATIONS  => 'notifications',
		// The weekly summary email is one of the kept emails on every plan,
		// so its section sits on General, not on the Plus Notifications tab.
		\MarketBasketAnalysis\WooCommerce\Admin\WeeklyPlanEmailSettings::SECTION => 'general',
		self::SECTION_AI             => 'ai',
		self::SECTION_AI_OWN         => 'ai',
	);

	/**
	 * Registered options whose settings field shows a value but has no form
	 * input of its own (the webhook signing secret is changed by its own
	 * Re-generate button). A tab save never writes these.
	 *
	 * @var string[]
	 */
	private const DISPLAY_ONLY_OPTIONS = array(
		'mbawoo_notification_webhook_secret',
	);


	/**
	 * Stable anchor id for each settings section. The jump-link nav at the
	 * top of the page targets these, and do_settings_sections_for_tab()
	 * stamps the same id on each section's heading wrapper so a click
	 * (or a #fragment in the URL) smooth-scrolls straight to it. Keyed by
	 * the section constant; kept separate from the WP section id (which is
	 * an option-group key, not a DOM-safe anchor we want in the URL bar).
	 *
	 * @var array<string, string>
	 */
	private const SECTION_ANCHORS = array(
		self::SECTION_GENERAL        => 'mbawoo-section-general',
		self::SECTION_PLACEMENT      => 'mbawoo-section-placement',
		self::SECTION_POST_PURCHASE  => 'mbawoo-section-post-purchase',
		self::SECTION_CART_DRAWER    => 'mbawoo-section-cart-drawer',
		self::SECTION_PRO            => 'mbawoo-section-pro',
		self::SECTION_RETENTION      => 'mbawoo-section-retention',
		self::SECTION                => 'mbawoo-section-mining-defaults',
		self::SECTION_AUTOMINE       => 'mbawoo-section-auto-mining',
		self::SECTION_BUNDLE         => 'mbawoo-section-bundles',
		self::SECTION_BUNDLE_BUILDER => 'mbawoo-section-bundle-builder',
		self::SECTION_COST           => 'mbawoo-section-cost',
		self::SECTION_SCORING        => 'mbawoo-section-scoring',
		self::SECTION_NOTIFICATIONS  => 'mbawoo-section-notifications',
		\MarketBasketAnalysis\WooCommerce\Admin\WeeklyPlanEmailSettings::SECTION => 'mbawoo-section-weekly-plan-email',
		self::SECTION_AI             => 'mbawoo-section-ai',
		self::SECTION_AI_OWN         => 'mbawoo-section-ai-own',
	);

	/**
	 * Per-section help-docs campaign. Each settings section's header gets a
	 * "Help docs" link to the doc topic for that section, using the shared
	 * Help affordance. Sections whose dedicated header callback already
	 * carries its own contextual help link (mining defaults, cart drawer,
	 * AI) are intentionally absent here so they are not double-linked.
	 *
	 * @var array<string, string>
	 */
	private const SECTION_HELP = array(
		self::SECTION_GENERAL        => Help::CAMPAIGN_SETTINGS_GENERAL,
		self::SECTION_POST_PURCHASE  => Help::CAMPAIGN_SETTINGS_POST_PURCHASE,
		self::SECTION_PRO            => Help::CAMPAIGN_SETTINGS_PRO,
		self::SECTION_RETENTION      => Help::CAMPAIGN_SETTINGS_RETENTION,
		self::SECTION_BUNDLE         => Help::CAMPAIGN_SETTINGS_BUNDLES,
		self::SECTION_BUNDLE_BUILDER => Help::CAMPAIGN_SETTINGS_BUNDLE_BUILDER,
		self::SECTION_COST           => Help::CAMPAIGN_SETTINGS_COST,
		self::SECTION_SCORING        => Help::CAMPAIGN_SETTINGS_SCORING,
		self::SECTION_NOTIFICATIONS  => Help::CAMPAIGN_SETTINGS_NOTIFICATIONS,
	);

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 61 );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		// Every option shares one settings group, and options.php writes
		// every option of the group on each save. Narrow that list to the
		// options of the tab that was submitted, so saving one tab never
		// resets another.
		add_filter( 'allowed_options', array( $this, 'limit_save_to_submitted_tab' ) );
		// Check the licence with the MBA licence server whenever the key
		// changes. Saving the Settings page with a new key is the trigger,
		// so there is no separate "validate" button, and nothing is sent
		// while the field is empty.
		add_action( 'update_option_' . PlusConnection::OPT_LICENSE_KEY, array( $this, 'on_license_key_changed' ), 10, 2 );
		add_action( 'add_option_' . PlusConnection::OPT_LICENSE_KEY, array( $this, 'on_license_key_added' ), 10, 2 );
		// Webhook secret (re-)generate button: a tiny admin-post handler
		// that writes a fresh 64-char random string into the option then
		// redirects back to the Notifications tab.
		add_action( 'admin_post_mbawoo_regenerate_webhook_secret', array( $this, 'handle_regenerate_webhook_secret' ) );
	}

	/**
	 * The licence key changed: check the new one. An emptied key clears
	 * the stored status and contacts no server.
	 *
	 * @param mixed $old_value
	 * @param mixed $new_value
	 */
	public function on_license_key_changed( $old_value, $new_value ): void {
		( new LicenseGate() )->validate_remote( (string) $new_value );
	}

	/**
	 * The licence key was stored for the first time (the option did not
	 * exist yet): check it.
	 *
	 * @param mixed $option
	 * @param mixed $value
	 */
	public function on_license_key_added( $option, $value ): void {
		if ( trim( (string) $value ) !== '' ) {
			( new LicenseGate() )->validate_remote( (string) $value );
		}
	}

	/**
	 * `allowed_options` filter. On a save of this settings group, cut the
	 * group's option list down to the options of the submitted tab
	 * (options_to_save()). options.php then sanitizes and writes only those;
	 * every other option keeps its stored value.
	 *
	 * @param mixed $allowed Option names keyed by settings group.
	 * @return mixed
	 */
	public function limit_save_to_submitted_tab( $allowed ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- read-only: narrows which options options.php writes; options.php verifies the nonce before it writes anything.
		$group = isset( $_POST['option_page'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['option_page'] ) ) : '';
		if ( self::GROUP !== $group || ! is_array( $allowed ) || ! isset( $allowed[ self::GROUP ] ) || ! is_array( $allowed[ self::GROUP ] ) ) {
			return $allowed;
		}
		$tab    = isset( $_POST['mbawoo_tab'] ) ? sanitize_key( wp_unslash( (string) $_POST['mbawoo_tab'] ) ) : '';
		$posted = array_map( 'strval', array_keys( $_POST ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		global $wp_settings_fields;
		$fields = isset( $wp_settings_fields[ self::SLUG ] ) && is_array( $wp_settings_fields[ self::SLUG ] ) ? $wp_settings_fields[ self::SLUG ] : array();

		$allowed[ self::GROUP ] = $this->options_to_save( $allowed[ self::GROUP ], $tab, $fields, $posted );
		return $allowed;
	}

	/**
	 * The options one save writes.
	 *
	 * With a known tab: the registered options whose field renders on that
	 * tab. An option of that tab that is missing from the POST is still
	 * written, so an unchecked checkbox or an emptied multi-select saves as
	 * off. Nothing is written for a tab that shows the upgrade card, and a
	 * display-only option is never written.
	 *
	 * Without a known tab (a form that does not name one): only the options
	 * present in the POST.
	 *
	 * Options of other tabs are never in the result, so they keep their
	 * stored values.
	 *
	 * @param array<int|string, mixed> $registered Option names registered to the group.
	 * @param string                   $tab        The submitted tab slug.
	 * @param array<string, mixed>     $fields     Settings fields by section id (the `$wp_settings_fields` entry for this page); each field id is an option name.
	 * @param string[]                 $posted     Keys present in the POST.
	 * @return string[]
	 */
	public function options_to_save( array $registered, string $tab, array $fields, array $posted ): array {
		$registered = array_values( array_diff( array_map( 'strval', $registered ), self::DISPLAY_ONLY_OPTIONS ) );

		if ( ! isset( self::TABS[ $tab ] ) ) {
			return array_values( array_intersect( $registered, $posted ) );
		}
		if ( $this->tab_shows_upgrade_card( $tab ) ) {
			return array();
		}

		$on_tab = array();
		foreach ( $fields as $section_id => $section_fields ) {
			if ( ! is_array( $section_fields ) || ! $this->section_renders_on_tab( (string) $section_id, $tab ) ) {
				continue;
			}
			foreach ( array_keys( $section_fields ) as $field_id ) {
				$on_tab[] = (string) $field_id;
			}
		}
		return array_values( array_intersect( $registered, $on_tab ) );
	}

	/**
	 * True when the tab renders the Plus upgrade card in place of its
	 * fields. Always false in the WordPress.org build, which locks nothing.
	 */
	private function tab_shows_upgrade_card( string $tab ): bool {
		return false;
	}

	public function register_menu(): void {
		// Ordering is handled centrally by
		// AdminMenu::relocate_mbawoo_submenu() at priority 9999.
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Settings', 'marketbasketanalysis' ),
			__( 'MBA: Settings', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function register_settings(): void {
		// Register each option for the settings API. The sanitize
		// callbacks are intentionally strict, invalid values reset
		// to default rather than persist garbage.
		$fields = array(
			'mbawoo_enabled'                         => 'sanitize_text_field',
			\MarketBasketAnalysis\WooCommerce\Storefront\PostPurchaseRenderer::OPT_ENABLED => 'sanitize_text_field',
			\MarketBasketAnalysis\WooCommerce\Storefront\PostPurchaseRenderer::OPT_MAX_ITEMS => array( $this, 'sanitize_post_purchase_max_items' ),
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_ENABLED => 'sanitize_text_field',
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_THRESHOLD => array( $this, 'sanitize_positive_float' ),
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_PROGRESS_COPY => 'sanitize_text_field',
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_SUCCESS_COPY => 'sanitize_text_field',
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_MAX_ITEMS => array( $this, 'sanitize_cart_drawer_max_items' ),
			'mbawoo_default_engine'                  => array( $this, 'sanitize_engine' ),
			'mbawoo_min_support'                     => array( $this, 'sanitize_unit_float' ),
			'mbawoo_min_confidence'                  => array( $this, 'sanitize_unit_float' ),
			'mbawoo_min_lift'                        => array( $this, 'sanitize_positive_float' ),
			'mbawoo_max_itemset_size'                => array( $this, 'sanitize_itemset_size' ),
			'mbawoo_max_rules'                       => array( $this, 'sanitize_positive_int' ),
			'mbawoo_bundle_discount_pct'             => array( $this, 'sanitize_percent' ),
			'mbawoo_keep_jobs_days'                  => array( $this, 'sanitize_positive_int' ),
			'mbawoo_auto_mining_enabled'             => 'sanitize_text_field',
			'mbawoo_auto_mining_cadence_days'        => array( $this, 'sanitize_positive_int' ),
			'mbawoo_velocity_trigger_threshold'      => array( $this, 'sanitize_velocity_trigger_threshold' ),
			'mbawoo_default_window_days'             => array( $this, 'sanitize_positive_int' ),
			PlusConnection::OPT_LICENSE_KEY          => array( $this, 'sanitize_license_key' ),
			\MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient::OPT_ENABLED => array( $this, 'sanitize_yes_no' ),
			\MarketBasketAnalysis\WooCommerce\Frontend\FbtAutoPlacement::OPT_ENABLED => array( $this, 'sanitize_yes_no' ),
			'mbawoo_alert_email'                     => 'sanitize_email',
			'mbawoo_min_opportunity_score'           => array( $this, 'sanitize_positive_float' ),
			'mbawoo_webhook_url'                     => 'esc_url_raw',
			'mbawoo_notification_webhook_secret'     => 'sanitize_text_field',
			// Opt-in setup tips emails. The sanitizer keeps the stored value
			// when another tab is saved (field absent from the POST).
			\MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence::OPT_ENABLED => array( \MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence::class, 'sanitize_setting' ),
			'mbawoo_default_cost_mode'               => array( $this, 'sanitize_cost_mode' ),
			'mbawoo_cost_meta_key'                   => array( $this, 'sanitize_cost_meta_key' ),
			'mbawoo_default_scoring_mode'            => array( $this, 'sanitize_scoring_mode' ),
			'mbawoo_ai_provider'                     => array( $this, 'sanitize_ai_provider' ),
			'mbawoo_ai_anthropic_api_key'            => array( $this, 'sanitize_anthropic_key' ),
			'mbawoo_ai_anthropic_model'              => 'sanitize_text_field',
			'mbawoo_ai_openai_api_key'               => array( $this, 'sanitize_openai_key' ),
			'mbawoo_ai_openai_model'                 => 'sanitize_text_field',
			'mbawoo_ai_max_tokens'                   => array( $this, 'sanitize_positive_int' ),
			'mbawoo_ai_max_products'                 => array( $this, 'sanitize_positive_int' ),
			'mbawoo_ai_max_pairs'                    => array( $this, 'sanitize_positive_int' ),
			\MarketBasketAnalysis\WooCommerce\Service\Chat\BudgetGuard::OPT_MONTHLY_TOKEN_BUDGET => array( $this, 'sanitize_positive_int' ),
			\MarketBasketAnalysis\WooCommerce\Service\Rationale\Budget::OPT_MONTHLY_TOKEN_BUDGET => array( $this, 'sanitize_positive_int' ),
			'mbawoo_bundle_builder_enabled'          => 'sanitize_text_field',
			'mbawoo_bundle_builder_discount_percent' => array( $this, 'sanitize_bundle_builder_discount' ),
			'mbawoo_bundle_builder_min_items'        => array( $this, 'sanitize_bundle_builder_min_items' ),
			'mbawoo_bundle_builder_category_ids'     => array( $this, 'sanitize_bundle_builder_category_ids' ),
			BundleTypes::OPT_TYPE                    => array( $this, 'sanitize_bundle_builder_type' ),
			BundleTypes::OPT_BYOB_PICK_COUNT         => array( $this, 'sanitize_bundle_builder_byob_pick_count' ),
			BundleTypes::OPT_BYOB_PRICE              => array( $this, 'sanitize_bundle_builder_money' ),
			BundleTypes::OPT_VOLUME_BREAKS           => array( BundleTypes::class, 'sanitize_volume_breaks' ),
			BundleTypes::OPT_BOGO_BUY_QTY            => array( $this, 'sanitize_positive_int' ),
			BundleTypes::OPT_BOGO_GET_QTY            => array( $this, 'sanitize_positive_int' ),
			BundleTypes::OPT_BOGO_GET_PRODUCT        => array( $this, 'sanitize_positive_int' ),
			BundleTypes::OPT_BOGO_GET_DISCOUNT       => array( $this, 'sanitize_bundle_builder_get_discount' ),
			BundleTypes::OPT_VIRTUAL_PRODUCT_IDS     => array( BundleTypes::class, 'sanitize_product_ids' ),
		);
		foreach ( $fields as $name => $sanitize ) {
			register_setting( self::GROUP, $name, array( 'sanitize_callback' => $sanitize ) );
		}

		// General section, master kill-switch up top so operators
		// know how to halt the whole module.
		add_settings_section(
			self::SECTION_GENERAL,
			__( 'General', 'marketbasketanalysis' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Module-wide controls.', 'marketbasketanalysis' ) . '</p>';
			},
			self::SLUG
		);
		add_settings_field(
			'mbawoo_enabled',
			__( 'Enabled', 'marketbasketanalysis' ),
			array( $this, 'render_yes_no_select' ),
			self::SLUG,
			self::SECTION_GENERAL,
			array(
				'option'      => 'mbawoo_enabled',
				'description' => __( 'Halts all mining (cron + admin Run Now) when disabled. Existing rules + opportunities remain visible.', 'marketbasketanalysis' ),
			)
		);

		// Widget placement: Frequently bought together on product pages.
		// Opt-in, off by default. The setup hub switches it on in one click.
		add_settings_section(
			self::SECTION_PLACEMENT,
			__( 'Widget placement: product pages', 'marketbasketanalysis' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Show "Frequently bought together" on every product page, below the product details and above related products. A product page shows it once that product has a pair. If you already placed the block or the shortcode in your product template, leave this off, or the plugin shows the one that appears first and skips the other.', 'marketbasketanalysis' ) . '</p>';
			},
			self::SLUG
		);
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Frontend\FbtAutoPlacement::OPT_ENABLED,
			__( 'Show on product pages', 'marketbasketanalysis' ),
			array( $this, 'render_yes_no_select' ),
			self::SLUG,
			self::SECTION_PLACEMENT,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Frontend\FbtAutoPlacement::OPT_ENABLED,
				'description' => __( 'Yes shows the widget on every product page. No (the default) shows it only where you placed the block or shortcode yourself.', 'marketbasketanalysis' ),
			)
		);

		// Post-purchase offers (storefront). Shows 1-3 mined recommendations
		// on the WooCommerce order-received (thank-you) page, each with an
		// add-to-cart button. Opt-in per store, off by default. It offers
		// only order-based pairs at or above the evidence floor.
		if ( \MarketBasketAnalysis\WooCommerce\FeatureFlags::post_purchase_enabled() ) {
			add_settings_section(
				self::SECTION_POST_PURCHASE,
				__( 'Widget placement: post-purchase offers', 'marketbasketanalysis' ),
				static function (): void {
					echo '<p>' . esc_html__( 'Show up to three recommended products on the order-received page, the page a shopper sees right after paying, below the order details. Each has an add-to-cart button. The offers come from pairs your customers bought together at least three times; pairs suggested by AI are not offered here. Off until you switch it on. When there is nothing to recommend for the items just bought, the page shows nothing extra.', 'marketbasketanalysis' ) . '</p>';
				},
				self::SLUG
			);
			add_settings_field(
				\MarketBasketAnalysis\WooCommerce\Storefront\PostPurchaseRenderer::OPT_ENABLED,
				__( 'Show post-purchase offers', 'marketbasketanalysis' ),
				array( $this, 'render_yes_no_select' ),
				self::SLUG,
				self::SECTION_POST_PURCHASE,
				array(
					'option'      => \MarketBasketAnalysis\WooCommerce\Storefront\PostPurchaseRenderer::OPT_ENABLED,
					'default'     => 'no',
					'description' => __( 'Yes shows the offers on the order-received page. No (the default) leaves the page as WooCommerce renders it.', 'marketbasketanalysis' ),
				)
			);
			add_settings_field(
				\MarketBasketAnalysis\WooCommerce\Storefront\PostPurchaseRenderer::OPT_MAX_ITEMS,
				__( 'Maximum items', 'marketbasketanalysis' ),
				array( $this, 'render_bounded_select' ),
				self::SLUG,
				self::SECTION_POST_PURCHASE,
				array(
					'option'      => \MarketBasketAnalysis\WooCommerce\Storefront\PostPurchaseRenderer::OPT_MAX_ITEMS,
					'step'        => '1',
					'min'         => 1,
					'max'         => 3,
					'description' => __( 'How many recommended products to show on the order-received page (1 to 3). Default 3.', 'marketbasketanalysis' ),
				)
			);
		}

		// Slide-out cart drawer (storefront). Opt-in mini-cart on
		// cart-bearing pages with a free-shipping / AOV progress bar and
		// 1-3 in-cart upsells that recompute when the cart changes. Reads
		// and updates the native cart through the WooCommerce Store API;
		// the upsells reuse the same mined recommendations as the FBT
		// widget. Lives on the General tab. Off by default.
		add_settings_section(
			self::SECTION_CART_DRAWER,
			__( 'Cart drawer (storefront)', 'marketbasketanalysis' ),
			array( $this, 'render_cart_drawer_section_header' ),
			self::SLUG
		);
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_ENABLED,
			__( 'Enable cart drawer', 'marketbasketanalysis' ),
			array( $this, 'render_yes_no_select' ),
			self::SLUG,
			self::SECTION_CART_DRAWER,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_ENABLED,
				'description' => __( 'When enabled, a slide-out cart drawer loads on storefront pages (not on checkout). It reads and updates the native cart through the WooCommerce Store API. When disabled, the native cart and mini-cart are untouched and nothing extra loads.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_THRESHOLD,
			__( 'Free shipping threshold', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION_CART_DRAWER,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_THRESHOLD,
				'step'        => '0.01',
				'min'         => 0,
				'tooltip'     => __( 'This value only drives the progress bar copy in the drawer. It does not create a free shipping discount on its own. Set a matching WooCommerce free shipping zone minimum so the discount actually applies at checkout.', 'marketbasketanalysis' ),
				'description' => __( 'Cart subtotal (in your store currency) at which the progress bar reads as complete. Set to 0 to hide the progress bar. This is informational copy: pair it with a WooCommerce free shipping zone whose minimum order amount matches for the discount to apply at checkout.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_PROGRESS_COPY,
			__( 'Under threshold copy', 'marketbasketanalysis' ),
			array( $this, 'render_text_input' ),
			self::SLUG,
			self::SECTION_CART_DRAWER,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_PROGRESS_COPY,
				'description' => __( 'Shown while the cart is below the threshold. Use the token {remaining} where you want the remaining amount to appear, for example: You are {remaining} away from free shipping.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_SUCCESS_COPY,
			__( 'Threshold met copy', 'marketbasketanalysis' ),
			array( $this, 'render_text_input' ),
			self::SLUG,
			self::SECTION_CART_DRAWER,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_SUCCESS_COPY,
				'description' => __( 'Shown once the cart reaches the threshold, for example: You have unlocked free shipping.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_MAX_ITEMS,
			__( 'Maximum upsell items', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION_CART_DRAWER,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Storefront\CartDrawerRenderer::OPT_MAX_ITEMS,
				'step'        => '1',
				'min'         => 1,
				'max'         => 3,
				'description' => __( 'How many recommended add-on products to show in the drawer (1 to 3). They recompute when the cart changes and exclude items already in the cart. Default 3.', 'marketbasketanalysis' ),
			)
		);

		add_settings_section(
			self::SECTION,
			__( 'Default job settings', 'marketbasketanalysis' ),
			array( $this, 'render_mining_section_header' ),
			self::SLUG
		);

		add_settings_field(
			'mbawoo_default_engine',
			__( 'Default engine', 'marketbasketanalysis' ),
			array( $this, 'render_engine_select' ),
			self::SLUG,
			self::SECTION
		);
		add_settings_field(
			'mbawoo_default_window_days',
			__( 'Default window (days)', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION,
			array(
				'option'      => 'mbawoo_default_window_days',
				'step'        => '1',
				'min'         => 1,
				'max'         => 730,
				// 1..730 is too wide to enumerate; offer the windows merchants
				// actually pick (weekly through two years) and keep the saved
				// value selectable if it falls between these.
				'choices'     => array( 7, 14, 30, 60, 90, 120, 180, 270, 365, 545, 730 ),
				'description' => __( 'How many days of order history each mining job analyzes by default. Per-job overrides on the Jobs page.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_min_support',
			__( 'Min support', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION,
			array(
				'option'  => 'mbawoo_min_support',
				'step'    => '0.001',
				'min'     => 0,
				'max'     => 1,
				'tooltip' => __( 'The minimum share of orders an itemset must appear in to count. 0.01 means the pair shows up in at least 1 percent of analyzed orders. Higher values keep only popular combinations; lower values surface rarer pairs but add noise.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_min_confidence',
			__( 'Min confidence', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION,
			array(
				'option'  => 'mbawoo_min_confidence',
				'step'    => '0.01',
				'min'     => 0,
				'max'     => 1,
				'tooltip' => __( 'How often the consequent is bought once the antecedent is in the cart. 0.5 means at least half the orders that contain item A also contain item B. Raise it for stronger, more reliable recommendations.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_min_lift',
			__( 'Min lift', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION,
			array(
				'option'  => 'mbawoo_min_lift',
				'step'    => '0.1',
				'min'     => 0,
				'tooltip' => __( 'How much more likely the items sell together than by chance. Lift above 1 means a genuine association; lift of 1 means independent; below 1 means they rarely co-occur. Keep this at or above 1 to filter out coincidental pairs.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_max_itemset_size',
			__( 'Max itemset size', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION,
			array(
				'option'  => 'mbawoo_max_itemset_size',
				'step'    => '1',
				'min'     => 2,
				'max'     => 4,
				'tooltip' => __( 'The largest group of items considered together in one rule. 2 finds only pairs; 3 also finds triples; 4 finds quads. Larger sets find richer bundles but take longer to mine and produce far more candidate rules.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_max_rules',
			__( 'Max rules', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION,
			array(
				'option'      => 'mbawoo_max_rules',
				'step'        => '100',
				'min'         => 1,
				'description' => __( 'Upper bound on rows written to wp_mbawoo_rules per job. The engine sorts by score and truncates above this.', 'marketbasketanalysis' ),
			)
		);

		// Bundle settings, currently a single knob but a place to
		// grow into push-to-WC bundle product features later.
		add_settings_section(
			self::SECTION_BUNDLE,
			__( 'Bundles', 'marketbasketanalysis' ),
			static function (): void {
				echo '<p>' . esc_html__( 'How proposed bundles are priced.', 'marketbasketanalysis' ) . '</p>';
			},
			self::SLUG
		);
		add_settings_field(
			'mbawoo_bundle_discount_pct',
			__( 'Bundle discount %', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION_BUNDLE,
			array(
				'option'      => 'mbawoo_bundle_discount_pct',
				'step'        => '1',
				'min'         => 0,
				'max'         => 100,
				// 0..100 in 5-point steps keeps the list short; any saved
				// off-step value stays selectable.
				'select_step' => 5,
				'description' => __( 'Default discount applied when a bundle proposal is pushed as a WooCommerce product. 0 keeps the sum of component prices.', 'marketbasketanalysis' ),
			)
		);

		// Bundle Builder, storefront widget that lets a shopper compose
		// their own bundle from the source product + mined recs. Stores
		// its own options because the values surface live on every PDP,
		// separate kill-switch from the proposal-side discount above.
		add_settings_section(
			self::SECTION_BUNDLE_BUILDER,
			__( 'Bundle Builder (storefront)', 'marketbasketanalysis' ),
			array( $this, 'render_bundle_builder_section_header' ),
			self::SLUG
		);
		add_settings_field(
			'mbawoo_bundle_builder_enabled',
			__( 'Enable Bundle Builder', 'marketbasketanalysis' ),
			array( $this, 'render_yes_no_select' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER,
			array(
				'option'      => 'mbawoo_bundle_builder_enabled',
				'description' => __( 'When enabled, the [mbawoo_bundle_builder] shortcode and the MBA Bundle Builder Gutenberg block render on product pages. When disabled, both render an empty string so theme placements degrade silently.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			BundleTypes::OPT_TYPE,
			__( 'Bundle type', 'marketbasketanalysis' ),
			array( $this, 'render_bundle_builder_type_select' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER
		);
		add_settings_field(
			BundleTypes::OPT_BYOB_PICK_COUNT,
			__( 'Build a box: items to pick', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER,
			array(
				'option'      => BundleTypes::OPT_BYOB_PICK_COUNT,
				'step'        => '1',
				'min'         => 1,
				'max'         => 12,
				'description' => __( 'Mix and match / build a box only. How many items the shopper must pick before the box can be added. Default 3.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			BundleTypes::OPT_BYOB_PRICE,
			__( 'Build a box: fixed bundle price', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER,
			array(
				'option'      => BundleTypes::OPT_BYOB_PRICE,
				'step'        => '0.01',
				'min'         => 0,
				'description' => __( 'Mix and match / build a box only. Flat price shown once the shopper has picked the required number of items. Leave at 0 to keep the running subtotal with no fixed price. The cart charges this price: the difference comes off as a Bundle discount line.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			BundleTypes::OPT_VOLUME_BREAKS,
			__( 'Volume breaks: tiers', 'marketbasketanalysis' ),
			array( $this, 'render_bundle_builder_volume_breaks' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER
		);
		add_settings_field(
			BundleTypes::OPT_BOGO_BUY_QTY,
			__( 'BOGO: buy quantity', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER,
			array(
				'option'      => BundleTypes::OPT_BOGO_BUY_QTY,
				'step'        => '1',
				'min'         => 1,
				'description' => __( 'Buy X Get Y only. How many of the source product the shopper must buy (the X). Default 1.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			BundleTypes::OPT_BOGO_GET_QTY,
			__( 'BOGO: get quantity', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER,
			array(
				'option'      => BundleTypes::OPT_BOGO_GET_QTY,
				'step'        => '1',
				'min'         => 1,
				'description' => __( 'Buy X Get Y only. How many gift items the shopper gets (the Y). Default 1.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			BundleTypes::OPT_BOGO_GET_PRODUCT,
			__( 'BOGO: gift product ID', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER,
			array(
				'option'      => BundleTypes::OPT_BOGO_GET_PRODUCT,
				'step'        => '1',
				'min'         => 0,
				'description' => __( 'Buy X Get Y only. WooCommerce product ID of the gift item. Leave at 0 to give the same product the shopper is viewing (classic buy X get one free on the same SKU).', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			BundleTypes::OPT_BOGO_GET_DISCOUNT,
			__( 'BOGO: gift discount percent', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER,
			array(
				'option'      => BundleTypes::OPT_BOGO_GET_DISCOUNT,
				'step'        => '1',
				'min'         => 0,
				'max'         => 100,
				// 0..100 in 5-point steps; 100 (free gift) stays the top option.
				'select_step' => 5,
				'description' => __( 'Buy X Get Y only. Discount applied to the gift item. 100 = free. The cart charges this discount: it comes off as a Bundle discount line.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			BundleTypes::OPT_VIRTUAL_PRODUCT_IDS,
			__( 'Virtual bundle: component product IDs', 'marketbasketanalysis' ),
			array( $this, 'render_bundle_builder_virtual_ids' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER
		);
		add_settings_field(
			'mbawoo_bundle_builder_discount_percent',
			__( 'Discount percent', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER,
			array(
				'option'      => 'mbawoo_bundle_builder_discount_percent',
				'step'        => '1',
				'min'         => 0,
				'max'         => 90,
				// 0..90 in 5-point steps to keep the list short.
				'select_step' => 5,
				'description' => __( 'Discount the shopper gets on the picked items once they meet the minimum items threshold below. 0 = no discount (block still works as a multi-add). The cart charges this discount: it comes off as a Bundle discount line while the picked items stay in the cart.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_bundle_builder_min_items',
			__( 'Minimum items for discount', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER,
			array(
				'option'      => 'mbawoo_bundle_builder_min_items',
				'step'        => '1',
				'min'         => 2,
				'max'         => 6,
				'description' => __( 'How many items (source product + recommendations) the shopper must keep selected before the discount line appears. Default 3.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_bundle_builder_category_ids',
			__( 'Show on categories', 'marketbasketanalysis' ),
			array( $this, 'render_bundle_builder_category_multiselect' ),
			self::SLUG,
			self::SECTION_BUNDLE_BUILDER
		);

		// Auto-mining cron. Off by default; merchant opts in.
		add_settings_section(
			self::SECTION_AUTOMINE,
			__( 'Auto-mining', 'marketbasketanalysis' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Schedule mining jobs automatically. When disabled, jobs only run when started manually from the Jobs page. Auto-mining runs on a fixed cadence and also when enough new orders accumulate since the last job (the order-velocity trigger below).', 'marketbasketanalysis' ) . '</p>';
			},
			self::SLUG
		);
		add_settings_field(
			'mbawoo_auto_mining_enabled',
			__( 'Auto-mining', 'marketbasketanalysis' ),
			array( $this, 'render_yes_no_select' ),
			self::SLUG,
			self::SECTION_AUTOMINE,
			array(
				'option'      => 'mbawoo_auto_mining_enabled',
				'description' => __( 'When enabled, an internal cron triggers a mining job at the cadence below.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_auto_mining_cadence_days',
			__( 'Cadence (days)', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION_AUTOMINE,
			array(
				'option'      => 'mbawoo_auto_mining_cadence_days',
				'step'        => '1',
				'min'         => 1,
				'max'         => 90,
				// Daily through quarterly; the cadences a merchant realistically
				// schedules. A saved off-list value stays selectable.
				'choices'     => array( 1, 3, 7, 14, 30, 60, 90 ),
				'description' => __( 'How often (in days) the auto-mining cron runs. Default 7, a fresh weekly read of order history.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_velocity_trigger_threshold',
			__( 'Order-velocity trigger', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION_AUTOMINE,
			array(
				'option'      => 'mbawoo_velocity_trigger_threshold',
				'step'        => '1',
				'min'         => 1,
				'tooltip'     => __( 'When auto-mining is on, a job also queues as soon as this many new completed orders arrive since the last job finished, so a fast-selling store stays current between scheduled runs without waiting for the cadence. A value of zero or below resets to the default of 50.', 'marketbasketanalysis' ),
				'description' => __( 'Number of new completed orders since the last job that triggers an automatic mining run. Default 50. Only applies when auto-mining is enabled.', 'marketbasketanalysis' ),
			)
		);

		// Retention. WP-cron purge runs once a day.
		add_settings_section(
			self::SECTION_RETENTION,
			__( 'Retention', 'marketbasketanalysis' ),
			static function (): void {
				echo '<p>' . esc_html__( 'How long old mining job records are kept before the daily purge cron deletes them.', 'marketbasketanalysis' ) . '</p>';
			},
			self::SLUG
		);
		add_settings_field(
			'mbawoo_keep_jobs_days',
			__( 'Keep jobs (days)', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION_RETENTION,
			array(
				'option'      => 'mbawoo_keep_jobs_days',
				'step'        => '1',
				'min'         => 1,
				'max'         => 3650,
				// 1..3650 is far too wide to enumerate; offer common retention
				// windows (month through ten years) and keep any saved value.
				'choices'     => array( 30, 60, 90, 180, 365, 730, 1095, 1825, 3650 ),
				'description' => __( 'Jobs older than this are purged on the next daily cron tick. Default 90.', 'marketbasketanalysis' ),
			)
		);

		// Notifications. All three fields are opt-in; an empty value
		// silences that channel. Email goes through wp_mail, webhook
		// through wp_safe_remote_post so the merchant's outbound
		// allowlist still applies.
		add_settings_section(
			self::SECTION_NOTIFICATIONS,
			__( 'Notifications', 'marketbasketanalysis' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Optional alerts when a mining job completes or fails. Leave any field blank to silence that channel.', 'marketbasketanalysis' ) . '</p>';
			},
			self::SLUG
		);
		add_settings_field(
			'mbawoo_alert_email',
			__( 'Alert email', 'marketbasketanalysis' ),
			array( $this, 'render_text_input' ),
			self::SLUG,
			self::SECTION_NOTIFICATIONS,
			array(
				'option'      => 'mbawoo_alert_email',
				'type'        => 'email',
				'description' => __( 'Recipient for high-value opportunity emails. Failures always notify here too, regardless of the score threshold below.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_min_opportunity_score',
			__( 'Minimum opportunity score', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION_NOTIFICATIONS,
			array(
				'option'      => 'mbawoo_min_opportunity_score',
				'step'        => '0.01',
				'min'         => 0,
				'tooltip'     => __( 'A noise gate on the completion email. The email only sends when a job produces at least one opportunity scoring at or above this number. Set it to 0 to email after every successful job. Failure alerts ignore this gate.', 'marketbasketanalysis' ),
				'description' => __( 'Send the completion email only when a job emits at least one opportunity at or above this score. Default 0 means every successful job emails.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_webhook_url',
			__( 'Job completion webhook URL', 'marketbasketanalysis' ),
			array( $this, 'render_text_input' ),
			self::SLUG,
			self::SECTION_NOTIFICATIONS,
			array(
				'option'      => 'mbawoo_webhook_url',
				'type'        => 'url',
				'description' => __( 'Optional URL to receive a JSON summary on every job completion or failure. Fires regardless of opportunity score. Useful for Slack incoming webhooks or your own monitoring.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_notification_webhook_secret',
			__( 'Webhook signing secret', 'marketbasketanalysis' ),
			array( $this, 'render_webhook_secret_field' ),
			self::SLUG,
			self::SECTION_NOTIFICATIONS
		);
		// Setup tips emails: the same opt-in as the onboarding hub checkbox
		// (Email\PostInstallSequence). Off by default. Turning it on sends
		// the welcome now and schedules the follow-ups that are on; turning it off
		// clears them (option listeners in PostInstallSequence).
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence::OPT_ENABLED,
			__( 'Setup tips emails', 'marketbasketanalysis' ),
			array( $this, 'render_yes_no_select' ),
			self::SLUG,
			self::SECTION_NOTIFICATIONS,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence::OPT_ENABLED,
				'description' => \MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence::schedule_description() . ' ' . __( 'Off by default. Every email has a one-click unsubscribe link.', 'marketbasketanalysis' ),
			)
		);

		// Weekly plan email (#13 Phase 2B). Delegated to a sibling
		// class so the section's render + sanitize logic doesn't
		// inflate this monolith further. Belongs visually to the
		// General tab (SECTION_TO_TAB), which every plan can open.
		\MarketBasketAnalysis\WooCommerce\Admin\WeeklyPlanEmailSettings::register( self::GROUP, self::SLUG );

		// Product cost section: where the profit figures read cost from.
		// Renders on the General tab, on every plan (SECTION_TO_TAB).
		add_settings_section(
			self::SECTION_COST,
			__( 'Product cost', 'marketbasketanalysis' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Where product cost comes from for the profit rank. MBA reads the WooCommerce Cost of Goods Sold field when your store has it (WooCommerce 9.5 or newer, with the feature turned on under WooCommerce, Settings, Advanced, Features). If your store keeps cost in a product meta key instead (the WooCommerce Cost of Goods plugin does), set Cost mode to Product meta and name the key below; it also fills in for products the native field leaves empty. A product with no cost shows no profit figure and ranks by lift.', 'marketbasketanalysis' ) . '</p>';
			},
			self::SLUG
		);
		add_settings_field(
			'mbawoo_default_cost_mode',
			__( 'Cost mode', 'marketbasketanalysis' ),
			array( $this, 'render_cost_mode_select' ),
			self::SLUG,
			self::SECTION_COST
		);
		add_settings_field(
			'mbawoo_cost_meta_key',
			__( 'Cost meta key', 'marketbasketanalysis' ),
			array( $this, 'render_text_input' ),
			self::SLUG,
			self::SECTION_COST,
			array(
				'option'      => 'mbawoo_cost_meta_key',
				'tooltip'     => __( 'The wp_postmeta key on each product that stores its unit cost. The WooCommerce Cost of Goods plugin uses _wc_cog_cost. Read when Cost mode above is set to Product meta, for products the WooCommerce Cost of Goods Sold field does not cover.', 'marketbasketanalysis' ),
				'description' => __( 'Product meta key holding the unit cost. WC Cost of Goods uses _wc_cog_cost. Only consulted when Cost mode is set to Product meta.', 'marketbasketanalysis' ),
			)
		);

		// Scoring section. Decides which signal drives the
		// Opportunities grid sort.
		add_settings_section(
			self::SECTION_SCORING,
			__( 'Scoring', 'marketbasketanalysis' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Which signal drives the Opportunities grid score column. Engines that do not populate revenue_score (fp_growth, sql_pairs) fall back to the statistical confidence-times-lift score automatically.', 'marketbasketanalysis' ) . '</p>';
			},
			self::SLUG
		);
		add_settings_field(
			'mbawoo_default_scoring_mode',
			__( 'Scoring mode', 'marketbasketanalysis' ),
			array( $this, 'render_scoring_mode_select' ),
			self::SLUG,
			self::SECTION_SCORING
		);

		// AI. Two ways to get it, in this order of simplicity:
		//  - MBA's managed AI: included with Plus, nothing to set up. It
		//    contacts MBA's servers, so it is opt-in (one checkbox, off by
		//    default) and needs a connected Plus licence.
		//  - The merchant's own Anthropic or OpenAI key, under an Advanced
		//    heading. When a key is set it always wins: calls go from this
		//    server straight to the provider, never to MBA.
		add_settings_section(
			self::SECTION_AI,
			__( 'AI', 'marketbasketanalysis' ),
			array( $this, 'render_ai_section_header' ),
			self::SLUG
		);
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient::OPT_ENABLED,
			__( "MBA's AI", 'marketbasketanalysis' ),
			array( $this, 'render_managed_ai_checkbox' ),
			self::SLUG,
			self::SECTION_AI
		);
		add_settings_section(
			self::SECTION_AI_OWN,
			__( 'Advanced: Use your own AI key instead', 'marketbasketanalysis' ),
			array( $this, 'render_ai_own_section_header' ),
			self::SLUG
		);
		add_settings_field(
			'mbawoo_ai_provider',
			__( 'Provider', 'marketbasketanalysis' ),
			array( $this, 'render_ai_provider_select' ),
			self::SLUG,
			self::SECTION_AI_OWN
		);
		// The `class` arg gets applied to the wrapping <tr> by WordPress,
		// so an inline script in render_ai_provider_select() can show/hide
		// each row based on which provider is selected.
		add_settings_field(
			'mbawoo_ai_anthropic_api_key',
			__( 'Anthropic API key', 'marketbasketanalysis' ),
			array( $this, 'render_api_key_input' ),
			self::SLUG,
			self::SECTION_AI_OWN,
			array(
				'option'      => 'mbawoo_ai_anthropic_api_key',
				'description' => __( 'Get one at https://console.anthropic.com. Stored encrypted on your server; never sent to MBA.', 'marketbasketanalysis' ),
				'class'       => 'mbawoo-ai-row mbawoo-ai-row-anthropic',
			)
		);
		add_settings_field(
			'mbawoo_ai_anthropic_model',
			__( 'Anthropic model', 'marketbasketanalysis' ),
			array( $this, 'render_ai_model_select' ),
			self::SLUG,
			self::SECTION_AI_OWN,
			array(
				'option'      => 'mbawoo_ai_anthropic_model',
				'provider'    => 'anthropic',
				'description' => __( 'Default claude-haiku-4-5 is fast and cheap for pair scoring. Use claude-sonnet-4-6 for larger or harder catalogs.', 'marketbasketanalysis' ),
				'class'       => 'mbawoo-ai-row mbawoo-ai-row-anthropic',
			)
		);
		add_settings_field(
			'mbawoo_ai_openai_api_key',
			__( 'OpenAI API key', 'marketbasketanalysis' ),
			array( $this, 'render_api_key_input' ),
			self::SLUG,
			self::SECTION_AI_OWN,
			array(
				'option'      => 'mbawoo_ai_openai_api_key',
				'description' => __( 'Get one at https://platform.openai.com/api-keys. Stored encrypted on your server; only used when Provider is set to OpenAI.', 'marketbasketanalysis' ),
				'class'       => 'mbawoo-ai-row mbawoo-ai-row-openai',
			)
		);
		add_settings_field(
			'mbawoo_ai_openai_model',
			__( 'OpenAI model', 'marketbasketanalysis' ),
			array( $this, 'render_ai_model_select' ),
			self::SLUG,
			self::SECTION_AI_OWN,
			array(
				'option'      => 'mbawoo_ai_openai_model',
				'provider'    => 'openai',
				'description' => __( 'Default gpt-4o-mini balances cost and quality for pair scoring.', 'marketbasketanalysis' ),
				'class'       => 'mbawoo-ai-row mbawoo-ai-row-openai',
			)
		);
		add_settings_field(
			'mbawoo_ai_max_tokens',
			__( 'Max response tokens', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION_AI_OWN,
			array(
				'option'      => 'mbawoo_ai_max_tokens',
				'step'        => '256',
				'min'         => 256,
				'max'         => 16384,
				// Doubling steps across 256..16384 keep the list short; a saved
				// off-list value (e.g. 4096) stays selectable.
				'choices'     => array( 256, 512, 1024, 2048, 4096, 8192, 12288, 16384 ),
				'description' => __( 'Upper bound on the LLM response size. 4096 fits ~100 pair recommendations. Raise for very large catalogs.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_ai_max_products',
			__( 'Max products considered', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION_AI_OWN,
			array(
				'option'      => 'mbawoo_ai_max_products',
				'step'        => '10',
				'min'         => 10,
				'max'         => 500,
				// 10..500 in 50-point steps keeps the list short.
				'choices'     => array( 10, 25, 50, 100, 150, 200, 250, 300, 400, 500 ),
				'description' => __( 'Cap on how many products are sent to the LLM per run. Larger = more thorough but more expensive.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			'mbawoo_ai_max_pairs',
			__( 'Max pairs per run', 'marketbasketanalysis' ),
			array( $this, 'render_bounded_select' ),
			self::SLUG,
			self::SECTION_AI_OWN,
			array(
				'option'      => 'mbawoo_ai_max_pairs',
				'step'        => '10',
				'min'         => 10,
				'max'         => 500,
				// 10..500 in coarse steps keeps the list short.
				'choices'     => array( 10, 25, 50, 100, 150, 200, 250, 300, 400, 500 ),
				'description' => __( 'Hard cap on rules emitted from one AI mining run.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Service\Chat\BudgetGuard::OPT_MONTHLY_TOKEN_BUDGET,
			__( 'Monthly token budget: assistant chat', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION_AI_OWN,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Service\Chat\BudgetGuard::OPT_MONTHLY_TOKEN_BUDGET,
				'step'        => '1000',
				'min'         => 0,
				'description' => __( 'Spending guard on your own AI provider bill: the assistant stops calling the provider for the rest of the month once its usage reaches this many tokens. Set 0 for no monthly limit.', 'marketbasketanalysis' ),
			)
		);
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Service\Rationale\Budget::OPT_MONTHLY_TOKEN_BUDGET,
			__( 'Monthly token budget: storefront rationales', 'marketbasketanalysis' ),
			array( $this, 'render_number_input' ),
			self::SLUG,
			self::SECTION_AI_OWN,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Service\Rationale\Budget::OPT_MONTHLY_TOKEN_BUDGET,
				'step'        => '1000',
				'min'         => 0,
				'description' => __( 'Spending guard for the "why these go together" sentences on the storefront. Past this many tokens in a month, the plugin serves its built-in sentences instead of calling the provider. Set 0 for no monthly limit.', 'marketbasketanalysis' ),
			)
		);

		// Connect MBA Plus: the licence key field. Both builds. Plus is a
		// hosted service this plugin connects to, so there is no second
		// download; the key connects hosted services and nothing else.
		$this->register_plus_section();

	}

	/**
	 * The "Connect MBA Plus" section: one licence key field. Ships in both
	 * builds. Entering a key is opt-in and is the only thing that makes the
	 * plugin contact the MBA licence server.
	 */
	private function register_plus_section(): void {
		add_settings_section(
			self::SECTION_PRO,
			__( 'Connect MBA Plus', 'marketbasketanalysis' ),
			array( $this, 'render_plus_section_header' ),
			self::SLUG
		);
		add_settings_field(
			PlusConnection::OPT_LICENSE_KEY,
			__( 'License key', 'marketbasketanalysis' ),
			array( $this, 'render_license_field' ),
			self::SLUG,
			self::SECTION_PRO
		);
	}

	/**
	 * The header of "Connect MBA Plus": whether the store is connected,
	 * what connecting does, and exactly what is sent, to which host, and
	 * when. A store with no licence gets the one "Get Plus" link, which
	 * opens in a new tab.
	 */
	public function render_plus_section_header(): void {
		$status = ( new LicenseGate() )->current_status();
		$label  = match ( $status ) {
			LicenseGate::STATUS_ACTIVE   => __( 'Connected', 'marketbasketanalysis' ),
			LicenseGate::STATUS_INVALID  => __( 'The MBA license server did not accept this key', 'marketbasketanalysis' ),
			LicenseGate::STATUS_UNKNOWN  => __( 'Could not reach the MBA license server; hosted services are off until the check succeeds', 'marketbasketanalysis' ),
			default                       => __( 'Not connected', 'marketbasketanalysis' ),
		};
		$color = match ( $status ) {
			LicenseGate::STATUS_ACTIVE   => '#00a32a',
			LicenseGate::STATUS_INVALID  => '#d63638',
			LicenseGate::STATUS_UNKNOWN  => '#dba617',
			default                       => '#646970',
		};
		printf(
			'<p><span style="display:inline-block;padding:2px 8px;border-radius:3px;background:%s;color:#fff;font-size:11px;">%s</span></p>',
			esc_attr( $color ),
			esc_html( $label )
		);
		$step = LicenseGate::STATUS_ACTIVE === $status ? PlanSteps::current_step() : null;
		if ( $step !== null ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: plan name, e.g. Plus 500. */
					__( 'Your plan: %s.', 'marketbasketanalysis' ),
					PlanSteps::label( $step )
				)
			) . '</p>';
		}
		echo '<p>' . esc_html__( "MBA Plus is a paid service that runs on MBA's servers. There is nothing else to install: paste your license key here and this plugin connects to it. Connecting switches on the hosted services, starting with MBA's AI (you turn that on separately, on the AI tab). Everything that runs on your own server works the same with or without a key.", 'marketbasketanalysis' ) . '</p>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: host name of the MBA service. */
				__( 'What is sent: when you save a key, and about twice a day while a key is saved, the plugin sends the key, your site address and the plugin version to %s to check it. Nothing is sent while this field is empty.', 'marketbasketanalysis' ),
				PlusConnection::SERVICE_HOST
			)
		) . '</p>';
		if ( LicenseGate::STATUS_ACTIVE !== $status ) {
			echo '<p>' . wp_kses( PlusConnection::get_plus_link(), Kses::allowed() ) . '</p>';
		}
	}

	/**
	 * The licence key field. The stored key is never printed back: the
	 * field is empty, with a mask and the last four characters beside it.
	 * Leaving it empty keeps the stored key.
	 */
	public function render_license_field(): void {
		$masked = PlusConnection::masked_key();
		printf(
			'<input type="password" name="%s" value="" class="regular-text" autocomplete="off" placeholder="%s" />',
			esc_attr( PlusConnection::OPT_LICENSE_KEY ),
			esc_attr( $masked !== '' ? $masked : __( 'Paste your license key', 'marketbasketanalysis' ) )
		);
		if ( $masked !== '' ) {
			printf(
				' <label><input type="checkbox" name="%s" value="1" /> %s</label>',
				esc_attr( PlusConnection::OPT_LICENSE_KEY . '_remove' ),
				esc_html__( 'Disconnect and remove the saved key', 'marketbasketanalysis' )
			);
			echo '<p class="description">' . esc_html__( 'A key is saved. Leave the field empty to keep it, or paste a new key to replace it.', 'marketbasketanalysis' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Paste the license key from your MBA Plus email. The key is checked when you save.', 'marketbasketanalysis' ) . '</p>';
		}
	}

	/**
	 * Sanitize the licence key. An empty field keeps the stored key (the
	 * field never shows it, so empty means "unchanged"); the remove
	 * checkbox clears it.
	 *
	 * @param mixed $value
	 */
	public function sanitize_license_key( $value ): string {
		return $this->sanitize_secret( $value, PlusConnection::OPT_LICENSE_KEY, false );
	}

	/** @param mixed $value */
	public function sanitize_anthropic_key( $value ): string {
		return $this->sanitize_secret( $value, 'mbawoo_ai_anthropic_api_key', true );
	}

	/** @param mixed $value */
	public function sanitize_openai_key( $value ): string {
		return $this->sanitize_secret( $value, 'mbawoo_ai_openai_api_key', true );
	}

	/**
	 * Sanitize a secret whose field never shows the stored value.
	 *
	 *   - the "remove" checkbox of the field is ticked: the secret is cleared;
	 *   - the field is empty: the stored value is kept;
	 *   - otherwise the new value is stored, encrypted when $encrypt is set
	 *     (the provider keys, Ai\KeyVault).
	 *
	 * A value that is already encrypted passes through, because WordPress
	 * runs a sanitize callback twice when it creates an option.
	 *
	 * @param mixed  $value   The submitted value.
	 * @param string $option  The option the secret is stored in.
	 * @param bool   $encrypt Whether to encrypt it at rest.
	 */
	private function sanitize_secret( $value, string $option, bool $encrypt ): string {
		$value = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
		if ( $encrypt && \MarketBasketAnalysis\WooCommerce\Ai\KeyVault::is_encrypted( $value ) ) {
			return $value;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php verifies the settings nonce before it runs any sanitize callback.
		if ( isset( $_POST[ $option . '_remove' ] ) ) {
			return '';
		}
		if ( $value === '' ) {
			return (string) get_option( $option, '' );
		}
		return $encrypt ? \MarketBasketAnalysis\WooCommerce\Ai\KeyVault::encrypt( $value ) : $value;
	}

	/**
	 * 'yes' or 'no'. An unticked checkbox is absent from the POST, so
	 * anything that is not 'yes' is 'no'.
	 *
	 * @param mixed $value
	 */
	public function sanitize_yes_no( $value ): string {
		return 'yes' === $value ? 'yes' : 'no';
	}


	/**
	 * Render the webhook signing secret field. Two states:
	 *   - Empty: warning + Generate button.
	 *   - Set:   masked display + Regenerate button.
	 *
	 * The actual secret is never shown after generation (only the
	 * first 4 chars + ellipsis), the merchant copies it from the
	 * webhook receiver's logs the first time the webhook fires.
	 * We don't echo the full value because Settings pages are
	 * shoulder-surfing surfaces.
	 */
	public function render_webhook_secret_field(): void {
		$secret    = trim( (string) get_option( 'mbawoo_notification_webhook_secret', '' ) );
		$has_url   = trim( (string) get_option( 'mbawoo_webhook_url', '' ) ) !== '';
		$action    = admin_url( 'admin-post.php' );
		$nonce     = wp_create_nonce( 'mbawoo_regenerate_webhook_secret' );
		$btn_label = $secret === ''
			? __( 'Generate secret', 'marketbasketanalysis' )
			: __( 'Re-generate secret', 'marketbasketanalysis' );

		if ( $secret === '' ) {
			echo '<p>' . esc_html__( 'No secret set. Webhook POSTs will go out without an X-MBA-Signature header.', 'marketbasketanalysis' ) . '</p>';
			if ( $has_url ) {
				echo '<p style="color:#d63638;">'
					. esc_html__( 'Warning: you have a webhook URL configured but no signing secret. Anyone who guesses the URL can forge job notifications. Generate a secret.', 'marketbasketanalysis' )
					. '</p>';
			}
		} else {
			printf(
				'<p><code>%s%s</code></p>',
				esc_html( substr( $secret, 0, 4 ) ),
				esc_html( str_repeat( '•', 12 ) )
			);
			echo '<p class="description">'
				. esc_html__( 'Used to sign outgoing webhook POSTs in the X-MBA-Signature header (sha256=...). Configure the same secret on the receiver to verify signatures. Regenerating invalidates any deployed verifier.', 'marketbasketanalysis' )
				. '</p>';
		}
		printf(
			'<form method="post" action="%s" style="display:inline;"><input type="hidden" name="action" value="mbawoo_regenerate_webhook_secret" /><input type="hidden" name="_wpnonce" value="%s" />',
			esc_url( $action ),
			esc_attr( $nonce )
		);
		printf(
			'<button type="submit" class="button">%s</button></form>',
			esc_html( $btn_label )
		);
	}

	public function handle_regenerate_webhook_secret(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to regenerate the webhook secret.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( 'mbawoo_regenerate_webhook_secret' );
		// 64-char alphanumeric, no special chars, plenty of entropy
		// for HMAC and easy to round-trip through admin form fields.
		update_option( 'mbawoo_notification_webhook_secret', wp_generate_password( 64, false, false ) );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => self::SLUG,
					'tab'  => 'notifications',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'marketbasketanalysis' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab nav is read-only, no state change
		$requested_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
		$current_tab   = isset( self::TABS[ $requested_tab ] ) ? $requested_tab : array_key_first( self::TABS );

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MarketBasketAnalysis: Settings', 'marketbasketanalysis' ) . '</h1>';

		// Shared admin stylesheet (field info tooltips, section headings,
		// jump nav). Already enqueued in <head> on this screen by
		// AdminAssets; the call is a no-op then and a safety net otherwise.
		AdminAssets::enqueue_style();

		// Tab nav. Matches the WC settings page pattern (h2.nav-tab-wrapper).
		echo '<h2 class="nav-tab-wrapper">';
		foreach ( self::TABS as $slug => $label ) {
			$url   = add_query_arg(
				array(
					'page' => self::SLUG,
					'tab'  => $slug,
				),
				admin_url( 'admin.php' )
			);
			$class = 'nav-tab' . ( $slug === $current_tab ? ' nav-tab-active' : '' );
			printf(
				'<a href="%s" class="%s">%s</a>',
				esc_url( $url ),
				esc_attr( $class ),
				esc_html( $label )
			);
		}
		echo '</h2>';

		// Jump-link nav: one anchor per section rendered on this tab, so a
		// long settings page can be navigated section-to-section.
		$this->render_section_jump_nav( $current_tab );

		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		// Preserve the current tab through the save round-trip so
		// the post-save redirect lands the merchant back on the same
		// tab they were editing. WordPress' Settings API stuffs a
		// _wp_http_referer hidden input that respects this.
		printf( '<input type="hidden" name="mbawoo_tab" value="%s" />', esc_attr( $current_tab ) );
		$this->do_settings_sections_for_tab( $current_tab );
		submit_button();
		echo '</form>';
		$this->render_tools_links();
		echo '</div>';
	}

	/**
	 * Links to the screens that live under Settings without a menu row of
	 * their own: API keys, diagnostics and (full build) hosted mining, plus
	 * the documentation.
	 */
	private function render_tools_links(): void {
		$links = array(
			admin_url( 'admin.php?page=' . ApiKeyAdminPage::SLUG )  => __( 'API keys', 'marketbasketanalysis' ),
			admin_url( 'admin.php?page=' . DiagnosticsPage::SLUG ) => __( 'Diagnostics', 'marketbasketanalysis' ),
			// The setup hub (and its Re-run setup control) is reached from
			// here once setup is complete; Home links to it only until then.
			admin_url( 'admin.php?page=' . OnboardingHub::SLUG )   => __( 'Setup guide', 'marketbasketanalysis' ),
		);

		echo '<h2 id="mbawoo-section-tools" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">' . esc_html__( 'Support and tools', 'marketbasketanalysis' ) . '</h2>';
		echo '<p>';
		foreach ( $links as $url => $label ) {
			printf( '<a class="button" href="%s">%s</a> ', esc_url( $url ), esc_html( $label ) );
		}
		echo wp_kses( Help::link( Help::CAMPAIGN_HELP, __( 'Help and documentation', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';
	}

	/**
	 * Render only the sections (and their fields) that belong to
	 * the active tab. Mirrors WP's do_settings_sections() but filters
	 * by the SECTION_TO_TAB map. Avoids touching every existing
	 * add_settings_section() call site, which would otherwise need
	 * different page slugs per tab.
	 */
	private function do_settings_sections_for_tab( string $tab ): void {
		global $wp_settings_sections, $wp_settings_fields;


		if ( ! isset( $wp_settings_sections[ self::SLUG ] ) ) {
			return;
		}

		foreach ( (array) $wp_settings_sections[ self::SLUG ] as $section ) {
			$section_id = (string) ( $section['id'] ?? '' );
			if ( ! $this->section_renders_on_tab( $section_id, $tab ) ) {
				continue;
			}

			$anchor = self::SECTION_ANCHORS[ $section_id ] ?? '';
			if ( ! empty( $section['title'] ) ) {
				// The heading carries the stable anchor id (scroll target for
				// the jump nav) and, where mapped, a per-section "Help docs"
				// link aligned to the right of the title.
				$help_markup = $this->section_help_link( $section_id, (string) $section['title'] );
				if ( $anchor !== '' ) {
					printf(
						'<h2 id="%1$s" class="mbawoo-settings-section-heading">%2$s%3$s</h2>',
						esc_attr( $anchor ),
						esc_html( (string) $section['title'] ),
						wp_kses( $help_markup, Kses::allowed() )
					);
				} else {
					printf(
						'<h2 class="mbawoo-settings-section-heading">%1$s%2$s</h2>',
						esc_html( (string) $section['title'] ),
						wp_kses( $help_markup, Kses::allowed() )
					);
				}
			} elseif ( $anchor !== '' ) {
				// A section with no visible title still needs a scroll target,
				// so emit an empty, focusable anchor before its body.
				printf( '<span id="%s" tabindex="-1"></span>', esc_attr( $anchor ) );
			}
			if ( ! empty( $section['callback'] ) && is_callable( $section['callback'] ) ) {
				call_user_func( $section['callback'], $section );
			}

			if ( ! isset( $wp_settings_fields[ self::SLUG ][ $section_id ] ) ) {
				continue;
			}
			echo '<table class="form-table" role="presentation">';
			do_settings_fields( self::SLUG, $section_id );
			echo '</table>';
		}
	}

	/**
	 * Whether a registered section renders on the given tab. Encapsulates
	 * the tab mapping plus the retention suppression so the jump-nav and the
	 * section renderer agree on exactly which sections appear (otherwise the
	 * nav could link to a section that never renders).
	 *
	 * The Auto-mining section is now live: Cron\Dispatcher runs the
	 * order-velocity trigger (mbawoo_velocity_trigger_threshold) on the hourly
	 * cron, so merchants can see + tune those controls. The Retention section
	 * stays hidden until Dispatcher::run_retention_purge() lands; its options
	 * + cron event remain registered so a later upgrade can flip the UI on
	 * without a migration.
	 */
	private function section_renders_on_tab( string $section_id, string $tab ): bool {
		if ( ( self::SECTION_TO_TAB[ $section_id ] ?? null ) !== $tab ) {
			return false;
		}
		if ( self::SECTION_RETENTION === $section_id ) {
			return false;
		}
		return true;
	}

	/**
	 * Render the per-section "Help docs" link for a section header, or an
	 * empty string when the section has no mapped help target (the sections
	 * whose own header callback already carries a contextual help link).
	 * The link reuses the shared Help affordance (external, new-tab,
	 * UTM-tagged) and is floated to the right of the heading; its accessible
	 * name names the section so screen-reader users know which docs it opens.
	 */
	private function section_help_link( string $section_id, string $section_title ): string {
		$campaign = self::SECTION_HELP[ $section_id ] ?? '';
		if ( $campaign === '' ) {
			return '';
		}
		$label = sprintf(
			/* translators: %s: settings section title */
			__( 'Help docs: %s', 'marketbasketanalysis' ),
			$section_title
		);
		return '<span class="mbawoo-settings-section-help">'
			. Help::link( $campaign, __( 'Help docs', 'marketbasketanalysis' ) )
			. sprintf( '<span class="screen-reader-text">%s</span>', esc_html( $label ) )
			. '</span>';
	}

	/**
	 * Short, still-clear labels for the section jump-nav chips, keyed by
	 * section id. The General tab stacks six sections, several with long
	 * descriptive titles (e.g. "Bundle Builder storefront defaults"),
	 * which would wrap the chip row onto a second line. These concise labels
	 * keep the rail on one line; sections without an entry here fall back to
	 * their full section title. Built at call time because the labels are
	 * translated.
	 *
	 * @return array<string, string> Section id => short jump-nav label.
	 */
	private static function section_nav_labels(): array {
		return array(
			self::SECTION_POST_PURCHASE  => __( 'Post-purchase', 'marketbasketanalysis' ),
			self::SECTION_CART_DRAWER    => __( 'Cart drawer', 'marketbasketanalysis' ),
			self::SECTION_PLACEMENT      => __( 'Product pages', 'marketbasketanalysis' ),
			self::SECTION_PRO            => __( 'MBA Plus', 'marketbasketanalysis' ),
			self::SECTION_COST           => __( 'Product cost', 'marketbasketanalysis' ),
			self::SECTION                => __( 'Job defaults', 'marketbasketanalysis' ),
			self::SECTION_BUNDLE_BUILDER => __( 'Bundle Builder', 'marketbasketanalysis' ),
			self::SECTION_AI             => __( 'AI', 'marketbasketanalysis' ),
			self::SECTION_AI_OWN         => __( 'Your own key', 'marketbasketanalysis' ),
			\MarketBasketAnalysis\WooCommerce\Admin\WeeklyPlanEmailSettings::SECTION => __( 'Weekly email', 'marketbasketanalysis' ),
		);
	}

	/**
	 * Render the section jump-link nav for the active tab using the shared
	 * SectionNav component, so it looks and behaves identically to every
	 * other multi-section MBA admin page. One anchor per section that
	 * renders on the active tab. SectionNav itself returns nothing for
	 * one-or-zero sections.
	 */
	private function render_section_jump_nav( string $tab ): void {
		global $wp_settings_sections;

		if ( ! isset( $wp_settings_sections[ self::SLUG ] ) ) {
			return;
		}

		$sections = array();
		foreach ( (array) $wp_settings_sections[ self::SLUG ] as $section ) {
			$section_id = (string) ( $section['id'] ?? '' );
			if ( ! $this->section_renders_on_tab( $section_id, $tab ) ) {
				continue;
			}
			$anchor = self::SECTION_ANCHORS[ $section_id ] ?? '';
			$title  = (string) ( $section['title'] ?? '' );
			if ( $anchor === '' || $title === '' ) {
				continue;
			}
			// Prefer a short jump-nav label where one is defined so the chip
			// row stays on a single line on busy tabs; the full descriptive
			// title is still used for the section's own <h2> heading.
			$nav_labels = self::section_nav_labels();
			$sections[] = array(
				'id'    => $anchor,
				'label' => $nav_labels[ $section_id ] ?? $title,
			);
		}

		$nav_args = array( 'aria_label' => __( 'Jump to settings section', 'marketbasketanalysis' ) );
		echo wp_kses( SectionNav::render( $sections, $nav_args ), Kses::allowed() );

		// The settings section heading layout (title + right-aligned help
		// link) lives in the shared admin stylesheet (assets/css/admin.css)
		// next to the scroll-margin rule for these headings.
	}

	/**
	 * Render an accessible info tooltip affordance for a field: a small
	 * dashicons "help" glyph that surfaces explanatory copy on hover and on
	 * keyboard focus. Returns markup (callers splice it next to a control or
	 * inside a description). The glyph is a focusable button so keyboard
	 * users reach it; the copy lives in a title (native hover/focus tooltip)
	 * and in a visually-hidden span referenced by aria-describedby, so
	 * screen-reader users hear the same explanation the title shows.
	 *
	 * @param string $text Plain-text explanation of the field.
	 * @param string $id   Stable, unique id used for the aria-describedby
	 *                      relationship (typically the option name).
	 */
	private function field_tooltip( string $text, string $id ): string {
		if ( $text === '' || $id === '' ) {
			return '';
		}
		$describedby = $id . '-tip';
		return sprintf(
			'<button type="button" class="mbawoo-field-tip" tabindex="0" aria-describedby="%1$s" aria-label="%2$s" title="%3$s">'
				. '<span class="dashicons dashicons-editor-help" aria-hidden="true"></span></button>'
				. '<span id="%1$s" class="screen-reader-text">%4$s</span>',
			esc_attr( $describedby ),
			esc_attr__( 'More information', 'marketbasketanalysis' ),
			esc_attr( $text ),
			esc_html( $text )
		);
	}

	/**
	 * Append a field tooltip to a control's markup when the field args carry
	 * a `tooltip` string. Centralizes the "control + info glyph" pattern so
	 * the shared render helpers (number, text, select, yes/no) all gain a
	 * tooltip the same way. The id defaults to the field's option name so
	 * the aria-describedby target is stable and unique.
	 *
	 * @param array<string, mixed> $args Field args (reads `tooltip`, `option`).
	 */
	private function maybe_tooltip( array $args ): string {
		$tip = (string) ( $args['tooltip'] ?? '' );
		if ( $tip === '' ) {
			return '';
		}
		$id = (string) ( $args['option'] ?? ( $args['tooltip_id'] ?? '' ) );
		return ' ' . $this->field_tooltip( $tip, $id );
	}


	public function render_engine_select(): void {
		$current       = (string) get_option( 'mbawoo_default_engine', 'fp_growth' );

		$options = array(
			'fp_growth'       => array(
				'label'    => __( 'FP-Growth (recommended)', 'marketbasketanalysis' ),
				'disabled' => false,
			),
			'sql_pairs'       => array(
				'label'    => __( 'SQL pairs (cross-sell only, fastest at scale)', 'marketbasketanalysis' ),
				'disabled' => false,
			),
			'seasonal_cohort' => array(
				'label'    => __( 'Seasonal cohort (weights recent and in-season baskets)', 'marketbasketanalysis' ),
				'disabled' => false,
			),
			'return_aware'    => array(
				'label'    => __( 'Return-aware (down-weights frequently returned products)', 'marketbasketanalysis' ),
				'disabled' => false,
			),
			'ai_catalog'      => array(
				'label'    => __( 'AI catalog (cold-start, bring your own AI key)', 'marketbasketanalysis' ),
				'disabled' => false,
			),
		);

		echo '<select name="mbawoo_default_engine">';
		foreach ( $options as $value => $opt ) {
			printf(
				'<option value="%s"%s%s>%s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				disabled( (bool) $opt['disabled'], true, false ),
				esc_html( $opt['label'] )
			);
		}
		echo '</select>';
		$engine_tip  = __( 'The mining algorithm new jobs use. FP-Growth is the balanced default and finds multi-item bundles. SQL pairs is fastest at scale but cross-sell pairs only. Seasonal cohort weights recent and same-season baskets more heavily, so it surfaces what sells together right now. Return-aware down-weights pairs whose products are frequently returned. AI catalog mines cold-start recommendations from your catalog using your own Anthropic or OpenAI key, no order history needed.', 'marketbasketanalysis' );
		echo wp_kses( $this->field_tooltip( $engine_tip, 'mbawoo_default_engine' ), Kses::allowed() );

	}

	public function render_number_input( array $args ): void {
		$option = (string) ( $args['option'] ?? '' );
		if ( $option === '' ) {
			return;
		}
		$value = (string) get_option( $option, '' );
		if ( isset( $args['max'] ) ) {
			printf(
				'<input type="number" name="%1$s" value="%2$s" step="%3$s" min="%4$s" max="%5$s" />',
				esc_attr( $option ),
				esc_attr( $value ),
				esc_attr( (string) ( $args['step'] ?? '1' ) ),
				esc_attr( (string) ( $args['min'] ?? '0' ) ),
				esc_attr( (string) $args['max'] )
			);
		} else {
			printf(
				'<input type="number" name="%1$s" value="%2$s" step="%3$s" min="%4$s" />',
				esc_attr( $option ),
				esc_attr( $value ),
				esc_attr( (string) ( $args['step'] ?? '1' ) ),
				esc_attr( (string) ( $args['min'] ?? '0' ) )
			);
		}
		echo wp_kses( $this->maybe_tooltip( $args ), Kses::allowed() );
		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $args['description'] ) );
		}
	}

	/**
	 * Render a bounded numeric field as a <select> of the allowed values
	 * instead of a free number input. Used for fields with a documented
	 * min..max range where every valid choice is enumerable (item-count
	 * caps, discrete thresholds). The control swap preserves the existing
	 * option name and the save-time sanitizer, so nothing about how the
	 * value is stored or validated changes; we only constrain the input
	 * to the allowed set.
	 *
	 * The choice list comes from either:
	 *   - an explicit `choices` array (ordered allowed values), for ranges
	 *     where evenly-stepped values would read oddly (e.g. day windows),
	 *     or
	 *   - min..max walked by `select_step` (defaults to `step`), so a large
	 *     bounded range uses sensible increments rather than hundreds of
	 *     options.
	 *
	 * The currently-saved value is always present and selected, even when
	 * it falls between increments (a value saved before the swap, or one a
	 * sanitizer clamped to an off-increment bound). Float values are
	 * rendered with their natural precision so 0.5 does not become "0.50".
	 *
	 * @param array<string,mixed> $args option, min, max, step, optional
	 *                                  select_step, optional choices,
	 *                                  optional description.
	 */
	public function render_bounded_select( array $args ): void {
		$option = (string) ( $args['option'] ?? '' );
		if ( $option === '' ) {
			return;
		}

		$current = (string) get_option( $option, '' );
		$choices = $this->bounded_select_choices( $args, $current );

		printf( '<select name="%s">', esc_attr( $option ) );
		foreach ( $choices as $choice ) {
			$choice_str = (string) $choice;
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $choice_str ),
				selected( $current, $choice_str, false ),
				esc_html( $choice_str )
			);
		}
		echo '</select>';
		echo wp_kses( $this->maybe_tooltip( $args ), Kses::allowed() );

		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $args['description'] ) );
		}
	}

	/**
	 * Build the ordered list of allowed values for a bounded select. The
	 * saved value is injected (in numeric order) when it is not already on
	 * an increment boundary so the merchant's stored choice is never lost
	 * by the control swap.
	 *
	 * @param array<string,mixed> $args    Field args (see render_bounded_select).
	 * @param string              $current The currently-saved raw value.
	 * @return list<string>
	 */
	private function bounded_select_choices( array $args, string $current ): array {
		if ( isset( $args['choices'] ) && is_array( $args['choices'] ) ) {
			$values = array();
			foreach ( $args['choices'] as $choice ) {
				$values[] = $this->format_numeric_choice( (float) $choice );
			}
		} else {
			$min  = (float) ( $args['min'] ?? 0 );
			$max  = (float) ( $args['max'] ?? $min );
			$step = (float) ( $args['select_step'] ?? $args['step'] ?? 1 );
			if ( $step <= 0 ) {
				$step = 1;
			}
			$values = array();
			// Walk min..max by step. A small epsilon guards float drift so
			// the inclusive upper bound is not dropped (e.g. 0.9 + 0.1).
			for ( $v = $min; $v <= $max + ( $step / 1000 ); $v += $step ) {
				$values[] = $this->format_numeric_choice( $v );
			}
		}

		// Always keep the saved value selectable, even when it sits
		// between increments (legacy data or a sanitizer-clamped bound).
		if ( $current !== '' && is_numeric( $current ) && ! in_array( $current, $values, true ) ) {
			$values[] = $current;
			usort(
				$values,
				static fn( string $a, string $b ): int => ( (float) $a <=> (float) $b )
			);
			$values = array_values( array_unique( $values ) );
		}

		return $values;
	}

	/**
	 * Format a numeric choice for an option value: integers render with no
	 * decimal point, fractional values keep their natural precision (no
	 * trailing-zero padding), so the option values match what the
	 * sanitizers store and read.
	 */
	private function format_numeric_choice( float $value ): string {
		if ( floor( $value ) === $value ) {
			return (string) (int) $value;
		}
		// Trim float noise from repeated addition (e.g. 0.30000000004),
		// then drop any trailing zeros / dot the trim leaves behind.
		$formatted = rtrim( rtrim( number_format( $value, 4, '.', '' ), '0' ), '.' );
		return $formatted;
	}

	/**
	 * Render a free-form text/email/url input. type=email triggers
	 * the browser's email validator; type=url likewise. Plain text
	 * fallback when type is omitted.
	 */
	public function render_text_input( array $args ): void {
		$option = (string) ( $args['option'] ?? '' );
		if ( $option === '' ) {
			return;
		}
		$value = (string) get_option( $option, '' );
		$type  = (string) ( $args['type'] ?? 'text' );
		printf(
			'<input type="%1$s" name="%2$s" value="%3$s" class="regular-text" autocomplete="off" />',
			esc_attr( $type ),
			esc_attr( $option ),
			esc_attr( $value )
		);
		echo wp_kses( $this->maybe_tooltip( $args ), Kses::allowed() );
		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $args['description'] ) );
		}
	}

	/**
	 * Render a Yes/No dropdown for options stored as the literal
	 * string 'yes' or 'no'. Matches Activator's seeded values; saves
	 * us from juggling 1/0 vs '1'/'0' vs 'yes'/'no' across the codebase.
	 */
	public function render_yes_no_select( array $args ): void {
		$option = (string) ( $args['option'] ?? '' );
		if ( $option === '' ) {
			return;
		}
		$current = (string) get_option( $option, 'no' );
		printf( '<select name="%s">', esc_attr( $option ) );
		foreach ( array(
			'yes' => __( 'Yes', 'marketbasketanalysis' ),
			'no'  => __( 'No', 'marketbasketanalysis' ),
		) as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo wp_kses( $this->maybe_tooltip( $args ), Kses::allowed() );
		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $args['description'] ) );
		}
	}

	/**
	 * Render the Cost mode dropdown. 'none' is the default; merchant
	 * opts in by switching to product_meta and configuring the key.
	 */
	public function render_cost_mode_select(): void {
		$current = (string) get_option( 'mbawoo_default_cost_mode', 'none' );
		$options = array(
			'none'         => __( 'Automatic (the WooCommerce Cost of Goods Sold field, when your store has it)', 'marketbasketanalysis' ),
			'product_meta' => __( 'Product meta (also looks up cost from the meta key below)', 'marketbasketanalysis' ),
		);
		echo '<select name="mbawoo_default_cost_mode">';
		foreach ( $options as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo wp_kses(
			$this->field_tooltip(
				__( 'Where product unit cost comes from for the profit figures. Automatic reads the WooCommerce Cost of Goods Sold field. Product meta also reads each product unit cost from the meta key below, for stores that keep cost outside that field.', 'marketbasketanalysis' ),
				'mbawoo_default_cost_mode'
			),
			Kses::allowed()
		);
	}

	/**
	 * Section header for the "Default job settings" block. This section
	 * owns both the engine selector and the support/confidence/lift/max
	 * itemset thresholds, so it carries two "Learn more" links: one for
	 * choosing an engine, one for tuning the thresholds.
	 */
	public function render_mining_section_header(): void {
		echo '<p>' . esc_html__( 'These thresholds apply to new mining jobs. Per-job overrides exist for one-off tuning.', 'marketbasketanalysis' ) . '</p>';
		echo '<p class="description">';
		echo wp_kses( Help::link( Help::CAMPAIGN_MINING_ENGINE, __( 'How mining engines work', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo ' &nbsp; ';
		echo wp_kses( Help::link( Help::CAMPAIGN_THRESHOLDS, __( 'Tuning support, confidence, and lift', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';
	}

	/**
	 * Section header for the storefront cart drawer block. Explains the
	 * surface and carries a "Learn more" link to the cart-drawer section
	 * of the configuration docs (/docs/configuration#cart-drawer).
	 */
	public function render_cart_drawer_section_header(): void {
		echo '<p>' . esc_html__( 'Show a slide-out cart drawer on storefront pages with a free shipping progress bar and one to three in-cart recommendation upsells. The upsells reuse the same mined recommendations as the Frequently Bought Together widget and recompute when the cart changes. The drawer reads and updates the native WooCommerce cart, so checkout is never changed. Not shown on the checkout page.', 'marketbasketanalysis' ) . '</p>';
		echo '<p class="description">';
		echo wp_kses( Help::link( Help::CAMPAIGN_CART_DRAWER, __( 'How the cart drawer works', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';
	}

	/**
	 * The AI section header: one or two plain sentences about where the
	 * store's AI comes from right now, and, with managed AI on, this
	 * month's usage from the usage endpoint.
	 */
	public function render_ai_section_header(): void {
		$own_key   = ( new \MarketBasketAnalysis\WooCommerce\Ai\AiClientFactory() )->is_configured();
		$connected = PlusConnection::is_connected();
		$managed   = \MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient::is_available();

		if ( $own_key ) {
			echo '<p><strong>' . esc_html__( 'Your own AI key is in use.', 'marketbasketanalysis' ) . '</strong> '
				. esc_html__( "It always takes priority: AI requests go from your server straight to your provider, and nothing goes to MBA's AI.", 'marketbasketanalysis' ) . '</p>';
		} elseif ( $managed ) {
			echo '<p><strong>' . esc_html__( 'AI is included with Plus.', 'marketbasketanalysis' ) . '</strong> '
				. esc_html__( 'There is no key to set up. After each analysis, AI suggests pairs for products with no order history yet and sense-checks your top pairs.', 'marketbasketanalysis' ) . '</p>';
			$usage = self::managed_ai_usage_text();
			if ( $usage !== '' ) {
				echo '<p>' . esc_html( $usage ) . '</p>';
			}
		} elseif ( $connected ) {
			echo '<p><strong>' . esc_html__( 'AI is included with Plus.', 'marketbasketanalysis' ) . '</strong> '
				. esc_html__( 'Tick the box below to switch it on. There is no key to set up.', 'marketbasketanalysis' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'AI suggests pairs for products with no order history yet, sense-checks your top pairs, and writes bundle copy. It is included with MBA Plus with no setup, or you can use your own AI key below on any plan.', 'marketbasketanalysis' ) . '</p>';
			echo '<p>' . wp_kses( PlusConnection::get_plus_link(), Kses::allowed() ) . '</p>';
		}

		$notice = self::ai_last_status_text();
		if ( $notice !== '' && ! $own_key ) {
			echo '<p style="padding:0.5em 0.75em;background:#fcf9e8;border-left:4px solid #dba617;">' . esc_html( $notice ) . '</p>';
		}
		echo '<p class="description">';
		echo wp_kses( Help::link( Help::CAMPAIGN_AI_MODEL, __( 'How AI is used', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';
	}

	/**
	 * This month's managed AI usage in plain words, or '' when it cannot
	 * be read. Asks the usage endpoint (cached for ten minutes); only ever
	 * called when managed AI is on.
	 */
	private static function managed_ai_usage_text(): string {
		$usage = ( new \MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient() )->usage();
		if ( ! $usage['ok'] || ! isset( $usage['budget_usd'], $usage['spent_usd'] ) ) {
			return '';
		}
		$budget = (float) $usage['budget_usd'];
		$spent  = (float) $usage['spent_usd'];
		$share  = $budget > 0.0 ? (int) round( min( 1.0, $spent / $budget ) * 100 ) : 0;
		$resets = self::plain_date( (string) ( $usage['resets_on'] ?? '' ) );
		if ( $resets === '' ) {
			return sprintf(
				/* translators: %d: percentage of this month's AI allowance used. */
				__( 'This month you have used %d percent of your AI allowance.', 'marketbasketanalysis' ),
				$share
			);
		}
		return sprintf(
			/* translators: 1: percentage of this month's AI allowance used, 2: the date it resets. */
			__( 'This month you have used %1$d percent of your AI allowance. It resets on %2$s.', 'marketbasketanalysis' ),
			$share,
			$resets
		);
	}

	/**
	 * A plain sentence when the last AI step could not run, or '' when it
	 * ran or never ran. Read from a stored value; contacts no server.
	 */
	private static function ai_last_status_text(): string {
		$status = get_option( \MarketBasketAnalysis\WooCommerce\Mining\AiSuggestions::OPT_STATUS, array() );
		$code   = is_array( $status ) ? (string) ( $status['code'] ?? '' ) : '';
		$resets = is_array( $status ) ? self::plain_date( (string) ( $status['resets_on'] ?? '' ) ) : '';
		switch ( $code ) {
			case \MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient::ERROR_BUDGET_EXHAUSTED:
				return $resets !== ''
					? sprintf(
						/* translators: %s: the date the AI allowance resets. */
						__( 'This month\'s AI allowance is used up. It resets on %s. Your analysis runs as usual; only the AI suggestions pause.', 'marketbasketanalysis' ),
						$resets
					)
					: __( 'This month\'s AI allowance is used up. Your analysis runs as usual; only the AI suggestions pause.', 'marketbasketanalysis' );
			case \MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient::ERROR_PLUS_REQUIRED:
			case \MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient::ERROR_UNAUTHORIZED:
				return __( "MBA's AI did not accept this store's license on the last analysis. Check the key under Connect MBA Plus.", 'marketbasketanalysis' );
			case \MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient::ERROR_AI_UNAVAILABLE:
			case \MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient::ERROR_TRANSPORT:
				return __( "MBA's AI was not reachable on the last analysis. The analysis finished without it, and the next one tries again.", 'marketbasketanalysis' );
			default:
				return '';
		}
	}

	/** A date from the backend (YYYY-MM-DD or ISO 8601) in the site's date format, or ''. */
	private static function plain_date( string $raw ): string {
		$time = $raw !== '' ? strtotime( $raw ) : false;
		return false !== $time ? (string) date_i18n( (string) get_option( 'date_format', 'F j, Y' ), $time ) : '';
	}

	/**
	 * The managed AI opt-in. Off by default: it sends catalog text to
	 * MBA's servers, so the merchant has to tick it.
	 */
	public function render_managed_ai_checkbox(): void {
		$option = \MarketBasketAnalysis\WooCommerce\Ai\ManagedAiClient::OPT_ENABLED;
		printf(
			'<label><input type="checkbox" name="%s" value="yes"%s /> %s</label>',
			esc_attr( $option ),
			checked( get_option( $option, 'no' ), 'yes', false ),
			esc_html__( "Use MBA's AI for suggestions (sends product names, categories and prices to MBA's servers)", 'marketbasketanalysis' )
		);
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: host name of the MBA service. */
				__( 'Off by default. When on, and while MBA Plus is connected, each analysis sends your product names, first categories, prices and costs (when set) to %s, plus the names of your top pairs and how many orders held both. Customers and orders are never sent. It does nothing on a store with no connected Plus license, and nothing while your own AI key is set.', 'marketbasketanalysis' ),
				PlusConnection::SERVICE_HOST
			)
		) . '</p>';
	}

	/** The header of the Advanced own-key section. */
	public function render_ai_own_section_header(): void {
		echo '<p>'
			. esc_html__(
				"Bring your own Anthropic or OpenAI API key instead. The plugin then calls your provider directly from this server with your key, your provider bills you, and MarketBasketAnalysis never sees the key or what is sent. Your own key works on every plan and, when set, is always used in place of MBA's AI. With your own key, each analysis sends one small request to sense-check your top pairs; a whole-catalog pairing request is sent only when you start an AI pairing run.",
				'marketbasketanalysis'
			)
			. '</p>';
	}

	public function render_ai_provider_select(): void {
		$current = (string) get_option( 'mbawoo_ai_provider', 'anthropic' );
		$options = array(
			'anthropic' => __( 'Anthropic (Claude)', 'marketbasketanalysis' ),
			'openai'    => __( 'OpenAI (GPT)', 'marketbasketanalysis' ),
		);
		echo '<select name="mbawoo_ai_provider" id="mbawoo_ai_provider">';
		foreach ( $options as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '<p class="description">'
			. esc_html__( 'Which LLM provider to call. The key + model fields for the other provider stay hidden until you switch.', 'marketbasketanalysis' )
			. '</p>';

		// Show only the active provider's key + model rows. The toggle
		// ships as an enqueued footer script (assets/js/admin-settings.js);
		// add_settings_field() tags each provider's <tr> with
		// mbawoo-ai-row-anthropic / mbawoo-ai-row-openai for it to match.
		AdminAssets::enqueue_script( AdminAssets::SCRIPT_SETTINGS );
	}

	/**
	 * A provider key field. The stored key is never printed back into the
	 * form: the field is empty, with a mask and the last four characters
	 * as its placeholder. Leaving it empty keeps the stored key; the
	 * checkbox beside it removes it.
	 *
	 * @param array<string, mixed> $args
	 */
	public function render_api_key_input( array $args ): void {
		$option = (string) ( $args['option'] ?? '' );
		if ( $option === '' ) {
			return;
		}
		$masked = \MarketBasketAnalysis\WooCommerce\Ai\KeyVault::masked( $option );
		printf(
			'<input type="password" name="%s" value="" class="regular-text" autocomplete="new-password" placeholder="%s" />',
			esc_attr( $option ),
			esc_attr( $masked )
		);
		if ( $masked !== '' ) {
			printf(
				' <label><input type="checkbox" name="%s" value="1" /> %s</label>',
				esc_attr( $option . '_remove' ),
				esc_html__( 'Remove the saved key', 'marketbasketanalysis' )
			);
			echo '<p class="description">' . esc_html__( 'A key is saved. Leave the field empty to keep it, or paste a new key to replace it.', 'marketbasketanalysis' ) . '</p>';
		}
		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $args['description'] ) );
		}
	}

	public function sanitize_ai_provider( $value ): string {
		$value   = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		$allowed = array( 'anthropic', 'openai' );
		return in_array( $value, $allowed, true ) ? $value : 'anthropic';
	}

	/**
	 * Curated Anthropic model choices for the AI settings
	 * dropdown. value is the API model id, label the operator-facing
	 * name. Mirrors the BigCommerce admin's ANTHROPIC_MODELS list so
	 * the two platforms offer the same picks.
	 *
	 * @return array<string, string>
	 */
	private function anthropic_models(): array {
		return array(
			'claude-opus-4-8'   => __( 'Claude Opus 4.8 (most capable)', 'marketbasketanalysis' ),
			'claude-sonnet-4-6' => __( 'Claude Sonnet 4.6 (balanced)', 'marketbasketanalysis' ),
			'claude-haiku-4-5'  => __( 'Claude Haiku 4.5 (fast, default)', 'marketbasketanalysis' ),
			'claude-fable-5'    => __( 'Claude Fable 5', 'marketbasketanalysis' ),
		);
	}

	/**
	 * Curated OpenAI model choices for the AI settings dropdown.
	 * Mirrors the BigCommerce admin's OPENAI_MODELS list.
	 *
	 * @return array<string, string>
	 */
	private function openai_models(): array {
		return array(
			'gpt-4o'       => __( 'GPT-4o', 'marketbasketanalysis' ),
			'gpt-4o-mini'  => __( 'GPT-4o mini (default)', 'marketbasketanalysis' ),
			'gpt-4.1'      => __( 'GPT-4.1', 'marketbasketanalysis' ),
			'gpt-4.1-mini' => __( 'GPT-4.1 mini', 'marketbasketanalysis' ),
		);
	}

	/**
	 * Render a curated model <select> for the chosen provider, preserving
	 * the saved value. If the stored model isn't in the curated list (a
	 * manual override set via wp-cli or a prior free-form save) it is
	 * prepended as a "(custom)" option so the merchant's choice is never
	 * silently dropped, matching the BigCommerce admin's withCurrent
	 * helper. The model id round-trips through the existing
	 * sanitize_text_field callback registered for these options.
	 *
	 * @param array<string, mixed> $args
	 */
	public function render_ai_model_select( array $args ): void {
		$option = (string) ( $args['option'] ?? '' );
		if ( $option === '' ) {
			return;
		}
		$provider = (string) ( $args['provider'] ?? '' );
		$models   = $provider === 'openai' ? $this->openai_models() : $this->anthropic_models();

		$current = trim( (string) get_option( $option, '' ) );
		// Keep a saved-but-uncurated value selectable so a manual
		// override survives a settings save.
		if ( $current !== '' && ! isset( $models[ $current ] ) ) {
			$models = array(
				/* translators: %s: model id entered manually (not in the curated list) */
				$current => sprintf( __( '%s (custom)', 'marketbasketanalysis' ), $current ),
			) + $models;
		}

		printf( '<select name="%s">', esc_attr( $option ) );
		foreach ( $models as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( (string) $value ),
				selected( $current, (string) $value, false ),
				esc_html( (string) $label )
			);
		}
		echo '</select>';
		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $args['description'] ) );
		}
	}

	public function render_scoring_mode_select(): void {
		$current = (string) get_option( 'mbawoo_default_scoring_mode', 'revenue' );
		$options = array(
			'revenue' => __( 'Revenue (default, ranks by revenue contribution)', 'marketbasketanalysis' ),
			'profit'  => __( 'Profit (requires Cost mode set, ranks by margin)', 'marketbasketanalysis' ),
			'hybrid'  => __( 'Hybrid (blend of revenue + statistical relevance)', 'marketbasketanalysis' ),
		);
		echo '<select name="mbawoo_default_scoring_mode">';
		foreach ( $options as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo wp_kses(
			$this->field_tooltip(
				__( 'Which signal sorts the Opportunities grid. Revenue ranks by revenue contribution. Profit ranks by margin and needs Cost mode set. Hybrid blends revenue with statistical relevance. Engines without a revenue score fall back to confidence times lift automatically.', 'marketbasketanalysis' ),
				'mbawoo_default_scoring_mode'
			),
			Kses::allowed()
		);
	}

	public function sanitize_scoring_mode( $value ): string {
		$value   = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		$allowed = array( 'revenue', 'profit', 'hybrid' );
		return in_array( $value, $allowed, true ) ? $value : 'revenue';
	}

	/**
	 * Sanitize the Cost mode. options.php posts every registered option of
	 * the group, and a field on another tab arrives as null: keep the stored
	 * value then, so saving an unrelated tab never resets the cost source.
	 *
	 * @param mixed $value Raw submitted value.
	 */
	public function sanitize_cost_mode( $value ): string {
		$allowed = array( 'none', 'product_meta' );
		if ( null === $value ) {
			$stored = (string) get_option( 'mbawoo_default_cost_mode', 'none' );
			return in_array( $stored, $allowed, true ) ? $stored : 'none';
		}
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		return in_array( $value, $allowed, true ) ? $value : 'none';
	}

	/**
	 * Sanitize the cost meta key. Keeps the stored key when the field is
	 * absent from the POST (another tab was saved), like sanitize_cost_mode().
	 *
	 * @param mixed $value Raw submitted value.
	 */
	public function sanitize_cost_meta_key( $value ): string {
		if ( null === $value ) {
			return (string) get_option( 'mbawoo_cost_meta_key', '' );
		}
		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}

	public function sanitize_engine( $value ): string {
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		// EngineFactory::runnable() is the single source of truth for
		// which engines can run; ai_catalog is always in it (it runs on
		// the merchant's own AI key).
		$allowed = \MarketBasketAnalysis\WooCommerce\Mining\EngineFactory::runnable();
		if ( in_array( $value, $allowed, true ) ) {
			return $value;
		}
		return 'fp_growth';
	}

	public function sanitize_unit_float( $value ): string {
		$float = is_numeric( $value ) ? (float) $value : 0.0;
		$float = max( 0.0, min( 1.0, $float ) );
		return (string) $float;
	}

	public function sanitize_positive_float( $value ): string {
		$float = is_numeric( $value ) ? (float) $value : 0.0;
		return (string) max( 0.0, $float );
	}

	public function sanitize_positive_int( $value ): int {
		return max( 0, is_numeric( $value ) ? (int) $value : 0 );
	}

	/**
	 * Sanitize the order-velocity trigger threshold to a positive integer,
	 * defaulting to 50 on any non-numeric, zero, or negative input. Mirrors
	 * the BigCommerce resolveVelocityTriggerThreshold: a truncated positive
	 * value is kept, anything else falls back to the default so a bad value
	 * never disables the trigger.
	 */
	public function sanitize_velocity_trigger_threshold( $value ): int {
		$int = is_numeric( $value ) ? (int) $value : 0;
		return $int > 0 ? $int : Dispatcher::DEFAULT_VELOCITY_TRIGGER_THRESHOLD;
	}

	/**
	 * Clamp the post-purchase max-items value to 1..3. More than three
	 * add-on offers on a confirmation screen reads as spam, so the
	 * ceiling is enforced on save (not just at render time). Invalid /
	 * out-of-range input resets to the default of 3.
	 */
	public function sanitize_post_purchase_max_items( $value ): int {
		$int = is_numeric( $value ) ? (int) $value : 3;
		if ( $int < 1 || $int > 3 ) {
			return 3;
		}
		return $int;
	}

	/**
	 * Clamp the cart-drawer upsell max-items value to 1..3. More than
	 * three cross-sell cards in a mini-cart reads as clutter, so the
	 * ceiling is enforced on save. Invalid / out-of-range input resets
	 * to the default of 3.
	 */
	public function sanitize_cart_drawer_max_items( $value ): int {
		$int = is_numeric( $value ) ? (int) $value : 3;
		if ( $int < 1 || $int > 3 ) {
			return 3;
		}
		return $int;
	}

	public function sanitize_percent( $value ): string {
		$float = is_numeric( $value ) ? (float) $value : 0.0;
		return (string) max( 0.0, min( 100.0, $float ) );
	}

	public function sanitize_itemset_size( $value ): int {
		$int = is_numeric( $value ) ? (int) $value : 3;
		return max( 2, min( 4, $int ) );
	}

	/**
	 * Bundle Builder discount: 0..90. Above 90 is almost always a
	 * config bug (a 100%-off bundle is a giveaway, not a merchandising
	 * play); we clamp instead of erroring so the form save still goes
	 * through.
	 */
	public function sanitize_bundle_builder_discount( $value ): int {
		$int = is_numeric( $value ) ? (int) $value : 0;
		return max( 0, min( 90, $int ) );
	}

	/**
	 * Bundle Builder min items: 2..6. Below 2 isn't a bundle. Above 6
	 * stops being a UX the shopper can hold in their head.
	 */
	public function sanitize_bundle_builder_min_items( $value ): int {
		$int = is_numeric( $value ) ? (int) $value : 3;
		return max( 2, min( 6, $int ) );
	}

	/**
	 * Bundle Builder category allow-list: array of positive ints
	 * (WC product_cat term IDs). Drops anything that does not cast to
	 * a positive int. Empty array means "show on every product page"
	 * which matches the Shopify parity default.
	 *
	 * @param mixed $value
	 * @return int[]
	 */
	public function sanitize_bundle_builder_category_ids( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$ids = array();
		foreach ( $value as $raw ) {
			$id = (int) $raw;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	public function render_bundle_builder_section_header(): void {
		echo '<p>'
			. esc_html__( 'Customer-customizable bundle widget for product pages. Shoppers see the source product locked in and the top mined recommendations as togglable cards. As they toggle items, a running subtotal updates and the discount line appears once the minimum is met. Hits WooCommerce add-to-cart in a single click.', 'marketbasketanalysis' )
			. '</p>';
		echo '<p>'
			. esc_html__( 'Render the widget on a product page via the [mbawoo_bundle_builder] shortcode or by inserting the MBA Bundle Builder Gutenberg block in the product template.', 'marketbasketanalysis' )
			. '</p>';
		echo '<p>'
			. esc_html__( 'Pick a bundle type below: Recommendations (classic), Mix and match / build a box, Quantity / volume breaks, BOGO / Buy X Get Y, or Virtual bundle (group existing products with no new SKU). Only the fields for the selected type take effect.', 'marketbasketanalysis' )
			. '</p>';
		echo '<p>'
			. esc_html__( 'The discount shows in the cart as its own Bundle discount line. It combines with a coupon the shopper enters, except a coupon you marked Individual use only: that coupon applies alone.', 'marketbasketanalysis' )
			. '</p>';
	}

	/**
	 * Render the categories multi-select. Tops out at 200 categories
	 * returned (sane upper bound for a real WC catalog) so we don't
	 * blow up the page for stores with thousands of product_cat terms.
	 * Operators with very large taxonomies can still scope manually by
	 * editing the option via wp-cli.
	 */
	public function render_bundle_builder_category_multiselect(): void {
		$selected_ids = get_option( 'mbawoo_bundle_builder_category_ids', array() );
		if ( ! is_array( $selected_ids ) ) {
			$selected_ids = array();
		}
		$selected_ids = array_map( 'intval', $selected_ids );

		$terms = array();
		if ( taxonomy_exists( 'product_cat' ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => false,
					'number'     => 200,
					'orderby'    => 'name',
				)
			);
			if ( is_wp_error( $terms ) ) {
				$terms = array();
			}
		}

		echo '<select name="mbawoo_bundle_builder_category_ids[]" multiple size="8" style="min-width:260px;">';
		foreach ( $terms as $term ) {
			$id     = (int) $term->term_id;
			$is_sel = in_array( $id, $selected_ids, true );
			printf(
				'<option value="%d"%s>%s</option>',
				(int) $id,
				selected( $is_sel, true, false ),
				esc_html( (string) $term->name )
			);
		}
		echo '</select>';
		echo '<p class="description">'
			. esc_html__( 'Limit the Bundle Builder to product pages whose product is in any of these categories. Hold Cmd / Ctrl to multi-select. Leave empty to show on every product page that has the block or shortcode placed.', 'marketbasketanalysis' )
			. '</p>';
	}

	/**
	 * Bundle type discriminator. Defaults to the legacy recommendations
	 * behavior so existing sites are unaffected by the new option.
	 */
	public function sanitize_bundle_builder_type( $value ): string {
		return BundleTypes::normalize_type( is_string( $value ) ? $value : '' );
	}

	/**
	 * Build a box pick count: 1..12. Below 1 is not a box, above 12 stops
	 * being a UX the shopper can hold in their head.
	 */
	public function sanitize_bundle_builder_byob_pick_count( $value ): int {
		$int = is_numeric( $value ) ? (int) $value : 3;
		return max( 1, min( 12, $int ) );
	}

	/**
	 * A money value stored as a normalized string (matches how WC stores
	 * prices). Negative inputs clamp to 0.
	 */
	public function sanitize_bundle_builder_money( $value ): string {
		$float = is_numeric( $value ) ? (float) $value : 0.0;
		return (string) max( 0.0, $float );
	}

	/**
	 * BOGO gift discount: 0..100 (100 = free). Distinct from the legacy
	 * bundle discount which clamps to 90.
	 */
	public function sanitize_bundle_builder_get_discount( $value ): int {
		$int = is_numeric( $value ) ? (int) $value : 100;
		return max( 0, min( 100, $int ) );
	}

	/**
	 * Render the bundle-type dropdown. Labels come from BundleTypes so the
	 * admin UI and the shortcode help can never drift.
	 */
	public function render_bundle_builder_type_select(): void {
		$current = BundleTypes::current_type();
		printf( '<select name="%s">', esc_attr( BundleTypes::OPT_TYPE ) );
		foreach ( BundleTypes::labels() as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( (string) $value ),
				selected( $current, $value, false ),
				esc_html( (string) $label )
			);
		}
		echo '</select>';
		echo '<p class="description">'
			. esc_html__( 'Choose how this bundle behaves. The type specific fields below apply only to the matching type. Recommendations is the classic behavior (locked source product plus togglable mined add-ons).', 'marketbasketanalysis' )
			. '</p>';
	}

	/**
	 * Render the volume-break tier editor as a textarea, one
	 * "min_qty:discount_pct" pair per line. A textarea (not a repeater)
	 * keeps the field dependency-free and copy/pasteable, matching the
	 * plugin's no-build-step convention.
	 */
	public function render_bundle_builder_volume_breaks(): void {
		$rows = BundleTypes::sanitize_volume_breaks( get_option( BundleTypes::OPT_VOLUME_BREAKS, array() ) );
		$text = BundleTypes::volume_breaks_to_text( $rows );
		printf(
			'<textarea name="%s" rows="4" cols="30" class="large-text code" placeholder="%s">%s</textarea>',
			esc_attr( BundleTypes::OPT_VOLUME_BREAKS ),
			esc_attr( "3:5\n5:10\n10:15" ),
			esc_textarea( $text )
		);
		echo '<p class="description">'
			. esc_html__( 'Quantity / volume breaks only. One tier per line in the form min_qty:discount_pct. Example: 3:5 means buy 3 or more, save 5 percent. The cart charges this discount: it comes off as a Bundle discount line.', 'marketbasketanalysis' )
			. '</p>';
	}

	/**
	 * Render the virtual-bundle component list as a comma separated list
	 * of WooCommerce product IDs. The source product (the page the block
	 * is placed on) is always included automatically and need not be
	 * listed.
	 */
	public function render_bundle_builder_virtual_ids(): void {
		$ids   = BundleTypes::sanitize_product_ids( get_option( BundleTypes::OPT_VIRTUAL_PRODUCT_IDS, array() ) );
		$value = implode( ', ', array_map( 'strval', $ids ) );
		printf(
			'<input type="text" name="%s" value="%s" class="regular-text" autocomplete="off" placeholder="%s" />',
			esc_attr( BundleTypes::OPT_VIRTUAL_PRODUCT_IDS ),
			esc_attr( $value ),
			esc_attr( '101, 102, 103' )
		);
		echo '<p class="description">'
			. esc_html__( 'Virtual bundle only. Comma separated WooCommerce product IDs to group with the product the block is placed on. They are added together in one click with no new bundle SKU created (the same idea as a grouped product, rendered from this list). The product on the page is always included.', 'marketbasketanalysis' )
			. '</p>';
	}
}
