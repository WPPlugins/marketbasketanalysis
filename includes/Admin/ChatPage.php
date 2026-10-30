<?php
/**
 * Admin page: AI assistant chat (AI merchandiser).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Ai\AiClientFactory;
use MarketBasketAnalysis\WooCommerce\Service\Chat\BudgetGuard;
use MarketBasketAnalysis\WooCommerce\Service\Chat\Orchestrator;
use MarketBasketAnalysis\WooCommerce\Service\Chat\Persistence;
use MarketBasketAnalysis\WooCommerce\Service\Chat\SuggestedPrompts;
use MarketBasketAnalysis\WooCommerce\Service\Chat\Tools\ToolRegistry;

/**
 * Renders a simple chat UI (message list + composer) over the
 * {@see \MarketBasketAnalysis\WooCommerce\Service\Chat\Orchestrator} tool-calling loop. A logged-in
 * admin types a question; the page JS POSTs it to the mbawoo_chat_send
 * admin-ajax action, which drives one full orchestrator turn (the
 * tool-calling loop runs server-side) and returns the assistant reply
 * as JSON. The page appends the reply to the message list without a
 * reload.
 *
 * This is the WooCommerce port of the Magento send/poll admin chat
 * (packages/magento/.../Controller/Adminhtml/Chat/{Index,Send}.php),
 * expressed in WP-admin idioms: an admin page + a single synchronous
 * admin-ajax "send" action (WP-admin has no long-running worker to poll
 * against, so the turn runs inline, matching how BundleProposalsPage
 * drives its in-page AI copy over admin-ajax).
 *
 * Gating: the assistant needs a merchant BYO LLM key (Anthropic /
 * OpenAI), the same canonical AiClientFactory::is_configured() check the
 * Weekly Plan uses. When no key is configured the page degrades
 * gracefully: it shows the shared "connect your AI key" walkthrough and
 * the composer replies with a friendly setup prompt instead of erroring.
 * Per-shop monthly spend is bounded by the tier-aware
 * {@see \MarketBasketAnalysis\WooCommerce\Service\Chat\BudgetGuard} inside the orchestrator.
 *
 * Output sanitization: every assistant / tool string comes from an LLM
 * and is escaped with esc_html() on the JS side (textContent) and on
 * the PHP side (esc_html) before render.
 */
final class ChatPage {

	public const SLUG = 'mbawoo-chat';

	/** admin-ajax action backing the composer's "send" button. */
	public const AJAX_SEND = 'mbawoo_chat_send';

	/** Nonce action for the send AJAX surface. */
	private const NONCE_SEND = 'mbawoo_chat_send_nonce';

	/** Script + style handle, enqueued on this page only. */
	private const ASSET_HANDLE = 'mbawoo-chat';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 63 );

		// One synchronous "send" over admin-ajax: a logged-in admin drives
		// one orchestrator turn and gets the assistant reply back as JSON.
		// Admins only (no nopriv handler); the handler re-checks capability
		// + its own nonce inside.
		add_action( 'wp_ajax_' . self::AJAX_SEND, array( $this, 'ajax_send' ) );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function register_menu(): void {
		// Ordering is handled centrally by AdminMenu::relocate_mbawoo_submenu()
		// at priority 9999; the slug is registered in AdminMenu's grouping
		// map under "Insights". We register at 63 so the page appears in the
		// WC submenu before the relocator runs.
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: AI assistant', 'marketbasketanalysis' ),
			__( 'MBA: AI assistant', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Whether the merchant's BYO LLM key is configured. Canonical check,
	 * shared with the Weekly Plan surface: the per-tenant client's
	 * is_configured() reads the selected provider + that provider's key.
	 */
	private function llm_configured(): bool {
		return ( new AiClientFactory() )->is_configured();
	}

	/**
	 * Build the orchestrator against the live wpdb + chat services. Passes
	 * a null LLM client when no BYO key is configured, so the orchestrator
	 * (and the AJAX handler above it) can degrade gracefully rather than
	 * throw.
	 */
	private function orchestrator(): Orchestrator {
		global $wpdb;
		$factory = new AiClientFactory();
		$llm     = $factory->is_configured() ? $factory->create() : null;
		return new Orchestrator(
			$wpdb,
			new Persistence( $wpdb ),
			new BudgetGuard( $wpdb ),
			new ToolRegistry( $wpdb ),
			$llm
		);
	}

	/**
	 * Synchronous "send" AJAX: drive one orchestrator turn and return the
	 * assistant reply. Capability + nonce gated. When no BYO LLM key is
	 * configured the handler short-circuits with a needs_key flag + a
	 * friendly "connect your AI key" reply, so the composer never errors.
	 */
	public function ajax_send(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to use the AI assistant.', 'marketbasketanalysis' ) ), 403 );
		}
		check_ajax_referer( self::NONCE_SEND, 'nonce' );

		$message = isset( $_POST['message'] )
			? trim( sanitize_textarea_field( (string) wp_unslash( $_POST['message'] ) ) )
			: '';
		if ( $message === '' ) {
			wp_send_json_error( array( 'message' => __( 'Enter a message.', 'marketbasketanalysis' ) ), 400 );
		}

		$conversation_id = isset( $_POST['conversation_id'] ) ? (int) $_POST['conversation_id'] : 0;
		$user_id         = (int) get_current_user_id();

		// Degrade gracefully when no BYO key is configured: reply with a
		// setup prompt rather than running (and failing) the LLM loop. No
		// conversation row is created, so an unconfigured shop leaves no
		// empty threads behind.
		if ( ! $this->llm_configured() ) {
			wp_send_json_success(
				array(
					'needs_key'       => true,
					'conversation_id' => $conversation_id,
					'messages'        => array(
						array(
							'role' => 'assistant',
							'text' => __( 'Connect your AI key to use the assistant. Add an Anthropic or OpenAI key under Settings, then ask again.', 'marketbasketanalysis' ),
						),
					),
				)
			);
		}

		global $wpdb;
		try {
			if ( $conversation_id <= 0 ) {
				$conversation_id = ( new Persistence( $wpdb ) )->create_conversation( $user_id );
			}
			$result = $this->orchestrator()->handle_user_message( $user_id, $conversation_id, $message );
		} catch ( \Throwable $e ) {
			wp_send_json_error(
				array( 'message' => __( 'The assistant could not answer that. Try again.', 'marketbasketanalysis' ) ),
				500
			);
		}

		// Surface only the assistant text turns to the composer. Tool turns
		// are persisted server-side (audit) but are not rendered as chat
		// bubbles, so the merchant sees a clean answer.
		$assistant = array();
		foreach ( $result['messages'] as $m ) {
			if ( ! is_array( $m ) || ( $m['role'] ?? '' ) !== 'assistant' ) {
				continue;
			}
			$content = is_array( $m['content'] ?? null ) ? $m['content'] : array();
			$text    = isset( $content['text'] ) ? (string) $content['text'] : '';
			if ( $text !== '' ) {
				$assistant[] = array(
					'role' => 'assistant',
					'text' => $text,
				);
			}
		}

		wp_send_json_success(
			array(
				'conversation_id' => $conversation_id,
				'messages'        => $assistant,
				'finished'        => (bool) $result['finished'],
				'reason'          => isset( $result['reason'] ) ? (string) $result['reason'] : '',
			)
		);
	}

	/**
	 * Enqueue the chat composer script + style on this page only. Vanilla
	 * DOM + fetch, no jQuery, shipped as committed source under assets/
	 * (no build step, no CDN, WP.org compliant).
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id   = $screen !== null ? (string) $screen->id : '';
		$on_our_page = strpos( $hook_suffix, self::SLUG ) !== false
			|| strpos( $screen_id, self::SLUG ) !== false;
		if ( ! $on_our_page ) {
			return;
		}

		wp_enqueue_style(
			self::ASSET_HANDLE,
			plugins_url( 'assets/css/chat.css', MBAWOO_PLUGIN_FILE ),
			array(),
			MBAWOO_VERSION
		);
		wp_enqueue_script(
			self::ASSET_HANDLE,
			plugins_url( 'assets/js/chat.js', MBAWOO_PLUGIN_FILE ),
			array(),
			MBAWOO_VERSION,
			true
		);
		wp_localize_script(
			self::ASSET_HANDLE,
			'mbawooChat',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'action'   => self::AJAX_SEND,
				'nonce'    => wp_create_nonce( self::NONCE_SEND ),
				'needsKey' => ! $this->llm_configured(),
				'i18n'     => array(
					'sending'   => __( 'Thinking...', 'marketbasketanalysis' ),
					'send'      => __( 'Send', 'marketbasketanalysis' ),
					'failed'    => __( 'Could not reach the assistant. Try again.', 'marketbasketanalysis' ),
					'empty'     => __( 'Enter a message.', 'marketbasketanalysis' ),
					'you'       => __( 'You', 'marketbasketanalysis' ),
					'assistant' => __( 'Assistant', 'marketbasketanalysis' ),
				),
			)
		);
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'marketbasketanalysis' ) );
		}

		global $wpdb;
		$configured = $this->llm_configured();
		$prompts    = ( new SuggestedPrompts( $wpdb ) )->get_prompts();

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'AI assistant', 'marketbasketanalysis' ) . '</h1>';
		echo '<p>' . esc_html__( 'Ask about your mining results, opportunities, forecasts, and weekly plan. The assistant reads your store data through tools and answers with the numbers behind it.', 'marketbasketanalysis' ) . ' ';
		echo wp_kses( Help::link( Help::CAMPAIGN_WEEKLY_PLAN, __( 'About the AI assistant', 'marketbasketanalysis' ) ), Kses::allowed() );
		echo '</p>';

		// No BYO key: show the shared setup walkthrough in place of an
		// error. The composer stays visible below and replies with a
		// friendly "connect your AI key" prompt, so nothing hard-blocks.
		if ( ! $configured ) {
			LlmKeyWalkthrough::render(
				array(
					'heading' => __( 'Connect your AI key to chat', 'marketbasketanalysis' ),
					'intro'   => __( 'The AI assistant needs your own Anthropic or OpenAI key. Add one under Settings to start chatting.', 'marketbasketanalysis' ),
				)
			);
		}

		echo '<div class="mbawoo-chat" data-conversation-id="0">';

		// Message list. Seeded with a single assistant greeting so the
		// panel is never empty on first open.
		echo '<div class="mbawoo-chat-messages" id="mbawoo-chat-messages" aria-live="polite">';
		echo '<div class="mbawoo-chat-msg mbawoo-chat-msg-assistant">';
		echo '<div class="mbawoo-chat-role">' . esc_html__( 'Assistant', 'marketbasketanalysis' ) . '</div>';
		echo '<div class="mbawoo-chat-text">' . esc_html__( 'Hi. Ask me about your top opportunities, a forecast, or what is on your weekly plan.', 'marketbasketanalysis' ) . '</div>';
		echo '</div>';
		echo '</div>';

		// Suggested prompts: clickable chips that fill the composer. Cheap
		// COUNT queries, no LLM call. Rendered even without a key so the
		// merchant sees what the assistant can do.
		if ( $prompts !== array() ) {
			echo '<div class="mbawoo-chat-suggestions">';
			echo '<span class="mbawoo-chat-suggestions-label">' . esc_html__( 'Try asking', 'marketbasketanalysis' ) . '</span>';
			foreach ( $prompts as $p ) {
				$label  = (string) $p['label'];
				$prompt = (string) $p['prompt'];
				if ( $label === '' || $prompt === '' ) {
					continue;
				}
				printf(
					'<button type="button" class="button mbawoo-chat-suggestion" data-prompt="%s">%s</button>',
					esc_attr( $prompt ),
					esc_html( $label )
				);
			}
			echo '</div>';
		}

		// Composer. A real form (Enter or Send submits); the script
		// intercepts submit, POSTs the send AJAX, and appends the reply.
		echo '<form class="mbawoo-chat-form" id="mbawoo-chat-form">';
		echo '<textarea class="mbawoo-chat-input" id="mbawoo-chat-input" rows="2" '
			. 'placeholder="' . esc_attr__( 'Ask the assistant...', 'marketbasketanalysis' ) . '" '
			. 'aria-label="' . esc_attr__( 'Message', 'marketbasketanalysis' ) . '"></textarea>';
		echo '<button type="submit" class="button button-primary mbawoo-chat-send">'
			. esc_html__( 'Send', 'marketbasketanalysis' ) . '</button>';
		echo '</form>';
		echo '<p class="mbawoo-chat-note">' . esc_html__( 'Answers use your store data. Monthly assistant usage is capped by your plan.', 'marketbasketanalysis' ) . '</p>';

		echo '</div>'; // .mbawoo-chat

		echo '</div>'; // AdminLayout wrap
	}
}
