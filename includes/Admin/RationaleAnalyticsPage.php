<?php
/**
 * Admin "Rationale Analytics" page (#12 Phase 2B multi-platform parity).
 *
 * Three rollups:
 *   - Per-arm summary (impressions, conversions, conversion rate,
 *     AOV, lift % with 95% CI from the two-proportion z-test).
 *   - Top-converting rationales for the window.
 *   - Locale breakdown.
 *
 * Mirrors packages/shopify/app/routes/app.rationale-analytics.tsx with
 * WordPress's admin chrome.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\FeatureFlags;
use MarketBasketAnalysis\WooCommerce\Service\Rationale\Analytics;

defined( 'ABSPATH' ) || exit;

final class RationaleAnalyticsPage {

	public const SLUG = 'mbawoo-rationale-analytics';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 67 );
	}

	public function register_menu(): void {
		// Archived for BigCommerce parity. When the flag is off the
		// submenu row does not register (belt-and-suspenders with the
		// AdminMenu group filter). Flip RATIONALE_ANALYTICS_ENABLED to
		// restore it.
		if ( ! FeatureFlags::rationale_analytics_enabled() ) {
			return;
		}
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Rationale Analytics', 'marketbasketanalysis' ),
			__( 'MBA: Rationale Analytics', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			return;
		}
		// Archived for BigCommerce parity. A direct URL hit while the flag
		// is off shows a neutral "not available" screen instead of the
		// dormant page body.
		if ( ! FeatureFlags::rationale_analytics_enabled() ) {
			AdminLayout::render_unavailable();
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter; no state change.
		$days  = isset( $_GET['days'] ) ? max( 1, min( 365, (int) $_GET['days'] ) ) : 30;
		$until = gmdate( 'Y-m-d H:i:s' );
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		global $wpdb;
		$svc     = new Analytics( $wpdb );
		$summary = $svc->get_arm_summary( $since, $until );
		$top     = $svc->get_top_converting_rationales( $since, $until, 20 );
		$locales = $svc->get_locale_breakdown( $since, $until );

		?>
		<div class="wrap" style="<?php echo esc_attr( AdminLayout::wrap_style() ); ?>">
			<h1><?php esc_html_e( 'MBA: Rationale Analytics', 'marketbasketanalysis' ); ?></h1>
			<p>
				<?php
				printf(
					/* translators: %d window days */
					esc_html__( 'Window: last %d days.', 'marketbasketanalysis' ),
					(int) $days
				);
				echo ' ';
				echo wp_kses( Help::link( Help::CAMPAIGN_RATIONALE_ANALYTICS, __( 'Reading rationale analytics', 'marketbasketanalysis' ) ), Kses::allowed() );
				?>
			</p>

			<?php
			$nav_sections = array(
				array(
					'id'    => 'mbawoo-section-per-arm-summary',
					'label' => __( 'Per-arm summary', 'marketbasketanalysis' ),
				),
				array(
					'id'    => 'mbawoo-section-top-rationales',
					'label' => __( 'Top rationales', 'marketbasketanalysis' ),
				),
				array(
					'id'    => 'mbawoo-section-locale-breakdown',
					'label' => __( 'Locale breakdown', 'marketbasketanalysis' ),
				),
			);
			echo wp_kses( SectionNav::render( $nav_sections ), Kses::allowed() );
			?>

			<h2 id="mbawoo-section-per-arm-summary" class="<?php echo esc_attr( SectionNav::TARGET_CLASS ); ?>"><?php esc_html_e( 'Per-arm summary', 'marketbasketanalysis' ); ?></h2>
			<table class="wp-list-table widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Arm', 'marketbasketanalysis' ); ?></th>
					<th><?php esc_html_e( 'Impressions', 'marketbasketanalysis' ); ?></th>
					<th><?php esc_html_e( 'Conversions', 'marketbasketanalysis' ); ?></th>
					<th><?php esc_html_e( 'Conv. rate', 'marketbasketanalysis' ); ?></th>
					<th><?php esc_html_e( 'AOV', 'marketbasketanalysis' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( empty( $summary['arms'] ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No data yet.', 'marketbasketanalysis' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $summary['arms'] as $a ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $a['arm_id'] ); ?></td>
							<td><?php echo (int) $a['impressions']; ?></td>
							<td><?php echo (int) $a['conversions']; ?></td>
							<td><?php echo esc_html( number_format( $a['conversion_rate'] * 100, 2 ) ); ?>%</td>
							<td><?php echo esc_html( number_format( $a['aov'], 2 ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
			<?php if ( $summary['lift'] ) : ?>
				<p>
					<?php esc_html_e( 'Lift (treatment vs control):', 'marketbasketanalysis' ); ?>
					<strong><?php echo esc_html( number_format( $summary['lift']['relative'] * 100, 1 ) ); ?>%</strong>
					(<?php echo esc_html__( '95% CI on absolute lift:', 'marketbasketanalysis' ); ?>
					<?php echo esc_html( number_format( $summary['lift']['ci95_lower'] * 100, 2 ) ); ?>% to
					<?php echo esc_html( number_format( $summary['lift']['ci95_upper'] * 100, 2 ) ); ?>%)
				</p>
			<?php endif; ?>

			<h2 id="mbawoo-section-top-rationales" class="<?php echo esc_attr( SectionNav::TARGET_CLASS ); ?>"><?php esc_html_e( 'Top-converting rationales', 'marketbasketanalysis' ); ?></h2>
			<table class="wp-list-table widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Sentence', 'marketbasketanalysis' ); ?></th>
					<th><?php esc_html_e( 'Pair', 'marketbasketanalysis' ); ?></th>
					<th><?php esc_html_e( 'Locale', 'marketbasketanalysis' ); ?></th>
					<th><?php esc_html_e( 'Conversions', 'marketbasketanalysis' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( empty( $top ) ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'No conversions yet.', 'marketbasketanalysis' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $top as $t ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $t['sentence'] ); ?></td>
							<td><?php echo (int) $t['product_a_id']; ?> &rarr; <?php echo (int) $t['product_b_id']; ?></td>
							<td><?php echo esc_html( (string) $t['locale'] ); ?></td>
							<td><?php echo (int) $t['conversions']; ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>

			<h2 id="mbawoo-section-locale-breakdown" class="<?php echo esc_attr( SectionNav::TARGET_CLASS ); ?>"><?php esc_html_e( 'Locale breakdown', 'marketbasketanalysis' ); ?></h2>
			<table class="wp-list-table widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Locale', 'marketbasketanalysis' ); ?></th>
					<th><?php esc_html_e( 'Impressions', 'marketbasketanalysis' ); ?></th>
					<th><?php esc_html_e( 'Conversions', 'marketbasketanalysis' ); ?></th>
					<th><?php esc_html_e( 'Conv. rate', 'marketbasketanalysis' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( empty( $locales ) ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'No impressions yet.', 'marketbasketanalysis' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $locales as $l ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $l['locale'] ); ?></td>
							<td><?php echo (int) $l['impressions']; ?></td>
							<td><?php echo (int) $l['conversions']; ?></td>
							<td><?php echo esc_html( number_format( $l['conversion_rate'] * 100, 2 ) ); ?>%</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
