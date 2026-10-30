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
		'cost-scoring'  => 'Cost & Scoring',
		'notifications' => 'Notifications',
		'ai'            => 'AI Catalog Pairing',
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
		self::SECTION_POST_PURCHASE  => 'general',
		self::SECTION_CART_DRAWER    => 'general',
		self::SECTION_RETENTION      => 'general',
		self::SECTION                => 'mining',
		self::SECTION_AUTOMINE       => 'mining',
		self::SECTION_BUNDLE         => 'bundles',
		self::SECTION_BUNDLE_BUILDER => 'bundles',
		self::SECTION_COST           => 'cost-scoring',
		self::SECTION_SCORING        => 'cost-scoring',
		self::SECTION_NOTIFICATIONS  => 'notifications',
		\MarketBasketAnalysis\WooCommerce\Admin\WeeklyPlanEmailSettings::SECTION => 'notifications',
		self::SECTION_AI             => 'ai',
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
		self::SECTION_POST_PURCHASE  => 'mbawoo-section-post-purchase',
		self::SECTION_CART_DRAWER    => 'mbawoo-section-cart-drawer',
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
		// Webhook secret (re-)generate button: a tiny admin-post handler
		// that writes a fresh 64-char random string into the option then
		// redirects back to the Notifications tab.
		add_action( 'admin_post_mbawoo_regenerate_webhook_secret', array( $this, 'handle_regenerate_webhook_secret' ) );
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
			'mbawoo_alert_email'                     => 'sanitize_email',
			'mbawoo_min_opportunity_score'           => array( $this, 'sanitize_positive_float' ),
			'mbawoo_webhook_url'                     => 'esc_url_raw',
			'mbawoo_notification_webhook_secret'     => 'sanitize_text_field',
			// Opt-in setup tips emails. The sanitizer keeps the stored value
			// when another tab is saved (field absent from the POST).
			\MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence::OPT_ENABLED => array( \MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence::class, 'sanitize_setting' ),
			'mbawoo_default_cost_mode'               => array( $this, 'sanitize_cost_mode' ),
			'mbawoo_cost_meta_key'                   => 'sanitize_text_field',
			'mbawoo_default_scoring_mode'            => array( $this, 'sanitize_scoring_mode' ),
			'mbawoo_ai_provider'                     => array( $this, 'sanitize_ai_provider' ),
			'mbawoo_ai_anthropic_api_key'            => 'sanitize_text_field',
			'mbawoo_ai_anthropic_model'              => 'sanitize_text_field',
			'mbawoo_ai_openai_api_key'               => 'sanitize_text_field',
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

		// Post-purchase upsell (storefront). Surfaces 1-3 mined
		// recommendations on the WooCommerce Thank You / order-received
		// page with a one-click add-to-cart CTA. It reads the same scored
		// opportunities the PDP widget does, so it lives on the General
		// tab. On by default.
		add_settings_section(
			self::SECTION_POST_PURCHASE,
			__( 'Post-purchase upsell (storefront)', 'marketbasketanalysis' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Show recommended add-on products on the order confirmation (Thank You) page, each with a one-click add-to-cart button. Uses the same mined recommendations as the Frequently Bought Together widget. When there are no recommendations for the items just purchased, nothing renders.', 'marketbasketanalysis' ) . '</p>';
			},
			self::SLUG
		);
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Storefront\PostPurchaseRenderer::OPT_ENABLED,
			__( 'Enable post-purchase upsell', 'marketbasketanalysis' ),
			array( $this, 'render_yes_no_select' ),
			self::SLUG,
			self::SECTION_POST_PURCHASE,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Storefront\PostPurchaseRenderer::OPT_ENABLED,
				'description' => __( 'When enabled, the Thank You page shows add-on recommendations for the items just purchased. When disabled, the page renders normally with nothing extra.', 'marketbasketanalysis' ),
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
				'description' => __( 'How many recommended products to show on the Thank You page (1 to 3). Default 3.', 'marketbasketanalysis' ),
			)
		);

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
				'description' => __( 'Mix and match / build a box only. Flat price shown once the shopper has picked the required number of items. Leave at 0 to keep the running subtotal with no fixed price. The price is copy at the block layer: pair it with a WooCommerce coupon for the cart total to drop at checkout.', 'marketbasketanalysis' ),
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
				'description' => __( 'Buy X Get Y only. Discount applied to the gift item. 100 = free. The discount is copy at the block layer: pair it with a WooCommerce coupon for the price to drop at checkout.', 'marketbasketanalysis' ),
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
				'description' => __( 'Customer-facing discount copy shown when the shopper meets the minimum items threshold below. 0 = no discount copy (block still works as a multi-add). The percent is copy only at the block layer: pair it with a WooCommerce coupon (auto-applied, conditions matching items added) for the price to actually drop at checkout.', 'marketbasketanalysis' ),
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
		// the welcome now and schedules three follow-ups; turning it off
		// clears them (option listeners in PostInstallSequence).
		add_settings_field(
			\MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence::OPT_ENABLED,
			__( 'Setup tips emails', 'marketbasketanalysis' ),
			array( $this, 'render_yes_no_select' ),
			self::SLUG,
			self::SECTION_NOTIFICATIONS,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Email\PostInstallSequence::OPT_ENABLED,
				'description' => __( 'Four short setup tips emails to your address: one when you turn this on, then after 1, 3, and 7 days. Off by default. Every email has a one-click unsubscribe link.', 'marketbasketanalysis' ),
			)
		);

		// Weekly plan email (#13 Phase 2B). Delegated to a sibling
		// class so the section's render + sanitize logic doesn't
		// inflate this monolith further. Belongs visually to the
		// Notifications tab.
		\MarketBasketAnalysis\WooCommerce\Admin\WeeklyPlanEmailSettings::register( self::GROUP, self::SLUG );

		// Cost section. Unlocks margin-aware scoring on the HUI
		// engine; revenue-only engines (fp_growth, sql_pairs) ignore
		// this entirely.
		add_settings_section(
			self::SECTION_COST,
			__( 'Cost', 'marketbasketanalysis' ),
			static function (): void {
				echo '<p>' . esc_html__( 'How product cost is resolved for margin-aware scoring. WooCommerce has no native cost-per-item field; if the merchant tracks cost via a meta key (e.g. WooCommerce Cost of Goods plugin), set the key below. HUI uses (revenue - cost * qty) as its utility when this is enabled.', 'marketbasketanalysis' ) . '</p>';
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
				'tooltip'     => __( 'The wp_postmeta key on each product that stores its unit cost. The WooCommerce Cost of Goods plugin uses _wc_cog_cost. Only read when Cost mode above is set to Product meta.', 'marketbasketanalysis' ),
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

		// AI Catalog Pairing. Bring-your-own-key: the merchant
		// provides an Anthropic or OpenAI API key + model name.
		// LLM calls happen direct from this server to the provider,
		// using the merchant's own credentials. We never see the
		// key or the catalog payload.
		add_settings_section(
			self::SECTION_AI,
			__( 'AI Catalog Pairing', 'marketbasketanalysis' ),
			array( $this, 'render_ai_section_header' ),
			self::SLUG
		);
		add_settings_field(
			'mbawoo_ai_provider',
			__( 'Provider', 'marketbasketanalysis' ),
			array( $this, 'render_ai_provider_select' ),
			self::SLUG,
			self::SECTION_AI
		);
		// The `class` arg gets applied to the wrapping <tr> by WordPress,
		// so an inline script in render_ai_provider_select() can show/hide
		// each row based on which provider is selected.
		add_settings_field(
			'mbawoo_ai_anthropic_api_key',
			__( 'Anthropic API key', 'marketbasketanalysis' ),
			array( $this, 'render_api_key_input' ),
			self::SLUG,
			self::SECTION_AI,
			array(
				'option'      => 'mbawoo_ai_anthropic_api_key',
				'description' => __( 'Get one at https://console.anthropic.com. Stored in wp_options on your server; never sent to MBA.', 'marketbasketanalysis' ),
				'class'       => 'mbawoo-ai-row mbawoo-ai-row-anthropic',
			)
		);
		add_settings_field(
			'mbawoo_ai_anthropic_model',
			__( 'Anthropic model', 'marketbasketanalysis' ),
			array( $this, 'render_ai_model_select' ),
			self::SLUG,
			self::SECTION_AI,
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
			self::SECTION_AI,
			array(
				'option'      => 'mbawoo_ai_openai_api_key',
				'description' => __( 'Get one at https://platform.openai.com/api-keys. Only consulted when Provider is set to OpenAI.', 'marketbasketanalysis' ),
				'class'       => 'mbawoo-ai-row mbawoo-ai-row-openai',
			)
		);
		add_settings_field(
			'mbawoo_ai_openai_model',
			__( 'OpenAI model', 'marketbasketanalysis' ),
			array( $this, 'render_ai_model_select' ),
			self::SLUG,
			self::SECTION_AI,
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
			self::SECTION_AI,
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
			self::SECTION_AI,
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
			self::SECTION_AI,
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
			self::SECTION_AI,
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
			self::SECTION_AI,
			array(
				'option'      => \MarketBasketAnalysis\WooCommerce\Service\Rationale\Budget::OPT_MONTHLY_TOKEN_BUDGET,
				'step'        => '1000',
				'min'         => 0,
				'description' => __( 'Spending guard for the "why these go together" sentences on the storefront. Past this many tokens in a month, the plugin serves its built-in sentences instead of calling the provider. Set 0 for no monthly limit.', 'marketbasketanalysis' ),
			)
		);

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
		echo '</div>';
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
			self::SECTION                => __( 'Job defaults', 'marketbasketanalysis' ),
			self::SECTION_BUNDLE_BUILDER => __( 'Bundle Builder', 'marketbasketanalysis' ),
			self::SECTION_AI             => __( 'AI catalog', 'marketbasketanalysis' ),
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
			'none'         => __( 'None (revenue-only scoring)', 'marketbasketanalysis' ),
			'product_meta' => __( 'Product meta (looks up cost from the meta key below)', 'marketbasketanalysis' ),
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
				__( 'Where product unit cost comes from for margin-aware scoring. None ignores cost and ranks on revenue only. Product meta reads each product unit cost from the meta key below, so HUI can rank bundles by profit.', 'marketbasketanalysis' ),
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

	public function render_ai_section_header(): void {
		echo '<p>'
			. esc_html__(
				'Configure the LLM provider for the ai_catalog engine, AI bundle copy, and catalog enrichment. You bring your own Anthropic or OpenAI API key; the plugin calls the provider directly from this server using your credentials. MarketBasketAnalysis never sees the key or the catalog payload. Every AI feature is free for every tier: each needs only your provider key, and the provider bills you directly.',
				'marketbasketanalysis'
			)
			. '</p>';
		echo '<p class="description">';
		echo wp_kses( Help::link( Help::CAMPAIGN_AI_MODEL, __( 'Choosing a provider and model', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';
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
	 * Render an obfuscated password input for API keys. Like the
	 * plain text field but with input type=password so browser
	 * autofill / shoulder-surfing doesn't surface the value.
	 */
	public function render_api_key_input( array $args ): void {
		$option = (string) ( $args['option'] ?? '' );
		if ( $option === '' ) {
			return;
		}
		$value = (string) get_option( $option, '' );
		// Show a masked preview if a key is set, otherwise empty.
		// The full value is still POSTed when the merchant saves
		// the form (form re-renders with the actual value).
		printf(
			'<input type="password" name="%s" value="%s" class="regular-text" autocomplete="off" />',
			esc_attr( $option ),
			esc_attr( $value )
		);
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
	 * Curated Anthropic model choices for the AI Catalog Pairing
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
	 * Curated OpenAI model choices for the AI Catalog Pairing dropdown.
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

	public function sanitize_cost_mode( $value ): string {
		$value   = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		$allowed = array( 'none', 'product_meta' );
		return in_array( $value, $allowed, true ) ? $value : 'none';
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
			. esc_html__( 'Quantity / volume breaks only. One tier per line in the form min_qty:discount_pct. Example: 3:5 means buy 3 or more, save 5 percent. The discount is copy at the block layer: pair it with a WooCommerce coupon for the price to drop at checkout.', 'marketbasketanalysis' )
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
