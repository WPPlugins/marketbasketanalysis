<?php
/**
 * Shared empty-state guidance for admin screens that show MINING-DERIVED
 * data (opportunities, substitutions) when that screen has nothing to
 * show.
 *
 * Mining-derived data only exists after a mining job runs, so an empty
 * grid is almost never a dead end: it means either no job has run yet, or
 * the last job found nothing under the current thresholds. This helper
 * turns that into guidance instead of a bare "No items found." line, so
 * the merchant always has a next action.
 *
 * Ported from the BigCommerce MiningEmptyState component. Two variants
 * drive the copy:
 *   - VARIANT_NEVER_RUN: no completed mining job exists yet.
 *   - VARIANT_RAN_EMPTY: a job ran but surfaced no rows of this kind, so
 *     the guidance shifts to lowering thresholds, adding order volume, or
 *     the AI catalog cold-start path.
 *
 * The owning page decides which variant to render: never-run when no job
 * has completed, ran-empty when a job has completed but the (unfiltered)
 * grid is empty. A grid that is empty only because a status FILTER is
 * narrowing it is NOT an empty state; the page shows an "adjust the
 * filters" hint instead (matching the BigCommerce filtersActive branch).
 *
 * Rendered as a native WP `.card`-style panel; all copy is escaped on
 * output and present-tense with no em-dashes.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

final class MiningEmptyState {

	public const VARIANT_NEVER_RUN = 'never-run';
	public const VARIANT_RAN_EMPTY = 'ran-empty';

	/**
	 * Render the empty-state panel.
	 *
	 * @param string $noun    Plural noun for the data this screen shows,
	 *                        e.g. "opportunities" or "substitutions".
	 *                        Lowercase; this method capitalizes it where a
	 *                        sentence starts.
	 * @param string $variant One of VARIANT_NEVER_RUN / VARIANT_RAN_EMPTY.
	 */
	public static function render( string $noun, string $variant = self::VARIANT_NEVER_RUN ): void {
		$ran_empty = self::VARIANT_RAN_EMPTY === $variant;
		$jobs_url  = admin_url( 'admin.php?page=' . JobsPage::SLUG );
		$ai_url    = LlmKeyWalkthrough::settings_url();
		$noun_cap  = self::capitalize( $noun );
		$run_label = $ran_empty
			? __( 'Run a fresh analysis', 'marketbasketanalysis' )
			: __( 'Run your first analysis', 'marketbasketanalysis' );

		$heading = $ran_empty
			? sprintf(
				/* translators: %s: plural noun for the screen's data, e.g. opportunities */
				esc_html__( 'No %s yet', 'marketbasketanalysis' ),
				$noun
			)
			: sprintf(
				/* translators: %s: plural noun for the screen's data, e.g. opportunities */
				esc_html__( 'Run your first analysis to see %s', 'marketbasketanalysis' ),
				$noun
			);

		if ( $ran_empty ) {
			$body = sprintf(
				/* translators: 1: plural noun (lowercase), 2: plural noun capitalized */
				esc_html__( 'Your last analysis found no %1$s yet. %2$s come from a mining job that reads your order history. To surface some, lower the thresholds in Settings, add more order volume, then run a fresh analysis. A store with few or no orders can instead generate bundles straight from its catalog with an AI key.', 'marketbasketanalysis' ),
				$noun,
				$noun_cap
			);
		} else {
			$body = sprintf(
				/* translators: 1: plural noun (lowercase), 2: plural noun capitalized */
				esc_html__( 'Run your first analysis to see %1$s. %2$s come from a mining job that reads your order history and finds the products shoppers buy together.', 'marketbasketanalysis' ),
				$noun,
				$noun_cap
			);
		}

		echo '<div class="card" style="border-left:4px solid #2271b1;background:#f0f6fc;padding:1.25em 1.5em;margin:1em 0;max-width:640px;">';
		printf( '<h2 style="margin:0 0 0.5em;font-size:1.05em;color:#1d2327;">%s</h2>', esc_html( $heading ) );
		printf( '<p style="margin:0 0 1em;color:#3c434a;line-height:1.5;">%s</p>', esc_html( $body ) );
		echo '<p style="margin:0;display:flex;flex-wrap:wrap;gap:0.75em;align-items:center;">';
		printf(
			'<a class="button button-primary" href="%s">%s</a>',
			esc_url( $jobs_url ),
			esc_html( $run_label )
		);
		printf(
			'<a href="%s" style="color:#2271b1;text-decoration:underline;font-size:13px;">%s</a>',
			esc_url( $ai_url ),
			esc_html__( 'Few or no orders? Generate bundles from your catalog with an AI key', 'marketbasketanalysis' )
		);
		echo '</p>';
		echo '</div>';
	}

	/**
	 * Capitalize the first character for use at the start of a sentence.
	 * Multibyte-safe so a non-ASCII noun is not corrupted.
	 */
	private static function capitalize( string $value ): string {
		if ( '' === $value ) {
			return $value;
		}
		$first = mb_substr( $value, 0, 1 );
		$rest  = mb_substr( $value, 1 );
		return mb_strtoupper( $first ) . $rest;
	}
}
