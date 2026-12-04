<?php
/**
 * Small reusable "Learn more" help affordance for the MBA admin pages.
 *
 * Builds a link to the hosted documentation on
 * https://www.marketbasketanalysis.com with the in-app UTM tags the
 * marketing site expects, then renders (or returns) a compact external
 * link with a "Learn more" label + a dashicons external-link glyph. One
 * place owns the host, the UTM contract, and the escaping so the admin
 * pages don't copy-paste anchor markup per section.
 *
 * Usage:
 *   echo wp_kses( Help::link( Help::CAMPAIGN_MINING_ENGINE ), Kses::allowed() );
 *   Help::render( Help::CAMPAIGN_THRESHOLDS, __( 'How thresholds work', 'marketbasketanalysis' ) );
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

final class Help {

	/** Documentation host. All help links land here. */
	private const HOST = 'https://www.marketbasketanalysis.com';

	/** utm_source slug for this platform (mbawoo-<platform>). */
	private const UTM_SOURCE = 'mba-woocommerce';

	/** utm_medium for every in-app help link. */
	private const UTM_MEDIUM = 'in-app';

	// Campaign tags. Each maps to a documented (page, anchor, campaign)
	// target below in TARGETS. Callers pass one of these constants so a
	// typo'd campaign string can't drift from the canonical contract.
	public const CAMPAIGN_MINING_ENGINE = 'mining-engine';
	public const CAMPAIGN_THRESHOLDS    = 'mining-thresholds';
	public const CAMPAIGN_OPPORTUNITIES = 'opportunities';
	public const CAMPAIGN_BULK_ACTIONS  = 'bulk-actions';
	public const CAMPAIGN_MINING_JOBS   = 'mining-jobs';
	public const CAMPAIGN_AI_MODEL      = 'ai-model';
	public const CAMPAIGN_API_KEYS      = 'api-keys';

	// Campaign tags for the remaining admin surfaces. Same contract:
	// each maps to a (page, anchor, campaign) target in TARGETS below.
	public const CAMPAIGN_FORECASTS           = 'forecasts';
	public const CAMPAIGN_PRODUCT_FEEDS       = 'product-feeds';
	public const CAMPAIGN_WEEKLY_PLAN         = 'weekly-plan';
	public const CAMPAIGN_INSIGHTS            = 'insights';
	public const CAMPAIGN_INTEGRATIONS        = 'integrations';
	public const CAMPAIGN_DASHBOARD           = 'dashboard';
	public const CAMPAIGN_ONBOARDING          = 'onboarding';
	public const CAMPAIGN_RATIONALE_QUEUE     = 'rationale-queue';
	public const CAMPAIGN_RATIONALE_ANALYTICS = 'rationale-analytics';
	public const CAMPAIGN_AB_TESTING          = 'ab-testing';
	public const CAMPAIGN_CART_DRAWER         = 'cart-drawer';
	public const CAMPAIGN_DIAGNOSTICS         = 'diagnostics';

	// Settings-page section help targets. One per settings section so the
	// per-section "Help docs" affordance in the settings header lands on
	// the doc topic for that section rather than the generic docs root.
	public const CAMPAIGN_SETTINGS_GENERAL        = 'settings-general';
	public const CAMPAIGN_SETTINGS_POST_PURCHASE  = 'settings-post-purchase';
	public const CAMPAIGN_SETTINGS_BUNDLES        = 'settings-bundles';
	public const CAMPAIGN_SETTINGS_BUNDLE_BUILDER = 'settings-bundle-builder';
	public const CAMPAIGN_SETTINGS_RETENTION      = 'settings-retention';
	public const CAMPAIGN_SETTINGS_NOTIFICATIONS  = 'settings-notifications';
	public const CAMPAIGN_SETTINGS_COST           = 'settings-cost';
	public const CAMPAIGN_SETTINGS_SCORING        = 'settings-scoring';
	public const CAMPAIGN_SETTINGS_PRO            = 'settings-pro';

	// Generic "Help / Docs" entry point. Lands on the docs index for this
	// platform (the WooCommerce quickstart hub) rather than a per-section
	// anchor, since it is the global help affordance in the admin nav.
	public const CAMPAIGN_HELP = 'help-nav';

	/**
	 * Map of campaign tag => [ doc page path, fragment anchor ]. The query
	 * string (UTM) is appended BEFORE the #anchor so the link lands on the
	 * right doc section even before the anchors ship. Keep this in lockstep
	 * with the help-link URL contract; do not invent other doc paths here.
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	private const TARGETS = array(
		self::CAMPAIGN_MINING_ENGINE           => array( '/docs/engines', 'choosing-an-engine' ),
		self::CAMPAIGN_THRESHOLDS              => array( '/docs/configuration', 'mining-thresholds' ),
		self::CAMPAIGN_OPPORTUNITIES           => array( '/docs/configuration', 'reading-rules' ),
		self::CAMPAIGN_BULK_ACTIONS            => array( '/docs/configuration', 'bulk-actions' ),
		self::CAMPAIGN_MINING_JOBS             => array( '/docs/configuration', 'mining-jobs' ),
		self::CAMPAIGN_AI_MODEL                => array( '/docs/ai', 'choosing-a-model' ),
		self::CAMPAIGN_API_KEYS                => array( '/docs/api', '' ),
		self::CAMPAIGN_FORECASTS               => array( '/docs/configuration', 'forecasts' ),
		self::CAMPAIGN_PRODUCT_FEEDS           => array( '/docs/configuration', 'product-feeds' ),
		self::CAMPAIGN_WEEKLY_PLAN             => array( '/docs/configuration', 'weekly-plan' ),
		self::CAMPAIGN_INSIGHTS                => array( '/docs/configuration', 'insights' ),
		self::CAMPAIGN_INTEGRATIONS            => array( '/docs/configuration', 'integrations' ),
		self::CAMPAIGN_AB_TESTING              => array( '/docs/configuration', 'ab-testing' ),
		self::CAMPAIGN_CART_DRAWER             => array( '/docs/configuration', 'cart-drawer' ),
		self::CAMPAIGN_DIAGNOSTICS             => array( '/docs/configuration', 'diagnostics' ),
		// Settings-page section targets. Each lands on the configuration
		// docs at the anchor for that settings section.
		self::CAMPAIGN_SETTINGS_GENERAL        => array( '/docs/configuration', 'general' ),
		self::CAMPAIGN_SETTINGS_POST_PURCHASE  => array( '/docs/configuration', 'post-purchase-upsell' ),
		self::CAMPAIGN_SETTINGS_BUNDLES        => array( '/docs/configuration', 'bundles' ),
		self::CAMPAIGN_SETTINGS_BUNDLE_BUILDER => array( '/docs/configuration', 'bundle-builder' ),
		self::CAMPAIGN_SETTINGS_RETENTION      => array( '/docs/configuration', 'retention' ),
		self::CAMPAIGN_SETTINGS_NOTIFICATIONS  => array( '/docs/configuration', 'notifications' ),
		self::CAMPAIGN_SETTINGS_COST           => array( '/docs/configuration', 'cost' ),
		self::CAMPAIGN_SETTINGS_SCORING        => array( '/docs/configuration', 'scoring' ),
		self::CAMPAIGN_SETTINGS_PRO            => array( '/docs/configuration', 'pro-license' ),
		// Dashboard / onboarding / rationale surfaces have no dedicated
		// doc section in the map, so they land on the WooCommerce
		// quickstart with a page-specific campaign slug.
		self::CAMPAIGN_DASHBOARD               => array( '/docs/woocommerce', '' ),
		self::CAMPAIGN_ONBOARDING              => array( '/docs/woocommerce', '' ),
		self::CAMPAIGN_RATIONALE_QUEUE         => array( '/docs/woocommerce', '' ),
		self::CAMPAIGN_RATIONALE_ANALYTICS     => array( '/docs/woocommerce', '' ),
		// Global Help / Docs nav link: the WooCommerce docs hub index.
		self::CAMPAIGN_HELP                    => array( '/docs/woocommerce', '' ),
	);

	/**
	 * Build the fully-qualified, UTM-tagged documentation URL for a
	 * campaign. Query string goes before the #anchor per the contract.
	 * Unknown campaigns fall back to the docs root so a bad caller still
	 * lands somewhere useful rather than emitting a broken link.
	 */
	public static function url( string $campaign ): string {
		$target = self::TARGETS[ $campaign ] ?? array( '/docs', '' );
		$path   = $target[0];
		$anchor = $target[1];

		$query = http_build_query(
			array(
				'utm_source'   => self::UTM_SOURCE,
				'utm_medium'   => self::UTM_MEDIUM,
				'utm_campaign' => $campaign,
			)
		);

		$url = self::HOST . $path . '?' . $query;
		if ( $anchor !== '' ) {
			$url .= '#' . $anchor;
		}
		return $url;
	}

	/**
	 * Return the escaped "Learn more" anchor markup for a campaign. The
	 * link opens in a new tab (target=_blank + rel=noopener noreferrer)
	 * and carries a small dashicons external-link glyph so it reads as an
	 * outbound link. Default label is "Learn more"; pass a fuller label
	 * (e.g. "How mining engines work") where the section warrants it.
	 *
	 * Returns a string so callers can echo it inline next to a heading or
	 * splice it into an existing description paragraph.
	 */
	public static function link( string $campaign, string $label = '' ): string {
		if ( $label === '' ) {
			$label = __( 'Learn more', 'marketbasketanalysis' );
		}
		return sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer" class="mbawoo-help-link" style="text-decoration:none;white-space:nowrap;">%2$s<span class="dashicons dashicons-external" aria-hidden="true" style="font-size:14px;width:14px;height:14px;line-height:1.4;vertical-align:text-bottom;"></span></a>',
			esc_url( self::url( $campaign ) ),
			esc_html( $label )
		);
	}

	/**
	 * Echo the help link. Thin wrapper over link() for call sites that
	 * are already in echo-everything render methods.
	 */
	public static function render( string $campaign, string $label = '' ): void {
		echo wp_kses( self::link( $campaign, $label ), Kses::allowed() );
	}
}
