<?php
/**
 * Bundle Performance admin page (mbawoo-performance).
 *
 * Answers "how is each bundle I pushed actually doing?". For every PUSHED
 * bundle (a bundle proposal the merchant approved to the enabled or draft
 * state) it surfaces the per-bundle metrics the performance service
 * aggregates from the attributed-order table, the WooCommerce order-product
 * analytics lookup, and the catalog margin proxy:
 *
 *   - Summary cards: top performer, total attributed revenue + profit,
 *     bundles live, and the average attach rate.
 *   - A per-bundle table: bundle, orders, units, revenue, profit, attach
 *     rate, and the trend vs the prior period.
 *
 * Empty state: a store with no pushed bundles sees a prompt to push one from
 * the Opportunities page (and the Bundle proposals queue) to start tracking
 * performance.
 *
 * Read-only: no form submissions, so no nonce / admin-post handlers. The
 * capability check (manage_woocommerce) still gates the render. Every value
 * comes from internal compute or the merchant's own catalog, never an LLM,
 * so it is safe under esc_html without an HTML allow-list.
 *
 * WooCommerce port of the BigCommerce app.performance route
 * (packages/bigcommerce/app/routes/app.performance.tsx).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Service\Performance\BundlePerformance;

defined( 'ABSPATH' ) || exit;

final class PerformancePage {

	public const SLUG = 'mbawoo-performance';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 62 );
	}

	public function register_menu(): void {
		// The Results row of the five-entry menu; ordering is handled
		// centrally by AdminMenu::relocate_mbawoo_submenu() at priority 9999.
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Results', 'marketbasketanalysis' ),
			__( 'MBA: Results', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		global $wpdb;
		$service = BundlePerformance::from_wpdb( $wpdb );
		$window  = BundlePerformance::default_window();
		$report  = $service->compute( $window );

		$currency    = (string) $report['currency'];
		$summary     = $report['summary'];
		$bundles     = $report['bundles'];
		$has_bundles = $summary['bundles_live'] > 0;
		$window_days = (int) $window['days'];

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';

		echo '<div style="display:flex;align-items:baseline;justify-content:space-between;gap:1em;flex-wrap:wrap;">';
		echo '<h1 style="margin:0;">' . esc_html__( 'MBA: Results', 'marketbasketanalysis' ) . '</h1>';
		echo wp_kses( Help::link( Help::CAMPAIGN_INSIGHTS, __( 'How these metrics work', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</div>';

		printf(
			'<p class="description" style="margin:0.5em 0 1.5em;max-width:60em;">%s</p>',
			esc_html(
				sprintf(
					/* translators: %d: number of days in the reporting window. */
					__( 'How the bundles you pushed perform over the last %d days. Orders, units, revenue and profit come from orders attributed to each bundle.', 'marketbasketanalysis' ),
					$window_days
				)
			)
		);

		// The detailed attribution reports (per recommendation surface, with
		// CSV and JSON export) are a hidden page reached from here.
		printf(
			'<p style="margin:0 0 1.5em;"><a class="button" href="%1$s">%2$s</a></p>',
			esc_url( admin_url( 'admin.php?page=' . ReportsPage::SLUG ) ),
			esc_html__( 'Detailed reports and CSV export', 'marketbasketanalysis' )
		);

		if ( ! $has_bundles ) {
			$this->render_empty_state();
			echo '</div>';
			return;
		}

		$this->render_summary_cards( $summary, $currency, (int) $summary['bundles_live'] );
		$this->render_bundle_table( $bundles, $currency );

		echo '</div>';
	}

	/**
	 * Summary cards: top performer, attributed revenue, profit (labelled an
	 * estimate when it does not rest on real cost),
	 * bundles live, average attach rate.
	 *
	 * @param array{total_revenue:float, total_profit:float, profit_is_estimate:bool, average_attach_rate:?float, top_performer: array{name:string, revenue:float}|null} $summary
	 */
	private function render_summary_cards( array $summary, string $currency, int $bundles_live ): void {
		$top = $summary['top_performer'];

		echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:1em;margin:0 0 1.5em;">';

		$this->render_card(
			__( 'Top performer', 'marketbasketanalysis' ),
			$top !== null ? (string) $top['name'] : __( 'Not yet', 'marketbasketanalysis' ),
			$top !== null
				? sprintf(
					/* translators: %s: formatted attributed revenue. */
					__( '%s attributed', 'marketbasketanalysis' ),
					$this->money( (float) $top['revenue'], $currency )
				)
				: __( 'No attributed sales yet in this window', 'marketbasketanalysis' )
		);
		$this->render_card(
			__( 'Attributed revenue', 'marketbasketanalysis' ),
			$this->money( (float) $summary['total_revenue'], $currency ),
			sprintf(
				/* translators: %s: number of live bundles. */
				_n( 'Across %s live bundle', 'Across %s live bundles', $bundles_live, 'marketbasketanalysis' ),
				number_format_i18n( $bundles_live )
			)
		);
		$estimate = (bool) $summary['profit_is_estimate'];
		$this->render_card(
			$estimate ? __( 'Estimated profit', 'marketbasketanalysis' ) : __( 'Attributed profit', 'marketbasketanalysis' ),
			$this->money( (float) $summary['total_profit'], $currency ),
			$estimate
				? self::estimate_note()
				: __( 'Attributed revenue less the cost set on your products.', 'marketbasketanalysis' )
		);
		$this->render_card(
			__( 'Bundles live', 'marketbasketanalysis' ),
			number_format_i18n( $bundles_live ),
			__( 'Bundles you pushed from MBA opportunities', 'marketbasketanalysis' )
		);
		$this->render_card(
			__( 'Average attach rate', 'marketbasketanalysis' ),
			$this->percent_nullable( $summary['average_attach_rate'] ),
			__( 'Share of anchor orders that pulled a bundle', 'marketbasketanalysis' )
		);

		echo '</div>';
	}

	/**
	 * Per-bundle breakdown table.
	 *
	 * @param array<int, array{name:string, status:string, orders:int, units:int, revenue:float, estimated_profit:float, profit_basis:string, last_sold:?string, attach_rate:?float, trend_percent:?float}> $bundles
	 */
	private function render_bundle_table( array $bundles, string $currency ): void {
		echo '<h2>' . esc_html__( 'Per-bundle breakdown', 'marketbasketanalysis' ) . '</h2>';
		echo '<table class="widefat striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Bundle', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="text-align:right;">' . esc_html__( 'Orders', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="text-align:right;">' . esc_html__( 'Units', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="text-align:right;">' . esc_html__( 'Revenue', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="text-align:right;">' . esc_html__( 'Profit', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="text-align:right;">' . esc_html__( 'Attach rate', 'marketbasketanalysis' ) . '</th>';
		echo '<th style="text-align:right;">' . esc_html__( 'Trend', 'marketbasketanalysis' ) . '</th>';
		echo '</tr></thead><tbody>';

		$has_estimate = false;
		foreach ( $bundles as $bundle ) {
			$status_label = $bundle['status'] === \MarketBasketAnalysis\WooCommerce\Service\Mining\BundleProposalService::STATUS_ENABLED
				? __( 'Bundle enabled', 'marketbasketanalysis' )
				: __( 'Bundle drafted', 'marketbasketanalysis' );
			$last_sold    = $bundle['last_sold'] !== null
				? sprintf(
					/* translators: %s: formatted last-sold date. */
					__( ' / last sold %s', 'marketbasketanalysis' ),
					$this->format_date( (string) $bundle['last_sold'] )
				)
				: '';

			echo '<tr>';
			echo '<td><strong>' . esc_html( (string) $bundle['name'] ) . '</strong>';
			echo '<div style="color:#646970;font-size:12px;margin-top:2px;">'
				. esc_html( $status_label . $last_sold )
				. '</div></td>';
			echo '<td style="text-align:right;">' . esc_html( number_format_i18n( (int) $bundle['orders'] ) ) . '</td>';
			echo '<td style="text-align:right;">' . esc_html( number_format_i18n( (int) $bundle['units'] ) ) . '</td>';
			echo '<td style="text-align:right;"><strong>' . esc_html( $this->money( (float) $bundle['revenue'], $currency ) ) . '</strong></td>';
			echo '<td style="text-align:right;">' . esc_html( $this->money( (float) $bundle['estimated_profit'], $currency ) );
			if ( $bundle['profit_basis'] !== BundlePerformance::BASIS_COST ) {
				$has_estimate = true;
				echo '<div style="color:#646970;font-size:12px;margin-top:2px;">' . esc_html__( 'Estimate, no cost set', 'marketbasketanalysis' ) . '</div>';
			}
			echo '</td>';
			echo '<td style="text-align:right;">' . esc_html( $this->percent_nullable( $bundle['attach_rate'] ) ) . '</td>';
			echo '<td style="text-align:right;">';
			$this->render_trend( $bundle['trend_percent'] );
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		echo '<p class="description" style="margin-top:0.75em;max-width:60em;">'
			. esc_html__( 'Profit is attributed revenue less the cost set on your products.', 'marketbasketanalysis' )
			. ( $has_estimate ? ' ' . esc_html( self::estimate_note() ) : '' )
			. ' '
			. esc_html__( 'Orders, units and revenue count only orders attributed to the bundle; units are the bundle products in those orders.', 'marketbasketanalysis' )
			. ' '
			. esc_html__( 'Attach rate is the share of orders for a bundle anchor that pulled the whole bundle, and trend compares this period with the one before it.', 'marketbasketanalysis' )
			. '</p>';
	}

	/**
	 * Plain-words note for a profit figure that does not rest on real cost
	 * for every product. Shared with Home so both screens say the same thing.
	 */
	public static function estimate_note(): string {
		return sprintf(
			/* translators: %s: the assumed margin as a whole percent, for example 40. */
			__( 'This is an estimate. A bundle with a product that has no cost set uses an assumed margin (%s%% of revenue when nothing else is known) in place of real cost. Add Cost of Goods Sold to those products to see real profit.', 'marketbasketanalysis' ),
			number_format_i18n( BundlePerformance::DEFAULT_MARGIN_FRACTION * 100 )
		);
	}

	/** Render one summary metric card. */
	private function render_card( string $label, string $value, string $hint ): void {
		printf(
			'<div class="card" style="margin:0;padding:1em 1.25em;max-width:none;">'
			. '<div style="color:#646970;font-size:12px;text-transform:uppercase;letter-spacing:0.5px;">%s</div>'
			. '<div style="font-size:22px;font-weight:600;color:#1d2327;margin-top:4px;overflow-wrap:anywhere;">%s</div>'
			. '<div style="color:#646970;font-size:12px;margin-top:6px;line-height:1.4;">%s</div>'
			. '</div>',
			esc_html( $label ),
			esc_html( $value ),
			esc_html( $hint )
		);
	}

	/**
	 * Render the signed trend badge. A null trend (no prior-period baseline)
	 * reads as "New" rather than a misleading 0%.
	 */
	private function render_trend( ?float $trend_percent ): void {
		if ( $trend_percent === null ) {
			echo '<span style="color:#646970;">' . esc_html__( 'New', 'marketbasketanalysis' ) . '</span>';
			return;
		}
		$up    = $trend_percent >= 0.0;
		$color = $up ? '#1a7f37' : '#b32d2e';
		$sign  = $up ? '+' : '';
		printf(
			'<span style="color:%1$s;font-weight:600;">%2$s%3$s%%</span>',
			esc_attr( $color ),
			esc_html( $sign ),
			esc_html( number_format_i18n( $trend_percent, 0 ) )
		);
	}

	/** Empty state: prompt the merchant to push a bundle first. */
	private function render_empty_state(): void {
		echo '<div class="card" style="margin:0;padding:2em 1.5em;max-width:none;text-align:center;">';
		echo '<h2 style="margin:0 0 0.5em;">' . esc_html__( 'No bundles live yet', 'marketbasketanalysis' ) . '</h2>';
		echo '<p style="margin:0 auto;max-width:36em;color:#646970;">'
			. esc_html__( 'Push a bundle to start tracking performance. Choose Create bundle on the Opportunities page, approve it on the Bundles page, and its orders, revenue, and profit show up here as shoppers buy it.', 'marketbasketanalysis' )
			. '</p>';
		echo '<p style="margin-top:1.25em;">';
		printf(
			'<a class="button button-primary" href="%1$s">%2$s</a> <a class="button" href="%3$s">%4$s</a>',
			esc_url( admin_url( 'admin.php?page=' . OpportunitiesPage::SLUG ) ),
			esc_html__( 'Go to Opportunities', 'marketbasketanalysis' ),
			esc_url( admin_url( 'admin.php?page=' . BundleProposalsPage::SLUG ) ),
			esc_html__( 'Go to Bundles', 'marketbasketanalysis' )
		);
		echo '</p>';
		echo '</div>';
	}

	/**
	 * Format an amount in the report currency. Reuses wc_price when present
	 * (stripped of its markup so it is safe under esc_html), else a plain
	 * code + 2-decimal amount.
	 */
	private function money( float $value, string $currency ): string {
		if ( function_exists( 'wc_price' ) ) {
			return trim( wp_strip_all_tags( wc_price( $value, array( 'currency' => $currency ) ) ) );
		}
		$currency = $currency === '' ? 'USD' : $currency;
		return $currency . ' ' . number_format_i18n( $value, 2 );
	}

	/** Format a [0,1] fraction as a percent, or "n/a" when null. */
	private function percent_nullable( ?float $fraction ): string {
		if ( $fraction === null ) {
			return __( 'n/a', 'marketbasketanalysis' );
		}
		return number_format_i18n( $fraction * 100, 1 ) . '%';
	}

	/** Format a MySQL datetime to the site's date format, best-effort. */
	private function format_date( string $mysql_datetime ): string {
		$ts = strtotime( $mysql_datetime . ' UTC' );
		if ( $ts === false ) {
			return $mysql_datetime;
		}
		$format = (string) get_option( 'date_format', 'Y-m-d' );
		return wp_date( $format !== '' ? $format : 'Y-m-d', $ts );
	}
}
