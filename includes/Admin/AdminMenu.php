<?php
/**
 * Admin menu registration. Hangs the MBA section under WooCommerce,
 * matching where merchants expect to find catalog-adjacent tools.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\FeatureFlags;
use MarketBasketAnalysis\WooCommerce\Service\SubscriptionIntelligence\ChurnPredictor;

defined( 'ABSPATH' ) || exit;

final class AdminMenu {

	public const CAPABILITY = 'manage_woocommerce';
	public const PARENT     = 'woocommerce';
	public const SLUG_ROOT  = 'mbawoo-overview';

	/**
	 * CSS class marker for the standalone Help / Docs link that sits at the
	 * end of the MBA block. Keyed by assets/css/admin-menu.css to give it
	 * a distinct, secondary "help affordance" treatment (so it reads as a
	 * help link, not a normal nav tab) and by assets/js/admin-menu.js to
	 * open it in a new tab with the right rel + accessible label.
	 */
	private const HELP_LINK_CLASS = 'mbawoo-menu-help';

	/**
	 * Style + script handle for the admin-menu assets (group labels, Help /
	 * Docs treatment, new-tab enhancer). Styles and scripts are separate
	 * registries in WordPress, so one handle names both.
	 */
	public const MENU_ASSET_HANDLE = 'mbawoo-admin-menu';

	/**
	 * Grouped layout for the MBA submenu. Each entry is a group label
	 * (the section header that renders above its pages) mapped to the
	 * ordered slugs that belong under it. Every booted MBA page MUST
	 * appear here exactly once so it stays reachable; the Dashboard sits
	 * above the first header as the group root.
	 *
	 * @return array<string, list<string>>
	 */
	private function submenu_groups(): array {
		$groups = array(
			// Dashboard renders first, with no header above it.
			''                                          => array(
				'mbawoo-overview',
			),
			__( 'Insights', 'marketbasketanalysis' )    => array(
				'mbawoo-weekly-plan',
				'mbawoo-chat',
				'mbawoo-jobs',
				'mbawoo-opportunities',
				'mbawoo-substitutions',
				'mbawoo-reports',
				'mbawoo-performance',
				'mbawoo-rationale-analytics',
				'mbawoo-forecasts',
				'mbawoo-pricing',
				'mbawoo-subscription-insights',
				'mbawoo-catalog-hygiene',
				'mbawoo-returns-insights',
				'mbawoo-hosted-mining',
				'mbawoo-drift-alerts',
			),
			__( 'Storefront offers', 'marketbasketanalysis' ) => array(
				'mbawoo-feeds',
				'mbawoo-bundle-proposals',
				'mbawoo-rationale-queue',
				'mbawoo-catalog-enrichment',
			),
			__( 'Experiments', 'marketbasketanalysis' ) => array(
				'mbawoo-experiments',
				'mbawoo-checkout-experiments',
			),
			// Request a feature is its own top-level section (promoted out
			// of "More") so the in-app feedback affordance is a first-class
			// nav target rather than buried with the utility pages.
			__( 'Request a feature', 'marketbasketanalysis' ) => array(
				'mbawoo-feature-request',
			),
			// "More" carries the utility pages. Settings comes first, then
			// API keys, then the Integrations connectors (folded in from
			// what used to be a standalone top-level Integrations section).
			__( 'More', 'marketbasketanalysis' )        => array(
				'mbawoo-settings',
				'mbawoo-agent-queue',
				'mbawoo-diagnostics',
				'mbawoo-api-keys',
				'mbawoo-integrations-notion',
			),
		);

		// Four intelligence surfaces BigCommerce archived from its nav
		// (forecasts, pricing intelligence, rationale queue, rationale
		// analytics). When a surface's flag is off, drop its slug from
		// every group so its submenu row never registers, matching the
		// BigCommerce build. This is one half of a belt-and-suspenders
		// gate: each page's register_menu() also skips add_submenu_page
		// when its flag is off, so a directly-registered page stays
		// hidden too. Flip the flag in \MarketBasketAnalysis\WooCommerce\FeatureFlags to restore the
		// row with no other change here.
		//
		// Subscription insights is gated the same way, but on a per-store
		// RUNTIME signal rather than a compile-time flag: it appears only
		// when WooCommerce Subscriptions is active (the same
		// ChurnPredictor::unavailable() check the page body uses), so a
		// store with no subscriptions never sees a dead nav row. This
		// matches how the Shopify app runtime-gates its "Subscription
		// insights" link (nav/groups.ts `conditional: subscriptionInsights`).
		// SubscriptionInsightsPage::register_menu() reads the same signal,
		// so a directly-registered row stays hidden too.
		$flagged = array(
			'mbawoo-forecasts'             => FeatureFlags::forecasts_enabled(),
			'mbawoo-pricing'               => FeatureFlags::pricing_intelligence_enabled(),
			'mbawoo-rationale-queue'       => FeatureFlags::rationale_queue_enabled(),
			'mbawoo-rationale-analytics'   => FeatureFlags::rationale_analytics_enabled(),
			'mbawoo-subscription-insights' => self::subscriptions_detected(),
		);
		foreach ( $groups as $label => $slugs ) {
			$groups[ $label ] = array_values(
				array_filter(
					$slugs,
					static function ( string $slug ) use ( $flagged ): bool {
						return ! isset( $flagged[ $slug ] ) || $flagged[ $slug ];
					}
				)
			);
		}

		return $groups;
	}

	/**
	 * Is WooCommerce Subscriptions active on this store? This is the
	 * runtime signal that gates the "Subscription insights" nav row: the
	 * page itself is only useful when subscriptions exist, so the row is
	 * hidden otherwise (matching the Shopify app's conditional link and
	 * the page's own ChurnPredictor::unavailable() empty state). Reads the
	 * SAME signal SubscriptionInsightsPage uses, so the menu row and the
	 * page availability can never disagree. The check is a pair of
	 * class_exists / is_plugin_active lookups with no database round-trip,
	 * so it is cheap to call on every menu build.
	 */
	private static function subscriptions_detected(): bool {
		global $wpdb;
		return ! ( new ChurnPredictor( $wpdb ) )->unavailable();
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 60 );
		// Physical reorder runs at a very high priority so all other
		// plugins (WC + extensions) have already registered their
		// submenu items. We then collapse every MBA page into a single
		// contiguous, grouped block at the end of the WC submenu. WC's
		// add_submenu_page position param turned out unreliable for this
		// in modern-admin builds, so we re-sort directly.
		add_action( 'admin_menu', array( $this, 'relocate_mbawoo_submenu' ), 9999 );
		// Render the section labels as CSS dividers above each group's
		// first page, style the Help / Docs row, and make that external
		// link open in a new tab (WP submenu tuples have no target
		// attribute). All of it ships as enqueued files; see
		// enqueue_menu_assets().
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_menu_assets' ) );
	}

	public function register_menu(): void {
		// Top-level link under WooCommerce that lands on the overview.
		// Label "MBA: Dashboard" + the prefixed sub-labels read as a
		// visually-grouped block once relocate_mbawoo_submenu() runs.
		$hook = add_submenu_page(
			self::PARENT,
			__( 'MarketBasketAnalysis', 'marketbasketanalysis' ),
			__( 'MBA: Dashboard', 'marketbasketanalysis' ),
			self::CAPABILITY,
			self::SLUG_ROOT,
			array( $this, 'render_overview' )
		);

		// First-visit onboarding gate. Hook the redirect on the Overview
		// page's load event (fires before any admin chrome is output) so
		// wp_safe_redirect can send headers cleanly. Doing it here, not in
		// render_overview(), avoids a "headers already sent" warning. The
		// hook fires only for the Overview screen, so it can never run on
		// the hub page or an admin-post.php redirect, and the redirect
		// target (the hub) does not share this hook, so there is no loop.
		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, array( $this, 'maybe_redirect_first_visit' ) );
		}
	}

	/**
	 * Bounce a brand-new install (no completed_at / dismissed_at / step)
	 * once to the resumable setup hub. Runs on the Overview page load,
	 * before output. Once the merchant engages (dismiss or advance a
	 * step), is_first_visit() is false and the dashboard renders with a
	 * "Finish setup" banner instead.
	 */
	public function maybe_redirect_first_visit(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		if ( ! OnboardingHub::is_first_visit() ) {
			return;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . OnboardingHub::SLUG ) );
		exit;
	}

	/**
	 * Collapse every MBA-slug submenu item into a single grouped block
	 * at the end of the WC submenu: Dashboard, then labelled sections
	 * (Insights, Storefront offers, Experiments, Integrations, More).
	 *
	 * WordPress admin submenus are a flat list under one parent with no
	 * nested-menu primitive, and there is no core API for section
	 * headers. Rather than splice inert pseudo-link rows (which would add
	 * non-navigable items to the keyboard tab order), we keep every row a
	 * real, focusable page link and hang the section label off the FIRST
	 * page of each group as a CSS ::before. That keeps the submenu fully
	 * keyboard-accessible: zero dead anchors, every Tab stop resolves to
	 * a screen. The label is carried in the per-item CSS class (tuple
	 * index 4) and rendered by group_label_css().
	 *
	 * Every booted MBA page stays present and reachable; none are merged
	 * or dropped. The block renders contiguously AFTER Status,
	 * Extensions, and anything WC's modern admin injects.
	 */
	public function relocate_mbawoo_submenu(): void {
		global $submenu;
		if ( ! isset( $submenu[ self::PARENT ] ) ) {
			return;
		}

		$groups = $this->submenu_groups();

		// Flat list of every slug we own, for the extract pass.
		$owned = array();
		foreach ( $groups as $slugs ) {
			foreach ( $slugs as $slug ) {
				$owned[] = $slug;
			}
		}

		// Extract the MBA items and remove them from their current
		// positions. Each item is the standard WP submenu tuple:
		// [ menu_title, capability, menu_slug, page_title, classes? ].
		$mbawoo_items = array();
		foreach ( $submenu[ self::PARENT ] as $position => $item ) {
			$slug = $item[2] ?? '';
			if ( in_array( $slug, $owned, true ) ) {
				$mbawoo_items[ $slug ] = $item;
				unset( $submenu[ self::PARENT ][ $position ] );
			}
		}

		// Re-index the surviving (non-MBA) rows. Re-indexing with
		// array_values keeps WP happy (it expects integer keys).
		// Reordering admin submenu entries has no core API: the only
		// supported mechanism is mutating the $submenu superglobal, so
		// this override is intentional (the unset() above is part of the
		// same reorder).
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- intentional admin submenu reorder; no core API exists.
		$submenu[ self::PARENT ] = array_values( $submenu[ self::PARENT ] );

		// Re-append group by group. The first surviving page in each
		// labelled group gets a marker CSS class so its ::before renders
		// the section label; remaining pages are appended unchanged.
		$group_index = 0;
		foreach ( $groups as $label => $slugs ) {
			$rows = array();
			foreach ( $slugs as $slug ) {
				if ( isset( $mbawoo_items[ $slug ] ) ) {
					$rows[] = $mbawoo_items[ $slug ];
				}
			}
			if ( empty( $rows ) ) {
				continue;
			}
			if ( '' !== $label ) {
				$rows[0] = $this->tag_group_head( $rows[0], $group_index );
				++$group_index;
			}
			foreach ( $rows as $row ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- intentional admin submenu grouping; no core API exists.
				$submenu[ self::PARENT ][] = $row;
			}
		}

		// Pin a distinct Help / Docs link at the very end of the MBA block
		// (the wp-admin equivalent of a far-right help affordance on a
		// horizontal nav). The slug is the full external docs URL, which the
		// WP menu walker renders as a direct <a href>; capability matches
		// the rest of the block so it only shows to users who can see MBA.
		// It is a real, focusable link (keyboard reachable) and is given a
		// secondary "help" treatment + new-tab behaviour by the enqueued
		// admin-menu stylesheet and script (enqueue_menu_assets), so it
		// reads as a help link rather than a normal nav tab.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- intentional admin submenu help affordance; no core API exists.
		$submenu[ self::PARENT ][] = array(
			__( 'Help / Docs', 'marketbasketanalysis' ),
			self::CAPABILITY,
			Help::url( Help::CAMPAIGN_HELP ),
			__( 'Help / Docs', 'marketbasketanalysis' ),
			self::HELP_LINK_CLASS,
		);
	}

	/**
	 * Tag a submenu row as the head of a labelled group by appending a
	 * marker class to tuple index 4 (the per-item CSS class WP applies to
	 * the rendered <li>). The index keys the CSS rule that prints the
	 * section label; see group_label_css().
	 *
	 * @param array<int, string> $row   Standard WP submenu tuple.
	 * @param int                $index Zero-based labelled-group index.
	 * @return array<int, string>
	 */
	private function tag_group_head( array $row, int $index ): array {
		$marker   = 'mbawoo-menu-group mbawoo-menu-group-' . $index;
		$existing = isset( $row[4] ) && '' !== $row[4] ? $row[4] . ' ' : '';
		$row[4]   = $existing . $marker;
		return $row;
	}

	/**
	 * Enqueue the admin-menu stylesheet and script on the plugin's own
	 * screens only, and only for users who can see its menu rows. The
	 * dividers and the Help / Docs styling are cosmetic: on every other
	 * admin screen the rows still read as one group through their "MBA:"
	 * labels, and the Help / Docs row is still a working link.
	 *
	 * The static rules live in assets/css/admin-menu.css. The group labels
	 * are translated, so their rules are attached to the same handle with
	 * wp_add_inline_style(). The Help / Docs enhancer reads its selector and
	 * translated "opens in a new tab" hint from a small config object
	 * attached with wp_add_inline_script().
	 */
	public function enqueue_menu_assets( string $hook_suffix = '' ): void {
		if ( ! current_user_can( self::CAPABILITY ) || ! AdminAssets::is_plugin_screen( $hook_suffix ) ) {
			return;
		}

		$version = defined( 'MBAWOO_VERSION' ) ? (string) MBAWOO_VERSION : false;

		wp_enqueue_style(
			self::MENU_ASSET_HANDLE,
			plugins_url( 'assets/css/admin-menu.css', MBAWOO_PLUGIN_FILE ),
			array(),
			$version
		);
		wp_add_inline_style( self::MENU_ASSET_HANDLE, $this->group_label_css() );

		wp_enqueue_script(
			self::MENU_ASSET_HANDLE,
			plugins_url( 'assets/js/admin-menu.js', MBAWOO_PLUGIN_FILE ),
			array(),
			$version,
			true
		);
		wp_add_inline_script(
			self::MENU_ASSET_HANDLE,
			'window.mbawooAdminMenu = ' . wp_json_encode(
				array(
					'helpSelector' => '#adminmenu .' . self::HELP_LINK_CLASS . ' a',
					'newTab'       => __( '(opens in a new tab)', 'marketbasketanalysis' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * CSS rules that print each group's translated label as the ::before
	 * content above the first page of the group. Labels live in CSS content
	 * because WP gives no submenu-header primitive; they are decorative
	 * dividers above real, focusable links, so screen-reader users still
	 * reach every page directly.
	 */
	private function group_label_css(): string {
		$rules = '';
		$index = 0;
		foreach ( $this->submenu_groups() as $label => $slugs ) {
			if ( '' === $label ) {
				continue;
			}
			$rules .= sprintf(
				'#adminmenu .mbawoo-menu-group-%d::before{content:"%s";}',
				$index,
				esc_attr( (string) $label )
			);
			++$index;
		}
		return $rules;
	}

	public function render_overview(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'marketbasketanalysis' ) );
		}

		// The first-visit redirect to the setup hub runs earlier, on this
		// page's load- hook (see register_menu / maybe_redirect_first_visit),
		// so it fires before any output. By the time render_overview runs,
		// the merchant has either engaged with onboarding or finished it.

		global $wpdb;
		$opps_table = $wpdb->prefix . 'mbawoo_opportunities';
		$jobs_table = $wpdb->prefix . 'mbawoo_jobs';

		$active_opps  = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE override_dismissed = 0',
				$opps_table
			)
		);
		$last_job_row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT job_id, status, rules_emitted, transactions_analyzed, finished_at
				 FROM %i
				 ORDER BY created_at DESC LIMIT 1',
				$jobs_table
			),
			ARRAY_A
		);

		echo '<div class="wrap">';

		// Title row with a "Re-run setup" affordance. The restart link stays
		// visible even after onboarding is complete so a merchant can walk the
		// wizard again from the top. It POSTs the nonce-protected restart
		// action, which clears the onboarding cursor/skip/timestamp state and
		// reopens the hub. Mirrors the BigCommerce dashboard's "Re-run setup".
		echo '<div style="display:flex;align-items:baseline;justify-content:space-between;gap:1em;flex-wrap:wrap;">';
		echo '<h1 style="margin:0;">' . esc_html__( 'MarketBasketAnalysis', 'marketbasketanalysis' ) . '</h1>';
		$restart_confirm = __( 'Start over? This permanently deletes this store\'s mining jobs, opportunities, substitutions, and bundles, and restarts setup from the beginning. This cannot be undone.', 'marketbasketanalysis' );
		AdminAssets::enqueue_script( AdminAssets::SCRIPT_CONFIRM );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;" data-mbawoo-confirm="' . esc_attr( $restart_confirm ) . '">';
		wp_nonce_field( OnboardingHub::NONCE_RESTART );
		echo '<input type="hidden" name="action" value="' . esc_attr( OnboardingHub::ACTION_RESTART ) . '" />';
		echo '<button type="submit" class="button-link" style="background:none;border:none;color:#2271b1;text-decoration:underline;cursor:pointer;font-size:13px;font-weight:600;padding:0;">' . esc_html__( 'Re-run setup', 'marketbasketanalysis' ) . '</button>';
		echo '</form>';
		echo '</div>';

		echo '<p>' . esc_html__( 'Mine your order history for ranked bundle and cross-sell opportunities.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_DASHBOARD, __( 'Getting started with MBA', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		// The $active_opps + $last_job_row signals above still feed the
		// stat cards below. The BYO-LLM-key check that backed the old
		// Quick Start panel now lives inside OnboardingHub, so it is no
		// longer computed here.

		// Resumable "Finish setup" banner. Shows once the merchant has
		// engaged with onboarding (dismissed it OR advanced a step) but has
		// not completed it. The brand-new-install case never reaches here:
		// it is redirected to the hub above. Replaces the old non-resumable
		// OnboardingQuickStart panel. The "Resume setup" link carries the
		// persisted cursor as &step= so the merchant lands where they left.
		if ( OnboardingHub::show_finish_setup() ) {
			$resume_args = array( 'page' => OnboardingHub::SLUG );
			$cursor      = OnboardingHub::cursor();
			if ( '' !== $cursor ) {
				$resume_args['step'] = $cursor;
			}
			$resume_url = add_query_arg( $resume_args, admin_url( 'admin.php' ) );

			echo '<div class="notice notice-info" style="display:flex;align-items:center;justify-content:space-between;gap:0.75em;margin:1em 0 1.5em;padding:0.75em 1em;">';
			echo '<span>';
			echo '<strong>' . esc_html__( 'Finish setting up MarketBasketAnalysis', 'marketbasketanalysis' ) . '</strong> ';
			echo '<a href="' . esc_url( $resume_url ) . '" style="font-weight:600;text-decoration:none;">' . esc_html__( 'Resume setup', 'marketbasketanalysis' ) . '</a>';
			echo '</span>';
			echo '</div>';
		}

		echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:1em;margin:1.5em 0;">';
		$this->render_stat_card(
			__( 'Active opportunities', 'marketbasketanalysis' ),
			(string) $active_opps,
			admin_url( 'admin.php?page=' . OpportunitiesPage::SLUG )
		);
		$this->render_stat_card(
			__( 'Last job', 'marketbasketanalysis' ),
			is_array( $last_job_row )
				? sprintf( '#%d (%s)', (int) $last_job_row['job_id'], (string) $last_job_row['status'] )
				: __( 'None yet', 'marketbasketanalysis' ),
			admin_url( 'admin.php?page=' . JobsPage::SLUG )
		);
		$this->render_stat_card(
			__( 'Rules emitted (last)', 'marketbasketanalysis' ),
			is_array( $last_job_row ) ? (string) (int) $last_job_row['rules_emitted'] : '—',
			admin_url( 'admin.php?page=' . JobsPage::SLUG )
		);
		echo '</div>';

		echo '<p>';
		echo '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . JobsPage::SLUG ) ) . '">';
		esc_html_e( 'Run a mining job', 'marketbasketanalysis' );
		echo '</a> ';
		echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . OpportunitiesPage::SLUG ) ) . '">';
		esc_html_e( 'View opportunities', 'marketbasketanalysis' );
		echo '</a>';
		echo '</p>';
		echo '</div>';
	}

	private function render_stat_card( string $label, string $value, string $href ): void {
		printf(
			'<a href="%s" class="card" style="display:block;margin:0;padding:1em 1.25em;max-width:none;text-decoration:none;">'
			. '<div style="color:#646970;font-size:12px;text-transform:uppercase;letter-spacing:0.5px;">%s</div>'
			. '<div style="font-size:22px;font-weight:600;color:#1d2327;margin-top:4px;">%s</div>'
			. '</a>',
			esc_url( $href ),
			esc_html( $label ),
			esc_html( $value )
		);
	}
}
