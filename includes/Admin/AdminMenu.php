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
use MarketBasketAnalysis\WooCommerce\Repository\BundleProposalRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;
use MarketBasketAnalysis\WooCommerce\Service\Performance\BundlePerformance;

defined( 'ABSPATH' ) || exit;

final class AdminMenu {

	public const CAPABILITY = 'manage_woocommerce';
	public const PARENT     = 'woocommerce';
	public const SLUG_ROOT  = 'mbawoo-overview';

	/**
	 * The whole menu: five entries under WooCommerce, in this order. Each
	 * page registers its own row; relocate_mbawoo_submenu() then pulls the
	 * five into one contiguous block in this order.
	 */
	public const MENU_ORDER = array(
		self::SLUG_ROOT,           // Home.
		'mbawoo-opportunities',    // Opportunities.
		'mbawoo-bundle-proposals', // Bundles.
		'mbawoo-performance',      // Results.
		'mbawoo-settings',         // Settings.
	);

	/**
	 * Pages that stay reachable but have no menu row: each is linked from
	 * the menu screen it belongs to (the value), which is also the row
	 * that stays highlighted while the hidden page is open.
	 */
	public const HIDDEN_PAGES = array(
		'mbawoo-onboarding'    => self::SLUG_ROOT,
		'mbawoo-jobs'          => self::SLUG_ROOT,
		'mbawoo-reports'       => 'mbawoo-performance',
		'mbawoo-report-metric' => 'mbawoo-performance',
		'mbawoo-api-keys'      => 'mbawoo-settings',
		'mbawoo-diagnostics'   => 'mbawoo-settings',
		'mbawoo-hosted-mining' => 'mbawoo-settings',
	);

	/**
	 * Admin pages that sit behind a feature flag, keyed by page slug, with
	 * the current state of that flag. Plugin::boot() does not wire a page
	 * whose flag is off, so it has no menu row and no handlers; a stale
	 * link to it lands on Home (redirect_retired_page()).
	 *
	 * @return array<string, bool>
	 */
	public static function flagged_pages(): array {
		$integrations = FeatureFlags::integrations_enabled();
		return array(
			'mbawoo-substitutions'           => FeatureFlags::substitutions_enabled(),
			'mbawoo-weekly-plan'             => FeatureFlags::weekly_plan_page_enabled(),
			'mbawoo-agent-queue'             => FeatureFlags::autonomous_agent_enabled(),
			'mbawoo-chat'                    => FeatureFlags::chat_enabled(),
			'mbawoo-experiments'             => FeatureFlags::experiments_enabled(),
			'mbawoo-checkout-experiments'    => FeatureFlags::experiments_enabled(),
			'mbawoo-drift-alerts'            => FeatureFlags::drift_alerts_enabled(),
			'mbawoo-forecasts'               => FeatureFlags::forecasts_enabled(),
			'mbawoo-pricing'                 => FeatureFlags::pricing_intelligence_enabled(),
			'mbawoo-rationale-queue'         => FeatureFlags::rationale_queue_enabled(),
			'mbawoo-rationale-analytics'     => FeatureFlags::rationale_analytics_enabled(),
			'mbawoo-catalog-enrichment'      => FeatureFlags::catalog_tools_enabled(),
			'mbawoo-catalog-hygiene'         => FeatureFlags::catalog_tools_enabled(),
			'mbawoo-returns-insights'        => FeatureFlags::insights_extras_enabled(),
			'mbawoo-subscription-insights'   => FeatureFlags::insights_extras_enabled(),
			'mbawoo-feeds'                   => FeatureFlags::feeds_enabled(),
			'mbawoo-integrations-notion'     => $integrations,
			'mbawoo-feature-request'         => FeatureFlags::feature_request_enabled(),
		);
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 60 );
		// Physical reorder runs at a very high priority so all other
		// plugins (WC + extensions) have already registered their
		// submenu items. We then collapse the five MBA rows into a single
		// contiguous block at the end of the WC submenu. WC's
		// add_submenu_page position param turned out unreliable for this
		// in modern-admin builds, so we re-sort directly.
		add_action( 'admin_menu', array( $this, 'relocate_mbawoo_submenu' ), 9999 );
		// A stale link to a switched-off page lands on Home. Runs on
		// admin_init, before WordPress checks the (unregistered) page.
		add_action( 'admin_init', array( $this, 'redirect_retired_page' ) );
		// Keep the owning menu row highlighted while a hidden page is open.
		add_filter( 'parent_file', array( $this, 'highlight_parent' ) );
		add_filter( 'submenu_file', array( $this, 'highlight_submenu' ) );
	}

	public function register_menu(): void {
		// Home: the first of the five rows under WooCommerce. The "MBA:"
		// prefix keeps the rows apart from WooCommerce's own Home and
		// Settings rows in the same submenu.
		// Home is always the dashboard. A store that has not finished setup
		// sees a short guide on it (render_first_run()); nothing redirects
		// Home to the setup hub.
		add_submenu_page(
			self::PARENT,
			__( 'MarketBasketAnalysis', 'marketbasketanalysis' ),
			__( 'MBA: Home', 'marketbasketanalysis' ),
			self::CAPABILITY,
			self::SLUG_ROOT,
			array( $this, 'render_overview' )
		);
	}

	/**
	 * Send a request for a switched-off admin page to Home. The page is not
	 * registered while its flag is off, so without this WordPress answers a
	 * bookmarked or emailed link with a bare permission error.
	 */
	public function redirect_retired_page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing on the page slug; no state changes.
		$page = isset( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : '';
		if ( ! self::is_retired_page( $page ) || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG_ROOT ) );
		exit;
	}

	/** True when the slug names a flagged admin page whose flag is off. */
	public static function is_retired_page( string $slug ): bool {
		$flagged = self::flagged_pages();
		return isset( $flagged[ $slug ] ) && ! $flagged[ $slug ];
	}

	/**
	 * `parent_file` filter: a hidden page has no parent of its own, so point
	 * the admin menu at WooCommerce while one is open.
	 *
	 * @param mixed $parent_file The parent file WordPress resolved.
	 * @return mixed
	 */
	public function highlight_parent( $parent_file ) {
		global $plugin_page;
		return isset( self::HIDDEN_PAGES[ (string) $plugin_page ] ) ? self::PARENT : $parent_file;
	}

	/**
	 * `submenu_file` filter: highlight the menu row a hidden page belongs to.
	 *
	 * @param mixed $submenu_file The submenu file WordPress resolved.
	 * @return mixed
	 */
	public function highlight_submenu( $submenu_file ) {
		global $plugin_page;
		return self::HIDDEN_PAGES[ (string) $plugin_page ] ?? $submenu_file;
	}

	/**
	 * Collapse the five MBA rows into one contiguous block at the end of
	 * the WooCommerce submenu, in MENU_ORDER: Home, Opportunities, Bundles,
	 * Results, Settings. Every row is a real page link. The block renders
	 * AFTER Status, Extensions, and anything WC's modern admin injects.
	 */
	public function relocate_mbawoo_submenu(): void {
		global $submenu;
		if ( ! isset( $submenu[ self::PARENT ] ) ) {
			return;
		}

		// Extract the MBA items and remove them from their current
		// positions. Each item is the standard WP submenu tuple:
		// [ menu_title, capability, menu_slug, page_title, classes? ].
		$mbawoo_items = array();
		foreach ( $submenu[ self::PARENT ] as $position => $item ) {
			$slug = $item[2] ?? '';
			if ( in_array( $slug, self::MENU_ORDER, true ) ) {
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

		foreach ( self::MENU_ORDER as $slug ) {
			if ( isset( $mbawoo_items[ $slug ] ) ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- intentional admin submenu reorder; no core API exists.
				$submenu[ self::PARENT ][] = $mbawoo_items[ $slug ];
			}
		}
	}

	public function render_overview(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'marketbasketanalysis' ) );
		}

		global $wpdb;
		$last_job_row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT job_id, status, finished_at
				 FROM %i
				 ORDER BY created_at DESC LIMIT 1',
				$wpdb->prefix . 'mbawoo_jobs'
			),
			ARRAY_A
		);

		// Home holds three things: profit earned, the top opportunities not
		// yet live, and the last mining run. A store that has not finished
		// setup also gets the short first-run guide above them.
		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'MarketBasketAnalysis', 'marketbasketanalysis' ) . '</h1>';

		$strip_shown = $this->render_first_run( is_array( $last_job_row ) ? $last_job_row : null );
		$this->render_profit_earned();
		$this->render_top_opportunities( $strip_shown, is_array( $last_job_row ) ? (string) $last_job_row['status'] : '' );
		$this->render_last_run( is_array( $last_job_row ) ? $last_job_row : null );

		echo '</div>';
	}

	/**
	 * The "Get started" strip. It shows only while a setup step is
	 * incomplete, names that one step, and offers one action for it:
	 *
	 *   run     no analysis has run yet: "Run your first analysis", which
	 *           starts it and opens the progress screen. While it runs:
	 *           "See progress". If it failed: "Run it again".
	 *   review  an analysis is done and no bundle exists: review the results.
	 *   widget  the recommendations are not on the product pages yet.
	 *
	 * Nothing shows once every step is done or setup is marked complete.
	 *
	 * @param array<string, mixed>|null $last_job Latest job row, or null when none ran.
	 * @return bool Whether the strip was shown.
	 */
	private function render_first_run( ?array $last_job ): bool {
		if ( OnboardingHub::is_completed() ) {
			return false;
		}
		global $wpdb;
		$step = ( new OnboardingHub( $wpdb ) )->next_incomplete_step();
		if ( '' === $step ) {
			return false;
		}
		$hub_url = add_query_arg(
			array(
				'page' => OnboardingHub::SLUG,
				'step' => $step,
			),
			admin_url( 'admin.php' )
		);
		$status  = $last_job !== null ? (string) ( $last_job['status'] ?? '' ) : '';

		$run_form = false;
		if ( 'run' === $step && null === $last_job ) {
			$title    = __( 'Get started: run your first analysis', 'marketbasketanalysis' );
			$text     = __( 'MarketBasketAnalysis reads your completed orders and finds the products your customers buy together. It takes about a minute for most stores.', 'marketbasketanalysis' );
			$label    = __( 'Run your first analysis', 'marketbasketanalysis' );
			$run_form = true;
		} elseif ( 'run' === $step && 'failed' === $status ) {
			$title    = __( 'Get started: your first analysis did not finish', 'marketbasketanalysis' );
			$text     = __( 'The run stopped before it produced results. Run it again; if it stops again, the run details say why.', 'marketbasketanalysis' );
			$label    = __( 'Run it again', 'marketbasketanalysis' );
			$run_form = true;
		} elseif ( 'run' === $step ) {
			$title = __( 'Get started: your first analysis is running', 'marketbasketanalysis' );
			$text  = __( 'It keeps running while you are away. Your results appear here when it is done.', 'marketbasketanalysis' );
			$label = __( 'See progress', 'marketbasketanalysis' );
		} elseif ( 'review' === $step ) {
			$title = __( 'Next step: turn a pair into your first bundle', 'marketbasketanalysis' );
			$text  = __( 'Your analysis is done. Pick one of the pairs below and create a bundle from it.', 'marketbasketanalysis' );
			$label = __( 'Review your results', 'marketbasketanalysis' );
		} else {
			$title = __( 'Next step: show recommendations on your product pages', 'marketbasketanalysis' );
			$text  = __( 'Shoppers do not see "Frequently bought together" on your product pages yet. One click switches it on.', 'marketbasketanalysis' );
			$label = __( 'Show it on product pages', 'marketbasketanalysis' );
		}

		echo '<div class="notice notice-info inline" style="margin:1em 0 1.5em;padding:0.75em 1em;">';
		echo '<p style="margin:0 0 0.5em;"><strong>' . esc_html( $title ) . '</strong></p>';
		echo '<p style="margin:0 0 0.75em;">' . esc_html( $text ) . '</p>';
		if ( $run_form ) {
			printf( '<form method="post" action="%s" style="margin:0;">', esc_url( admin_url( 'admin-post.php' ) ) );
			wp_nonce_field( OnboardingHub::NONCE_RUN_FIRST );
			printf( '<input type="hidden" name="action" value="%s" />', esc_attr( OnboardingHub::ACTION_RUN_FIRST ) );
			printf( '<button type="submit" class="button button-primary">%s</button>', esc_html( $label ) );
			echo '</form>';
		} else {
			printf(
				'<p style="margin:0;"><a class="button button-primary" href="%s">%s</a></p>',
				esc_url( $hub_url ),
				esc_html( $label )
			);
		}
		echo '</div>';
		return true;
	}

	/**
	 * Profit earned over the last 30 days: the attributed profit the Results
	 * screen reports for the live bundles, with the revenue it came from.
	 */
	private function render_profit_earned(): void {
		global $wpdb;
		try {
			$report = BundlePerformance::from_wpdb( $wpdb )->compute( BundlePerformance::default_window() );
		} catch ( \Throwable $e ) {
			$report = null;
		}
		$profit   = $report !== null ? (float) $report['summary']['total_profit'] : 0.0;
		$revenue  = $report !== null ? (float) $report['summary']['total_revenue'] : 0.0;
		$currency = $report !== null ? (string) $report['currency'] : '';
		$estimate = $report !== null && (bool) $report['summary']['profit_is_estimate'];

		$results_url = admin_url( 'admin.php?page=' . PerformancePage::SLUG );
		echo '<div class="card" style="margin:1.5em 0;padding:1em 1.25em;max-width:60em;">';
		echo '<div style="color:#646970;font-size:12px;text-transform:uppercase;letter-spacing:0.5px;">' . esc_html(
			$estimate
				? __( 'Estimated profit earned (last 30 days)', 'marketbasketanalysis' )
				: __( 'Profit earned (last 30 days)', 'marketbasketanalysis' )
		) . '</div>';
		echo '<div style="font-size:26px;font-weight:600;color:#1d2327;margin-top:4px;">' . esc_html( $this->money( $profit, $currency ) ) . '</div>';
		echo '<div style="color:#646970;font-size:13px;margin-top:6px;line-height:1.5;">' . esc_html(
			sprintf(
				/* translators: %s: formatted revenue amount. */
				__( 'From %s in attributed revenue.', 'marketbasketanalysis' ),
				$this->money( $revenue, $currency )
			)
		);
		if ( $estimate ) {
			echo ' ' . esc_html( PerformancePage::estimate_note() );
		}
		printf(
			' <a href="%s">%s</a></div>',
			esc_url( $results_url ),
			esc_html__( 'See results', 'marketbasketanalysis' )
		);
		echo '</div>';
	}

	/** How many opportunities Home lists. */
	public const HOME_TOP = 3;

	/**
	 * The rows Home lists: the top of the rank that are not a bundle yet.
	 * A pair below the evidence floor (Mining\OpportunityRank) is never
	 * listed while any pair at or above the floor exists; a store whose
	 * pairs are all below it sees them, each with its low evidence note.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function top_opportunity_rows( OpportunityRepository $repository, BundleProposalRepository $proposals ): array {
		$rows = array();
		foreach ( $repository->list_for_home( 12 ) as $row ) {
			if ( $proposals->find_by_opportunity( (int) $row['opportunity_id'] ) !== null ) {
				continue;
			}
			$rows[] = $row;
			if ( count( $rows ) === self::HOME_TOP ) {
				break;
			}
		}
		return $rows;
	}

	/** How many AI suggestions Home lists in their own group. */
	public const HOME_AI = 3;

	/**
	 * The top three opportunities that are not a bundle yet, each with a
	 * one-click Create bundle action. Each pair shows once (the list is
	 * de-duplicated the same way as the Opportunities screen), by product
	 * name. Above the list sits at most one notice. Pairs suggested by AI
	 * follow in their own group.
	 *
	 * @param bool   $strip_shown Whether the "Get started" strip is on the screen (it is the one notice then).
	 * @param string $last_status Status of the latest run, '' when none ran.
	 */
	private function render_top_opportunities( bool $strip_shown, string $last_status ): void {
		global $wpdb;
		$repository   = new OpportunityRepository( $wpdb );
		$proposals    = new BundleProposalRepository( $wpdb );
		$transactions = $repository->latest_job_transactions();
		$summary      = $repository->summary();
		$has_profit   = OpportunityNotice::run_has_profit( $summary );

		$rows = self::top_opportunity_rows( $repository, $proposals );

		echo '<h2>' . esc_html__( 'Top opportunities not yet live', 'marketbasketanalysis' ) . '</h2>';
		if ( $rows === array() && 0 === $summary['ai'] ) {
			echo '<p>' . esc_html(
				'' === $last_status
					? __( 'Nothing here yet. Your first analysis fills this list.', 'marketbasketanalysis' )
					: __( 'Nothing waiting. Every pair found so far is already a bundle, or the last run found none.', 'marketbasketanalysis' )
			) . '</p>';
			return;
		}

		if ( ! $strip_shown ) {
			// Home shows the profit figure of its top rows on every plan,
			// so the Free preview explanation does not apply here.
			OpportunityNotice::render(
				OpportunityNotice::pick( 'failed' === $last_status, $summary, false ),
				admin_url( 'admin.php?page=' . JobsPage::SLUG )
			);
		}

		if ( $rows !== array() ) {
			echo '<table class="widefat striped" style="max-width:60em;"><tbody>';
			foreach ( $rows as $row ) {
				$times = OpportunityRepository::times_bought_together( $row, $transactions );
				$this->render_home_row(
					$row,
					sprintf(
						/* translators: %s: number of orders that contained these products together */
						_n( 'Bought together %s time', 'Bought together %s times', $times, 'marketbasketanalysis' ),
						number_format_i18n( $times )
					),
					ProfitFigure::cell_text( $row, $times, $has_profit )
				);
			}
			echo '</tbody></table>';
		}

		$ai_rows = array();
		foreach ( $repository->list_ai( 12 ) as $row ) {
			if ( $proposals->find_by_opportunity( (int) $row['opportunity_id'] ) === null ) {
				$ai_rows[] = $row;
			}
			if ( count( $ai_rows ) === self::HOME_AI ) {
				break;
			}
		}
		if ( $ai_rows !== array() ) {
			echo '<h3 style="margin-top:1.5em;">' . esc_html__( 'Suggested by AI', 'marketbasketanalysis' ) . '</h3>';
			echo '<p style="color:#646970;margin-top:0;">' . esc_html__( 'These products have no order history together yet. AI suggests them from your catalog.', 'marketbasketanalysis' ) . '</p>';
			echo '<table class="widefat striped" style="max-width:60em;"><tbody>';
			foreach ( $ai_rows as $row ) {
				$reason = trim( (string) ( $row['ai_reason'] ?? '' ) );
				$this->render_home_row(
					$row,
					$reason !== '' ? $reason : __( 'Suggested from your catalog.', 'marketbasketanalysis' ),
					ProfitFigure::cell_text( $row, 0, $has_profit )
				);
			}
			echo '</tbody></table>';
		}

		printf(
			'<p><a href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=' . OpportunitiesPage::SLUG ) ),
			esc_html__( 'See all opportunities', 'marketbasketanalysis' )
		);
	}

	/**
	 * One Home row: the product names, one line under them, the value
	 * cell, and the Create bundle action.
	 *
	 * @param array<string, mixed> $row      An opportunity row joined to its rule.
	 * @param string               $subline  The line under the names (evidence, or the AI reason).
	 * @param string               $value    The value cell text.
	 */
	private function render_home_row( array $row, string $subline, string $value ): void {
		$names = array();
		foreach ( OpportunityRepository::product_ids( $row ) as $product_id ) {
			$names[] = OpportunitiesListTable::product_name( (int) $product_id );
		}
		echo '<tr>';
		echo '<td><strong>' . esc_html( implode( ' + ', $names ) ) . '</strong>';
		echo '<div style="color:#646970;font-size:12px;margin-top:2px;">' . esc_html( $subline ) . '</div></td>';
		echo '<td style="vertical-align:middle;">' . esc_html( $value ) . '</td>';
		printf(
			'<td style="text-align:right;vertical-align:middle;"><a class="button button-primary" href="%s">%s</a></td>',
			esc_url( OpportunitiesPage::create_bundle_url( (int) $row['opportunity_id'] ) ),
			esc_html__( 'Create bundle', 'marketbasketanalysis' )
		);
		echo '</tr>';
	}

	/**
	 * One status line for the latest analysis, linking to the run detail.
	 * With no run yet it only says so: the "Get started" strip above holds
	 * the one action that starts the first analysis.
	 *
	 * @param array<string, mixed>|null $job Latest job row, or null when none ran.
	 */
	private function render_last_run( ?array $job ): void {
		$jobs_url = admin_url( 'admin.php?page=' . JobsPage::SLUG );
		echo '<h2>' . esc_html__( 'Last analysis', 'marketbasketanalysis' ) . '</h2>';
		if ( $job === null ) {
			echo '<p>' . esc_html__( 'No analysis has run yet.', 'marketbasketanalysis' ) . '</p>';
			return;
		}
		$finished = (string) ( $job['finished_at'] ?? '' );
		echo '<p>' . esc_html(
			$finished !== ''
				? sprintf(
					/* translators: 1: job number, 2: job status, 3: finish time */
					__( 'Run #%1$d: %2$s, finished %3$s.', 'marketbasketanalysis' ),
					(int) $job['job_id'],
					OnboardingHub::status_label( (string) $job['status'] ),
					$finished
				)
				: sprintf(
					/* translators: 1: job number, 2: job status */
					__( 'Run #%1$d: %2$s.', 'marketbasketanalysis' ),
					(int) $job['job_id'],
					OnboardingHub::status_label( (string) $job['status'] )
				)
		);
		printf(
			' <a href="%1$s">%2$s</a></p><p><a class="button" href="%1$s">%3$s</a></p>',
			esc_url( $jobs_url ),
			esc_html__( 'Run details', 'marketbasketanalysis' ),
			esc_html__( 'Run a new analysis', 'marketbasketanalysis' )
		);
	}

	/** Format an amount in the store currency as plain text. */
	private function money( float $value, string $currency ): string {
		if ( function_exists( 'wc_price' ) ) {
			return trim( wp_strip_all_tags( wc_price( $value, $currency !== '' ? array( 'currency' => $currency ) : array() ) ) );
		}
		return number_format_i18n( $value, 2 );
	}
}
