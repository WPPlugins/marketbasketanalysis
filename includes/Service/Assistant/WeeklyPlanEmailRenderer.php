<?php
/**
 * Weekly plan email renderer (#13 Phase 2B WC port).
 *
 * Direct port of packages/bigcommerce/app/services/email/templates/
 * weeklyPlan.server.ts (which itself is the BC port of the Shopify
 * reference). Plain-PHP renderer that returns {subject, html, text,
 * preheader}; the WeeklyPlanMailer consumes the result and hands it
 * to wp_mail.
 *
 * Content shape (shared across all 3 platforms):
 *   - Subject: "Your MBA weekly action plan for {date}" (or a
 *     "data was thin" variant when the plan is the static fallback).
 *   - Body: numbered list of 3-5 actions, each with a headline, a
 *     rationale, a priority badge, and a CTA link back into the
 *     wp-admin weekly-plan page.
 *
 * The renderer is intentionally side-effect-free (no wp_mail calls,
 * no logging), pure input -> output. That keeps the unit tests easy
 * to write and means the same renderer can be reused by an admin
 * "preview email" controller later without any mail dispatch.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Assistant;

defined( 'ABSPATH' ) || exit;

final class WeeklyPlanEmailRenderer {

	/**
	 * Render the weekly plan into a {subject, html, text, preheader}
	 * tuple. Caller is responsible for dispatch via wp_mail.
	 *
	 * @param array{
	 *   shop: string,
	 *   admin_url: string,
	 *   week_of: string,
	 *   is_fallback: bool,
	 *   actions: array<int, array{title: string, rationale: string, cta_label: string, cta_link: string, priority: string}>,
	 *   manage_url: string,
	 *   unsubscribe_url: string
	 * } $ctx
	 *
	 * @return array{subject: string, html: string, text: string, preheader: string}
	 */
	public function render( array $ctx ): array {
		$actions      = is_array( $ctx['actions'] ?? null ) ? $ctx['actions'] : array();
		$action_count = count( $actions );
		$week_of      = (string) ( $ctx['week_of'] ?? '' );
		$is_fallback  = (bool) ( $ctx['is_fallback'] ?? false );
		$shop         = (string) ( $ctx['shop'] ?? '' );
		$admin_url    = (string) ( $ctx['admin_url'] ?? '' );
		$manage_url   = (string) ( $ctx['manage_url'] ?? '' );
		$unsub_url    = (string) ( $ctx['unsubscribe_url'] ?? '' );

		$plural = $action_count === 1 ? '' : 's';

		$subject = $is_fallback
			? sprintf(
				/* translators: %s: ISO date of the plan week. */
				__( 'Your MBA weekly action plan for %s (heads up: data was thin)', 'marketbasketanalysis' ),
				$week_of
			)
			: sprintf(
				/* translators: 1: ISO date of the plan week, 2: action count, 3: optional plural suffix. */
				__( 'Your MBA weekly action plan for %1$s: %2$d action%3$s', 'marketbasketanalysis' ),
				$week_of,
				$action_count,
				$plural
			);

		$preheader = $is_fallback
			? __( 'We could not generate a fresh plan from your data, but here is what to look at this week.', 'marketbasketanalysis' )
			: sprintf(
				/* translators: 1: action count, 2: optional plural suffix. */
				__( 'Top %1$d action%2$s ranked by impact, picked from your own order data.', 'marketbasketanalysis' ),
				$action_count,
				$plural
			);

		$headline = $is_fallback
			? __( 'Your weekly action plan', 'marketbasketanalysis' )
			: sprintf(
				/* translators: %s: ISO date of the plan week. */
				__( 'Your action plan for %s', 'marketbasketanalysis' ),
				$week_of
			);

		$actions_html = '';
		$index        = 0;
		foreach ( $actions as $action ) {
			++$index;
			$actions_html .= $this->render_action_html( $action, $index );
		}

		$fallback_banner = '';
		if ( $is_fallback ) {
			$fallback_banner = '<div style="margin:0 0 16px;padding:12px 16px;background:#fefce8;border:1px solid #fde68a;border-radius:6px;font-size:13px;line-height:1.5;color:#3f3f46;">'
				. esc_html__( 'Heads up: we could not generate a personalized plan this week. The actions below are general fallbacks. Run a fresh mining job or confirm your AI provider key under Settings to unblock the assistant.', 'marketbasketanalysis' )
				. '</div>';
		}

		$body_html = '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;color:#1c1917;">'
			. esc_html( $headline )
			. '</h1>'
			. '<p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#3f3f46;">'
			. esc_html__( 'Hi there,', 'marketbasketanalysis' )
			. '</p>'
			. '<p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#3f3f46;">'
			. sprintf(
				/* translators: %s: shop hostname. */
				esc_html__( 'Your MBA assistant went through the week\'s data for %s and picked out the moves actually worth your time. Ranked by impact, biggest swing first.', 'marketbasketanalysis' ),
				'<strong>' . esc_html( $shop ) . '</strong>'
			)
			. '</p>'
			. $fallback_banner
			. '<ol style="margin:24px 0;padding:0 0 0 20px;color:#1c1917;">'
			. $actions_html
			. '</ol>'
			. $this->render_cta( __( 'View in admin', 'marketbasketanalysis' ), $admin_url )
			. '<p style="margin:24px 0 0;font-size:13px;line-height:1.6;color:#78716c;">'
			. esc_html__( 'Manage delivery preferences (turn this email off, change the recipient address) from your shop settings: ', 'marketbasketanalysis' )
			. '<a href="' . esc_url( $manage_url ) . '" style="color:#008c11;text-decoration:underline;">'
			. esc_html__( 'Email preferences', 'marketbasketanalysis' )
			. '</a>.'
			. '</p>'
			. '<p style="margin:8px 0 0;font-size:13px;line-height:1.6;color:#78716c;">'
			. esc_html__( 'Make it a good week,', 'marketbasketanalysis' )
			. '<br/>'
			. esc_html__( 'The MBA team', 'marketbasketanalysis' )
			. '</p>';

		$html = $this->render_layout( $body_html, $preheader, $unsub_url );
		$text = $this->render_text( $ctx, $actions );

		return array(
			'subject'   => $subject,
			'html'      => $html,
			'text'      => $text,
			'preheader' => $preheader,
		);
	}

	/**
	 * @param array<string, mixed> $action
	 */
	private function render_action_html( array $action, int $index ): string {
		$headline  = (string) ( $action['title'] ?? '' );
		$rationale = (string) ( $action['rationale'] ?? '' );
		$cta_label = (string) ( $action['cta_label'] ?? '' );
		$cta_link  = (string) ( $action['cta_link'] ?? '' );
		$priority  = (string) ( $action['priority'] ?? 'medium' );

		$badge = $this->render_priority_badge( $priority );

		return '<li style="margin:0 0 20px;padding:0;list-style:decimal;font-size:15px;line-height:1.5;">'
			. '<div style="padding-left:6px;">'
			. '<div style="margin:0 0 4px;">'
			. '<strong style="font-size:16px;color:#1c1917;">' . esc_html( $headline ) . '</strong>'
			. $badge
			. '</div>'
			. '<p style="margin:6px 0 8px;font-size:14px;line-height:1.5;color:#3f3f46;">'
			. esc_html( $rationale )
			. '</p>'
			. '<p style="margin:0;font-size:14px;line-height:1.5;">'
			. '<a href="' . esc_url( $cta_link ) . '" style="color:#008c11;text-decoration:underline;font-weight:500;">'
			. esc_html( $cta_label )
			. '</a>'
			. '</p>'
			. '</div>'
			. '</li>';
	}

	private function render_priority_badge( string $priority ): string {
		switch ( $priority ) {
			case 'high':
				$bg    = '#fee2e2';
				$fg    = '#991b1b';
				$label = __( 'High priority', 'marketbasketanalysis' );
				break;
			case 'low':
				$bg    = '#e0f2fe';
				$fg    = '#075985';
				$label = __( 'Low priority', 'marketbasketanalysis' );
				break;
			case 'medium':
			default:
				$bg    = '#fef3c7';
				$fg    = '#92400e';
				$label = __( 'Medium priority', 'marketbasketanalysis' );
				break;
		}
		return '<span style="display:inline-block;margin-left:8px;padding:2px 8px;background:' . $bg
			. ';color:' . $fg
			. ';font-size:11px;font-weight:600;border-radius:9999px;text-transform:uppercase;letter-spacing:0.04em;vertical-align:middle;">'
			. esc_html( $label ) . '</span>';
	}

	private function render_cta( string $label, string $href ): string {
		return '<p style="margin:24px 0 16px;">'
			. '<a href="' . esc_url( $href ) . '" style="display:inline-block;padding:10px 18px;background:#008c11;color:#ffffff;text-decoration:none;font-weight:600;border-radius:6px;font-size:15px;">'
			. esc_html( $label )
			. '</a></p>';
	}

	private function render_layout( string $body_html, string $preheader, string $unsubscribe_url ): string {
		$preheader_html = $preheader !== ''
			? '<div style="display:none;max-height:0;overflow:hidden;font-size:1px;line-height:1px;color:#fafafa;opacity:0;">' . esc_html( $preheader ) . '</div>'
			: '';
		$footer         = $unsubscribe_url !== ''
			? '<p style="margin:24px 0 0;font-size:12px;color:#78716c;text-align:center;">'
				. '<a href="' . esc_url( $unsubscribe_url ) . '" style="color:#78716c;text-decoration:underline;">'
				. esc_html__( 'Unsubscribe', 'marketbasketanalysis' )
				. '</a>'
				. '</p>'
			: '';
		return '<!doctype html><html><head><meta charset="utf-8"></head><body style="margin:0;padding:0;background:#fafaf9;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,sans-serif;">'
			. $preheader_html
			. '<div style="max-width:600px;margin:0 auto;padding:24px;background:#ffffff;">'
			. $body_html
			. $footer
			. '</div></body></html>';
	}

	/**
	 * @param array<string, mixed>             $ctx
	 * @param array<int, array<string, mixed>> $actions
	 */
	private function render_text( array $ctx, array $actions ): string {
		$lines   = array();
		$lines[] = sprintf(
			'Your weekly action plan -- %s -- %s',
			(string) ( $ctx['week_of'] ?? '' ),
			(string) ( $ctx['shop'] ?? '' )
		);
		$lines[] = '';
		if ( ! empty( $ctx['is_fallback'] ) ) {
			$lines[] = 'Heads up: we could not generate a personalized plan this week. The actions below are general fallbacks.';
			$lines[] = '';
		}
		$index = 0;
		foreach ( $actions as $action ) {
			++$index;
			$lines[] = sprintf(
				'%d. %s [%s]',
				$index,
				(string) ( $action['title'] ?? '' ),
				(string) ( $action['priority'] ?? '' )
			);
			$lines[] = '   ' . (string) ( $action['rationale'] ?? '' );
			$lines[] = '   ' . (string) ( $action['cta_label'] ?? '' ) . ': ' . (string) ( $action['cta_link'] ?? '' );
			$lines[] = '';
		}
		$lines[] = 'View in admin: ' . (string) ( $ctx['admin_url'] ?? '' );
		$lines[] = '';
		$lines[] = 'Manage email preferences: ' . (string) ( $ctx['manage_url'] ?? '' );
		return implode( "\n", $lines );
	}
}
