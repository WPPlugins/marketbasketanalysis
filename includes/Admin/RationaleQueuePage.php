<?php
/**
 * Admin "Rationale Queue" page (#12 Phase 2A multi-platform parity).
 *
 * Approval queue for cached rationales. Per row, the merchant can:
 *   - Block:   sets merchant_blocked=1. Storefront falls through to
 *              the deterministic fallback library copy.
 *   - Edit:    stores merchant_override_sentence. Override wins until
 *              the merchant Approves.
 *   - Approve: clears Block + Edit, restoring the LLM sentence.
 *
 * Mirrors packages/shopify/app/routes/app.rationale-queue.tsx with
 * WordPress's admin chrome.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\FeatureFlags;
use MarketBasketAnalysis\WooCommerce\Service\Rationale\Cache;

defined( 'ABSPATH' ) || exit;

final class RationaleQueuePage {

	public const SLUG         = 'mbawoo-rationale-queue';
	public const NONCE_ACTION = 'mbawoo_rationale_queue_save';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 66 );
		add_action( 'admin_post_mbawoo_rationale_queue_save', array( $this, 'handle_save' ) );
	}

	public function register_menu(): void {
		// Archived for BigCommerce parity. When the flag is off the
		// submenu row does not register (belt-and-suspenders with the
		// AdminMenu group filter). Flip RATIONALE_QUEUE_ENABLED to
		// restore it.
		if ( ! FeatureFlags::rationale_queue_enabled() ) {
			return;
		}
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Rationale Queue', 'marketbasketanalysis' ),
			__( 'MBA: Rationale Queue', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function handle_save(): void {
		check_admin_referer( self::NONCE_ACTION );
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Forbidden', 'marketbasketanalysis' ), '', array( 'response' => 403 ) );
		}
		// Archived for BigCommerce parity: refuse the dormant action and
		// bounce back to the dashboard when the flag is off.
		if ( ! FeatureFlags::rationale_queue_enabled() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . AdminMenu::SLUG_ROOT ) );
			exit;
		}

		$intent       = isset( $_POST['intent'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['intent'] ) ) : '';
		$product_a_id = isset( $_POST['product_a_id'] ) ? (int) $_POST['product_a_id'] : 0;
		$product_b_id = isset( $_POST['product_b_id'] ) ? (int) $_POST['product_b_id'] : 0;
		$locale       = isset( $_POST['locale'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['locale'] ) ) : 'en';

		global $wpdb;
		$cache = new Cache( $wpdb );

		if ( 'block' === $intent ) {
			$cache->set_merchant_blocked( $product_a_id, $product_b_id, $locale, true );
		} elseif ( 'approve' === $intent ) {
			$cache->set_merchant_blocked( $product_a_id, $product_b_id, $locale, false );
			$cache->set_merchant_override( $product_a_id, $product_b_id, $locale, null );
		} elseif ( 'edit' === $intent ) {
			$sentence = isset( $_POST['sentence'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['sentence'] ) ) : '';
			if ( '' !== $sentence ) {
				$cache->set_merchant_override( $product_a_id, $product_b_id, $locale, $sentence );
				$cache->set_merchant_blocked( $product_a_id, $product_b_id, $locale, false );
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			return;
		}
		// Archived for BigCommerce parity. A direct URL hit while the flag
		// is off shows a neutral "not available" screen instead of the
		// dormant page body.
		if ( ! FeatureFlags::rationale_queue_enabled() ) {
			AdminLayout::render_unavailable();
			return;
		}
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT product_a_id, product_b_id, locale, sentence, was_fallback,
			        merchant_blocked, merchant_override_sentence, created_at
			 FROM {$wpdb->prefix}mbawoo_rationale_cache
			 ORDER BY created_at DESC
			 LIMIT 200",
			ARRAY_A
		) ?: array();

		?>
		<div class="wrap" style="<?php echo esc_attr( AdminLayout::wrap_style() ); ?>">
			<h1><?php esc_html_e( 'MBA: Rationale Queue', 'marketbasketanalysis' ); ?></h1>
			<p>
				<?php
				esc_html_e( 'Cached PDP rationales. Block hides a pair from the storefront. Edit replaces the sentence with your own copy. Approve restores the LLM output.', 'marketbasketanalysis' );
				echo ' ';
				echo wp_kses( Help::link( Help::CAMPAIGN_RATIONALE_QUEUE, __( 'Managing rationales', 'marketbasketanalysis' ) ), Kses::allowed() );
				?>
			</p>
			<table class="wp-list-table widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Pair', 'marketbasketanalysis' ); ?></th>
						<th><?php esc_html_e( 'Locale', 'marketbasketanalysis' ); ?></th>
						<th><?php esc_html_e( 'Sentence', 'marketbasketanalysis' ); ?></th>
						<th><?php esc_html_e( 'Status', 'marketbasketanalysis' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'marketbasketanalysis' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No cached rationales yet.', 'marketbasketanalysis' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $r ) : ?>
						<tr>
							<td><?php echo (int) $r['product_a_id']; ?> &rarr; <?php echo (int) $r['product_b_id']; ?></td>
							<td><?php echo esc_html( (string) $r['locale'] ); ?></td>
							<td>
								<?php
								$shown = ! empty( $r['merchant_override_sentence'] ) ? $r['merchant_override_sentence'] : $r['sentence'];
								echo esc_html( (string) $shown );
								if ( ! empty( $r['merchant_override_sentence'] ) ) {
									echo ' <span class="dashicons dashicons-edit" title="edited"></span>';
								}
								?>
							</td>
							<td>
								<?php if ( (int) $r['merchant_blocked'] === 1 ) : ?>
									<strong style="color:#c62828"><?php esc_html_e( 'Blocked', 'marketbasketanalysis' ); ?></strong>
								<?php else : ?>
									<span style="color:#2e7d32"><?php esc_html_e( 'Active', 'marketbasketanalysis' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php $this->render_action_form( (int) $r['product_a_id'], (int) $r['product_b_id'], (string) $r['locale'], 'block', __( 'Block', 'marketbasketanalysis' ) ); ?>
								<?php $this->render_action_form( (int) $r['product_a_id'], (int) $r['product_b_id'], (string) $r['locale'], 'approve', __( 'Approve', 'marketbasketanalysis' ) ); ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
									<?php wp_nonce_field( self::NONCE_ACTION ); ?>
									<input type="hidden" name="action" value="mbawoo_rationale_queue_save" />
									<input type="hidden" name="intent" value="edit" />
									<input type="hidden" name="product_a_id" value="<?php echo (int) $r['product_a_id']; ?>" />
									<input type="hidden" name="product_b_id" value="<?php echo (int) $r['product_b_id']; ?>" />
									<input type="hidden" name="locale" value="<?php echo esc_attr( (string) $r['locale'] ); ?>" />
									<input type="text" name="sentence" placeholder="<?php esc_attr_e( 'Override sentence', 'marketbasketanalysis' ); ?>" value="<?php echo esc_attr( (string) $r['merchant_override_sentence'] ); ?>" size="40" />
									<button type="submit" class="button"><?php esc_html_e( 'Edit', 'marketbasketanalysis' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private function render_action_form( int $a, int $b, string $locale, string $intent, string $label ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
			<?php wp_nonce_field( self::NONCE_ACTION ); ?>
			<input type="hidden" name="action" value="mbawoo_rationale_queue_save" />
			<input type="hidden" name="intent" value="<?php echo esc_attr( $intent ); ?>" />
			<input type="hidden" name="product_a_id" value="<?php echo (int) $a; ?>" />
			<input type="hidden" name="product_b_id" value="<?php echo (int) $b; ?>" />
			<input type="hidden" name="locale" value="<?php echo esc_attr( $locale ); ?>" />
			<button type="submit" class="button"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}
}
