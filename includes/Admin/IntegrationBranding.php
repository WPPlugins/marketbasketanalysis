<?php
/**
 * Shared branding + status header for the connector admin pages.
 *
 * WooCommerce has no single "integrations" card-grid index: each
 * connector is its own WP-admin page (Notion in every build; Slack,
 * Linear, Salesforce, and HubSpot in the full build only). This helper
 * gives every one of those pages a consistent, richer header in the WP-admin idiom: a brand logo, the
 * live connection status, a short "data synced" summary, the tier tag,
 * a status-aware call to action, and a docs link. It is the per-card
 * info from the cross-platform integrations spec, rendered as a header
 * band on each connector's own page rather than as a card in a grid.
 *
 * Logos are brand SVGs from Simple Icons (CC0) rendered inline
 * in the brand colour, with a monogram fallback (first letter on a
 * brand-colour chip) for any connector lacking a bundled path. No
 * remote asset is fetched; the path data is bundled here, so this stays
 * WP.org-compliant (no external CDN, no phone-home).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

final class IntegrationBranding {

	/**
	 * Per-provider branding. `logo` is a Simple Icons (CC0) 24x24 path;
	 * when empty or malformed the renderer falls back to a monogram chip.
	 * `tier` is the access tier; these delivery connectors are all
	 * free-tier. The "data synced" summary is not stored here: each
	 * connector page passes its own, sourced from that page's real
	 * description, so the copy stays co-located with the connector.
	 *
	 * @var array<string, array{name:string, color:string, logo:string, tier:string}>
	 */
	private const PROVIDERS = array(
		'notion'     => array(
			'name'  => 'Notion',
			'color' => '#000000',
			'logo'  => 'M4.459 4.208c.746.606 1.026.56 2.428.466l13.215-.793c.28 0 .047-.28-.046-.326L17.86 1.968c-.42-.326-.981-.7-2.055-.607L3.01 2.295c-.466.046-.56.28-.374.466zm.793 3.08v13.904c0 .747.373 1.027 1.214.98l14.523-.84c.841-.046.935-.56.935-1.167V6.354c0-.606-.233-.933-.748-.887l-15.177.887c-.56.047-.747.327-.747.933zm14.337.745c.093.42 0 .84-.42.888l-.7.139v10.264c-.608.327-1.168.514-1.635.514-.748 0-.935-.234-1.495-.933l-4.577-7.186v6.952l1.448.328s0 .84-1.168.84l-3.222.186c-.093-.187 0-.653.327-.746l.84-.233V9.854L7.822 9.76c-.094-.42.14-1.026.793-1.073l3.456-.233 4.764 7.279v-6.44l-1.215-.139c-.093-.514.28-.887.747-.933zM1.936 1.035l13.31-.98c1.634-.14 2.055-.047 3.082.7l4.249 2.986c.7.513.934.653.934 1.213v16.378c0 1.026-.373 1.634-1.68 1.726l-15.458.934c-.98.047-1.448-.093-1.962-.747l-3.129-4.06c-.56-.747-.793-1.306-.793-1.96V2.667c0-.839.374-1.54 1.216-1.632z',
			'tier'  => 'free',
		),
	);

	/**
	 * Render the connector header band. The left column carries the logo,
	 * name, status badge, tier tag, and the data-synced summary; the right
	 * column carries a right-aligned vertical button stack with the
	 * status-aware CTA (Connect / Manage) on top and a Docs button below
	 * it (a secondary button that opens the docs in a new tab). Drops in
	 * below the page <h1>; the page keeps its existing settings form +
	 * status table beneath.
	 *
	 * @param string      $provider     Provider key (see PROVIDERS).
	 * @param bool        $connected    Whether a connection record exists.
	 * @param bool        $needs_config Whether a connection exists but a
	 *                                  required secondary field (channel /
	 *                                  parent page / webhook secret) is
	 *                                  still missing.
	 * @param string      $synced       Short "data synced" summary
	 *                                  (the connector's real purpose).
	 * @param string      $connect_action admin-post action that starts the
	 *                                  connect flow, used for the CTA.
	 * @param string      $nonce        Page nonce for the CTA form.
	 * @param string      $manage_anchor Optional element id the "Manage"
	 *                                  CTA scrolls to when connected.
	 */
	public static function render_header(
		string $provider,
		bool $connected,
		bool $needs_config,
		string $synced,
		string $connect_action,
		string $nonce,
		string $manage_anchor = ''
	): void {
		$brand = self::PROVIDERS[ $provider ] ?? null;
		if ( $brand === null ) {
			return;
		}

		// Native WP `.card` for the white surface, border, radius, and shadow;
		// inline styles carry only the deviations the card token has no value
		// for (the flex header layout and the wider max-width / padding).
		echo '<div class="card" style="display:flex;align-items:flex-start;gap:1em;max-width:760px;margin:1em 0 1.5em;padding:1.25em 1.5em;">';

		// Logo / monogram chip.
		echo wp_kses( self::logo_html( $provider ), Kses::allowed() );

		// Left column: name + status + tier + data-synced summary. Flexes
		// to fill the space so the action buttons sit hard against the right
		// edge of the card.
		echo '<div style="flex:1;min-width:0;">';

		// Name + status badge row.
		echo '<div style="display:flex;align-items:center;gap:0.5em;flex-wrap:wrap;">';
		echo '<strong style="font-size:15px;">' . esc_html( $brand['name'] ) . '</strong>';
		echo wp_kses( self::status_badge( $connected, $needs_config ), Kses::allowed() );
		echo '</div>';

		// Data-synced summary.
		if ( $synced !== '' ) {
			echo '<p style="margin:0.5em 0 0;color:#3c434a;">' . esc_html( $synced ) . '</p>';
		}

		echo '</div>'; // left column

		// Right column: the status-aware CTA on top and the Docs button
		// below it, stacked vertically and right-aligned. Both buttons
		// stretch to the same width so the stack reads as a single block.
		echo '<div style="flex:0 0 auto;display:flex;flex-direction:column;align-items:stretch;gap:0.5em;">';
		if ( $connected ) {
			$href = $manage_anchor !== '' ? '#' . $manage_anchor : '#mbawoo-connection-status';
			echo '<a class="button button-primary" href="' . esc_url( $href ) . '" style="text-align:center;">' . esc_html__( 'Manage', 'marketbasketanalysis' ) . '</a>';
		} else {
			$action_url = admin_url( 'admin-post.php' );
			echo '<form method="post" action="' . esc_url( $action_url ) . '" style="margin:0;">';
			echo '<input type="hidden" name="action" value="' . esc_attr( $connect_action ) . '">';
			wp_nonce_field( $nonce );
			echo '<button type="submit" class="button button-primary" style="width:100%;justify-content:center;">'
				. esc_html( sprintf( /* translators: %s: connector name. */ __( 'Connect %s', 'marketbasketanalysis' ), $brand['name'] ) )
				. '</button>';
			echo '</form>';
		}
		// Docs is now a secondary button (not a plain text link) that still
		// opens the docs in a new tab. Rendered as a WP secondary button so
		// it reads as the lower-emphasis sibling of the primary CTA above it.
		printf(
			'<a class="button" href="%1$s" target="_blank" rel="noopener noreferrer" style="text-align:center;">%2$s</a>',
			esc_url( Help::url( Help::CAMPAIGN_INTEGRATIONS ) ),
			esc_html__( 'Docs', 'marketbasketanalysis' )
		);
		echo '</div>'; // right column (button stack)

		echo '</div>'; // card
	}

	/**
	 * Brand logo as an inline 24x24 SVG in the brand colour, or a monogram
	 * chip (first letter on a brand-colour square) when no bundled path is
	 * available for the provider. Returns escaped markup.
	 */
	public static function logo_html( string $provider ): string {
		$brand = self::PROVIDERS[ $provider ] ?? null;
		if ( $brand === null ) {
			return '';
		}

		$path  = (string) $brand['logo'];
		$color = (string) $brand['color'];
		$valid = $path !== '' && self::is_safe_path_data( $path );

		if ( $valid ) {
			return sprintf(
				'<span style="flex:0 0 auto;display:inline-flex;align-items:center;justify-content:center;width:40px;height:40px;background:#f6f7f7;border-radius:6px;">'
				. '<svg viewBox="0 0 24 24" width="24" height="24" role="img" aria-hidden="true" focusable="false" fill="%1$s"><path d="%2$s"/></svg>'
				. '</span>',
				esc_attr( $color ),
				esc_attr( $path )
			);
		}

		// Monogram fallback: first letter on a brand-colour chip.
		$letter = strtoupper( substr( (string) $brand['name'], 0, 1 ) );
		return sprintf(
			'<span aria-hidden="true" style="flex:0 0 auto;display:inline-flex;align-items:center;justify-content:center;width:40px;height:40px;border-radius:6px;background:%1$s;color:#fff;font-size:18px;font-weight:700;line-height:1;">%2$s</span>',
			esc_attr( $color ),
			esc_html( $letter )
		);
	}

	/**
	 * Connection status pill: Connected / Needs config / Not connected.
	 * Returns escaped markup.
	 */
	private static function status_badge( bool $connected, bool $needs_config ): string {
		if ( $connected && $needs_config ) {
			return self::pill( __( 'Needs config', 'marketbasketanalysis' ), '#8a6d00', '#fcf3d6' );
		}
		if ( $connected ) {
			return self::pill( __( 'Connected', 'marketbasketanalysis' ), '#1d6b3a', '#e3f3e7' );
		}
		return self::pill( __( 'Not connected', 'marketbasketanalysis' ), '#646970', '#f0f0f1' );
	}


	private static function pill( string $label, string $fg, string $bg ): string {
		return sprintf(
			'<span style="display:inline-block;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600;line-height:1.6;color:%1$s;background:%2$s;">%3$s</span>',
			esc_attr( $fg ),
			esc_attr( $bg ),
			esc_html( $label )
		);
	}

	/**
	 * Defensive guard on the bundled path data before it is interpolated
	 * into an SVG: only the characters that make up valid SVG path data
	 * (commands, numbers, separators). The paths are CC0 constants we
	 * control, so this is belt-and-braces against a future typo
	 * introducing markup.
	 */
	private static function is_safe_path_data( string $path ): bool {
		return (bool) preg_match( '/^[0-9MmLlHhVvCcSsQqTtAaZz.,\s-]+$/', $path );
	}
}
