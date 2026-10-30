<?php
/**
 * Admin page: catalog enrichment workspace.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

use MarketBasketAnalysis\WooCommerce\Cron\EnrichmentScanCron;
use MarketBasketAnalysis\WooCommerce\Ai\ClaudeClient;
use MarketBasketAnalysis\WooCommerce\Service\Enrichment\BulkApplier;
use MarketBasketAnalysis\WooCommerce\Service\Enrichment\CatalogScanner;
use MarketBasketAnalysis\WooCommerce\Service\Enrichment\Enricher;

/**
 * The catalog-enrichment SERVICE review + write-back surface. The scan path
 * (CatalogScanner) ranks the lowest-quality listings and generates LLM
 * suggestions (description, alt text, category tags, SEO meta) plus an
 * on-demand marketing blurb; this page turns those suggestions into live
 * WooCommerce product changes.
 *
 * On-wedge framing: enrichment exists so AI shopping agents AND the bundle
 * surface convert better. Richer descriptions + the marketing blurb feed the
 * storefront product data (and the JSON-LD a storefront emits), which is what
 * an agent reads when it decides whether to recommend a product. This is
 * deliberately NOT a generic SEO tool.
 *
 * Capabilities (mirrors the BigCommerce app.catalog-enrichment route):
 *   - BEFORE / AFTER PREVIEW: each suggestion shows the current live product
 *     value next to the proposed value, read per row from the product so the
 *     merchant sees exactly what changes.
 *   - EDIT BEFORE APPLY: the proposed value is an editable textarea; the
 *     merchant can tweak the AI copy and Apply writes the edited text.
 *   - BULK WRITE-BACK: per-row checkboxes plus an "Apply selected" action
 *     write every ticked suggestion in one submit (BulkApplier).
 *   - MARKETING BLURB: a per-product "Generate marketing blurb" action
 *     produces a short agent / bundle-context line written to a product
 *     custom field (post meta) on apply.
 *   - USAGE / BUDGET: month-to-date tokens, approximate spend, remaining
 *     cap, and a per-field-type breakdown.
 *
 * BYO-key: the scan + blurb generators require the store's own LLM key (set
 * under MBA Settings). Applying an already-generated suggestion does not call
 * the LLM, so it is gated only on store ownership of the row, not on the key.
 */
final class CatalogEnrichmentPage {

	public const SLUG  = 'mbawoo-catalog-enrichment';
	public const NONCE = 'mbawoo_catalog_enrichment';

	/** Rough USD per 1k tokens for the approximate-spend display only. */
	private const APPROX_USD_PER_1K_TOKENS = 0.001;

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 70 );
		add_action( 'admin_post_mbawoo_enrichment_generate', array( $this, 'handle_generate' ) );
		add_action( 'admin_post_mbawoo_enrichment_apply', array( $this, 'handle_apply' ) );
		add_action( 'admin_post_mbawoo_enrichment_apply_edited', array( $this, 'handle_apply_edited' ) );
		add_action( 'admin_post_mbawoo_enrichment_skip', array( $this, 'handle_skip' ) );
		add_action( 'admin_post_mbawoo_enrichment_apply_selected', array( $this, 'handle_apply_selected' ) );
		add_action( 'admin_post_mbawoo_enrichment_scan', array( $this, 'handle_scan' ) );
		add_action( 'admin_post_mbawoo_enrichment_generate_blurb', array( $this, 'handle_generate_blurb' ) );
		add_action( 'admin_post_mbawoo_enrichment_save_budget', array( $this, 'handle_save_budget' ) );
		add_action( 'admin_post_mbawoo_enrichment_save_scan_schedule', array( $this, 'handle_save_scan_schedule' ) );
	}

	public function register_menu(): void {
		add_submenu_page(
			AdminMenu::PARENT,
			__( 'MBA: Catalog enrichment', 'marketbasketanalysis' ),
			__( 'MBA: Catalog enrichment', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	// ---- action handlers ----

	public function handle_generate(): void {
		$this->require_cap();
		check_admin_referer( self::NONCE );
		$product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
		$field_type = isset( $_POST['field_type'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['field_type'] ) ) : '';
		global $wpdb;
		$result = ( new Enricher( $wpdb ) )->enrich( $product_id, $field_type );
		$url    = $this->page_url(
			array(
				'product_id' => $product_id,
				'field_type' => $field_type,
			)
		);
		$this->redirect( $url, is_wp_error( $result ) ? array( 'error' => (string) $result->get_error_code() ) : array( 'generated' => '1' ) );
	}

	public function handle_apply(): void {
		$this->require_cap();
		check_admin_referer( self::NONCE );
		$cache_id = isset( $_POST['cache_id'] ) ? (int) $_POST['cache_id'] : 0;
		global $wpdb;
		$result = ( new Enricher( $wpdb ) )->apply_by_cache_id( $cache_id );
		$this->redirect(
			$this->page_url(),
			$result['ok'] ? array( 'applied' => '1' ) : array( 'error' => (string) ( $result['error'] ?? 'apply_failed' ) )
		);
	}

	public function handle_apply_edited(): void {
		$this->require_cap();
		check_admin_referer( self::NONCE );
		$cache_id   = isset( $_POST['cache_id'] ) ? (int) $_POST['cache_id'] : 0;
		$product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
		$field_type = isset( $_POST['field_type'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['field_type'] ) ) : '';
		$content    = isset( $_POST['content'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['content'] ) ) : '';
		global $wpdb;
		$enricher = new Enricher( $wpdb );
		$result   = $enricher->apply_content( $product_id, $field_type, $content );
		// On success, flip the originating cache row applied too so the
		// edited suggestion leaves the queue even though the edited text
		// differed from the cached content.
		if ( ! is_wp_error( $result ) && $cache_id > 0 ) {
			$enricher->skip_by_cache_id( $cache_id );
		}
		$this->redirect(
			$this->page_url(),
			is_wp_error( $result ) ? array( 'error' => (string) $result->get_error_code() ) : array( 'applied' => '1' )
		);
	}

	public function handle_skip(): void {
		$this->require_cap();
		check_admin_referer( self::NONCE );
		$cache_id = isset( $_POST['cache_id'] ) ? (int) $_POST['cache_id'] : 0;
		global $wpdb;
		( new Enricher( $wpdb ) )->skip_by_cache_id( $cache_id );
		$this->redirect( $this->page_url(), array( 'skipped' => '1' ) );
	}

	public function handle_apply_selected(): void {
		$this->require_cap();
		check_admin_referer( self::NONCE );
		$raw     = isset( $_POST['selected'] ) && is_array( $_POST['selected'] )
			? array_map( 'intval', wp_unslash( $_POST['selected'] ) )
			: array();
		$summary = ( new BulkApplier() )->apply_selected( $raw );
		$args    = array(
			'bulk_applied' => (string) $summary['applied'],
			'bulk_already' => (string) $summary['skipped_already_applied'],
			'bulk_failed'  => (string) $summary['failed'],
		);
		if ( isset( $summary['reason'] ) ) {
			$args['bulk_reason'] = (string) $summary['reason'];
		}
		$this->redirect( $this->page_url(), $args );
	}

	public function handle_scan(): void {
		$this->require_cap();
		check_admin_referer( self::NONCE );
		$gate = $this->generation_gate();
		if ( $gate !== '' ) {
			$this->redirect( $this->page_url(), array( 'error' => $gate ) );
		}
		$summary = ( new CatalogScanner() )->scan();
		$args    = array(
			'scanned'         => (string) $summary['scanned'],
			'generated_count' => (string) $summary['suggestions_generated'],
			'capped'          => $summary['capped_at_budget'] ? '1' : '0',
			'skipped_at_cap'  => (string) $summary['products_skipped_at_cap'],
			'scan_errors'     => (string) $summary['errors'],
		);
		$this->redirect( $this->page_url(), $args );
	}

	public function handle_generate_blurb(): void {
		$this->require_cap();
		check_admin_referer( self::NONCE );
		$gate = $this->generation_gate();
		if ( $gate !== '' ) {
			$this->redirect( $this->page_url(), array( 'error' => $gate ) );
		}
		$product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
		global $wpdb;
		$result = ( new Enricher( $wpdb ) )->generate_blurb( $product_id );
		if ( is_wp_error( $result ) ) {
			$this->redirect( $this->page_url(), array( 'error' => (string) $result->get_error_code() ) );
		}
		$ok = ( $result['content'] ?? null ) !== null;
		$this->redirect(
			$this->page_url(),
			$ok ? array( 'blurb' => '1' ) : array( 'error' => (string) ( $result['reason'] ?? 'blurb_failed' ) )
		);
	}

	public function handle_save_budget(): void {
		$this->require_cap();
		check_admin_referer( self::NONCE );
		$value = isset( $_POST['monthly_budget'] ) ? max( 0, (int) $_POST['monthly_budget'] ) : 0;
		update_option( Enricher::OPT_MONTHLY_BUDGET, $value );
		$this->redirect( $this->page_url(), array( 'saved' => '1' ) );
	}

	public function handle_save_scan_schedule(): void {
		$this->require_cap();
		check_admin_referer( self::NONCE );
		$enabled = isset( $_POST['scan_enabled'] ) ? 'yes' : 'no';
		update_option( EnrichmentScanCron::OPT_ENABLED, $enabled );
		$this->redirect( $this->page_url(), array( 'saved' => '1' ) );
	}

	// ---- render ----

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			return;
		}
		global $wpdb;
		$enricher = new Enricher( $wpdb );
		$budget   = (int) get_option( Enricher::OPT_MONTHLY_BUDGET, Enricher::DEFAULT_MONTHLY_BUDGET );
		$spent    = $enricher->tokens_this_month();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filters + notice flags; no state change.
		$field_filter = isset( $_GET['field'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['field'] ) ) : '';
		$product_id   = isset( $_GET['product_id'] ) ? (int) $_GET['product_id'] : 0;
		$field_type   = isset( $_GET['field_type'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['field_type'] ) ) : Enricher::FIELD_DESCRIPTION;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$action_url = admin_url( 'admin-post.php' );

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MBA Catalog enrichment', 'marketbasketanalysis' ) . '</h1>';
		echo '<p style="max-width:820px">' . esc_html__( 'Review AI suggestions for your lowest-quality listings side by side with the current value, edit the proposal if you want, then apply it to the live product. Richer descriptions and a marketing blurb feed your storefront product data and JSON-LD, which is what AI shopping agents read when they decide whether to recommend a product.', 'marketbasketanalysis' ) . '</p>';

		$this->render_notices();
		$this->render_agent_readiness();

		// Jump-nav: sections that always render plus the conditional queue.
		$pending  = $enricher->pending_for_queue( $field_filter !== '' ? $field_filter : null, 50 );
		$sections = array(
			array(
				'id'    => 'mbawoo-section-budget',
				'label' => __( 'Token budget', 'marketbasketanalysis' ),
			),
			array(
				'id'    => 'mbawoo-section-scan',
				'label' => __( 'Scan + generate', 'marketbasketanalysis' ),
			),
		);
		if ( $pending !== array() ) {
			$sections[] = array(
				'id'    => 'mbawoo-section-queue',
				'label' => __( 'Review queue', 'marketbasketanalysis' ),
			);
		}
		echo wp_kses( SectionNav::render( $sections ), Kses::allowed() );

		$this->render_budget_panel( $enricher, $budget, $spent, $action_url );
		$this->render_scan_panel( $action_url, $field_filter );
		$this->render_manual_generate( $product_id, $field_type, $action_url );
		$this->render_queue( $enricher, $pending, $action_url );

		echo '</div>';
	}

	private function render_notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- one-shot redirect notice flags; no state change here.
		if ( isset( $_GET['saved'] ) ) {
			$this->notice( 'success', __( 'Settings saved.', 'marketbasketanalysis' ) );
		}
		if ( isset( $_GET['generated'] ) ) {
			$this->notice( 'success', __( 'Suggestion generated. Review it in the queue below and apply it when you are ready.', 'marketbasketanalysis' ) );
		}
		if ( isset( $_GET['blurb'] ) ) {
			$this->notice( 'success', __( 'Marketing blurb generated. Review it in the queue below and apply it when you are ready.', 'marketbasketanalysis' ) );
		}
		if ( isset( $_GET['applied'] ) ) {
			$this->notice( 'success', __( 'Applied to your product.', 'marketbasketanalysis' ) );
		}
		if ( isset( $_GET['skipped'] ) ) {
			$this->notice( 'success', __( 'Suggestion skipped.', 'marketbasketanalysis' ) );
		}
		if ( isset( $_GET['scanned'] ) ) {
			$this->notice( 'success', $this->scan_message() );
		}
		if ( isset( $_GET['bulk_applied'] ) || isset( $_GET['bulk_reason'] ) ) {
			[ $kind, $message ] = $this->bulk_message();
			$this->notice( $kind, $message );
		}
		if ( isset( $_GET['error'] ) ) {
			$this->notice( 'error', $this->error_message( sanitize_text_field( wp_unslash( (string) $_GET['error'] ) ) ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	private function render_agent_readiness(): void {
		echo '<details style="margin:12px 0;max-width:820px"><summary style="cursor:pointer;font-weight:600">';
		echo esc_html__( 'Why enrichment improves agent discoverability', 'marketbasketanalysis' );
		echo '</summary><p style="color:#555;margin-top:8px">';
		echo esc_html__( 'AI shopping agents read your storefront product data and the JSON-LD your storefront emits. A thin or boilerplate description gives an agent nothing to match a shopper\'s intent against, so your product is skipped. A specific description, accurate alt text, real category tags, and a marketing blurb that names what the product pairs with give an agent the signal it needs to recommend the product and to build it into a bundle. Enrichment is about being legible to agents, not about keyword stuffing for search engines.', 'marketbasketanalysis' );
		echo '</p></details>';
	}

	private function render_budget_panel( Enricher $enricher, int $budget, int $spent, string $action_url ): void {
		echo '<h2 id="mbawoo-section-budget" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '">' . esc_html__( 'Monthly token budget', 'marketbasketanalysis' ) . '</h2>';
		$percent   = $budget > 0 ? min( 100, (int) round( $spent / $budget * 100 ) ) : 0;
		$remaining = $budget > 0 ? max( 0, $budget - $spent ) : 0;
		$approx    = $spent / 1000 * self::APPROX_USD_PER_1K_TOKENS;
		printf(
			'<p><strong>%s</strong> %d / %d (%d%%). %s</p>',
			esc_html__( 'Used this month:', 'marketbasketanalysis' ),
			(int) $spent,
			(int) $budget,
			(int) $percent,
			esc_html(
				sprintf(
					/* translators: 1: remaining token count, 2: approximate USD spent */
					__( '%1$d remaining, approx $%2$s spent', 'marketbasketanalysis' ),
					(int) $remaining,
					number_format( $approx, 2 )
				)
			)
		);
		echo '<div style="background:#e5e5e5;border-radius:4px;height:12px;width:480px;max-width:100%;overflow:hidden;">';
		printf(
			'<div style="height:12px;width:%d%%;background:%s;"></div>',
			(int) $percent,
			esc_attr( $percent >= 90 ? '#d63638' : '#2271b1' )
		);
		echo '</div>';

		// Per-field breakdown.
		$by_field = $enricher->tokens_by_field_this_month();
		if ( $by_field !== array() ) {
			$parts = array();
			foreach ( $by_field as $ft => $tokens ) {
				$parts[] = sprintf( '%s: %d', Enricher::field_label( $ft ), (int) $tokens );
			}
			echo '<p style="font-size:13px;color:#555;margin-top:8px">' . esc_html__( 'By field:', 'marketbasketanalysis' ) . ' ' . esc_html( implode( ' | ', $parts ) ) . '</p>';
		}
		echo '<p style="font-size:12px;color:#777;max-width:640px">' . esc_html__( 'You bring your own AI provider key, so you pay the provider directly. The dollar figure is an approximate guide, not a bill.', 'marketbasketanalysis' ) . '</p>';

		echo '<form method="post" action="' . esc_url( $action_url ) . '" style="margin-top:1em">';
		echo '<input type="hidden" name="action" value="mbawoo_enrichment_save_budget">';
		wp_nonce_field( self::NONCE );
		printf(
			'<label>%s <input type="number" min="0" name="monthly_budget" value="%d" class="regular-text"></label> ',
			esc_html__( 'Monthly token cap', 'marketbasketanalysis' ),
			(int) $budget
		);
		submit_button( __( 'Save cap', 'marketbasketanalysis' ), 'secondary', '', false );
		echo '</form>';
	}

	private function render_scan_panel( string $action_url, string $field_filter ): void {
		echo '<h2 id="mbawoo-section-scan" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '" style="margin-top:2em">' . esc_html__( 'Scan + generate', 'marketbasketanalysis' ) . '</h2>';
		$scan_intro = __( 'Scan your catalog to rank the thinnest listings and generate suggestions for them. A scan stops when it reaches your monthly token budget. Generating suggestions needs your own AI provider key.', 'marketbasketanalysis' );
		echo '<p style="max-width:820px;color:#555">' . esc_html( $scan_intro ) . '</p>';

		// Field filter (GET).
		echo '<form method="get" style="display:inline-flex;gap:8px;align-items:center;margin-right:16px">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<label for="mbawoo-field-filter">' . esc_html__( 'Filter queue by field:', 'marketbasketanalysis' ) . '</label>';
		echo '<select id="mbawoo-field-filter" name="field">';
		echo '<option value="">' . esc_html__( 'All fields', 'marketbasketanalysis' ) . '</option>';
		foreach ( Enricher::appliable_field_types() as $ft ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $ft ),
				selected( $ft, $field_filter, false ),
				esc_html( Enricher::field_label( $ft ) )
			);
		}
		echo '</select>';
		submit_button( __( 'Apply filter', 'marketbasketanalysis' ), 'secondary', '', false );
		echo '</form>';

		// Scan (POST).
		echo '<form method="post" action="' . esc_url( $action_url ) . '" style="display:inline">';
		echo '<input type="hidden" name="action" value="mbawoo_enrichment_scan">';
		wp_nonce_field( self::NONCE );
		submit_button( __( 'Scan catalog for suggestions', 'marketbasketanalysis' ), 'primary', '', false );
		echo '</form>';

		// Scheduled-scan opt-in (POST).
		$scan_enabled = EnrichmentScanCron::is_enabled();
		echo '<form method="post" action="' . esc_url( $action_url ) . '" style="margin-top:1em">';
		echo '<input type="hidden" name="action" value="mbawoo_enrichment_save_scan_schedule">';
		wp_nonce_field( self::NONCE );
		$scan_label = __( 'Run a daily scan automatically (AI key required)', 'marketbasketanalysis' );
		printf(
			'<label><input type="checkbox" name="scan_enabled" value="1"%s> %s</label> ',
			checked( $scan_enabled, true, false ),
			esc_html( $scan_label )
		);
		submit_button( __( 'Save schedule', 'marketbasketanalysis' ), 'secondary', '', false );
		echo '</form>';
	}

	private function render_manual_generate( int $product_id, string $field_type, string $action_url ): void {
		echo '<h3 style="margin-top:1.5em">' . esc_html__( 'Generate one suggestion for a single product', 'marketbasketanalysis' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( $action_url ) . '">';
		echo '<input type="hidden" name="action" value="mbawoo_enrichment_generate">';
		wp_nonce_field( self::NONCE );
		printf(
			'<p><label>%s <input type="number" min="1" name="product_id" required value="%s"></label></p>',
			esc_html__( 'Product ID', 'marketbasketanalysis' ),
			esc_attr( $product_id > 0 ? (string) $product_id : '' )
		);
		echo '<p><label>' . esc_html__( 'Field', 'marketbasketanalysis' ) . ' <select name="field_type">';
		foreach ( Enricher::supported_field_types() as $ft ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $ft ),
				selected( $ft, $field_type, false ),
				esc_html( Enricher::field_label( $ft ) )
			);
		}
		echo '</select></label></p>';
		submit_button( __( 'Generate', 'marketbasketanalysis' ), 'secondary', '', false );
		echo '</form>';
	}

	/**
	 * The review queue: one card per product, one row per pending field, each
	 * with a before/after two-column view, an editable textarea, a bulk-select
	 * checkbox, and per-row Apply / Skip. The whole queue lives inside ONE
	 * form so "Apply selected" carries every ticked checkbox; the per-row
	 * Apply / Apply edited / Skip / Generate-blurb forms post separately
	 * (forms cannot nest) so they carry their own action + nonce.
	 *
	 * @param array<int,array<string,mixed>> $pending
	 */
	private function render_queue( Enricher $enricher, array $pending, string $action_url ): void {
		echo '<h2 id="mbawoo-section-queue" class="' . esc_attr( SectionNav::TARGET_CLASS ) . '" style="margin-top:2em">' . esc_html__( 'Review queue', 'marketbasketanalysis' ) . '</h2>';

		if ( $pending === array() ) {
			echo '<p style="color:#777">' . esc_html__( 'No pending suggestions. Run a catalog scan to generate enrichment suggestions for low-quality listings.', 'marketbasketanalysis' ) . '</p>';
			return;
		}

		// Group by product so each card shows one product with its rows.
		$by_product = array();
		foreach ( $pending as $row ) {
			$pid                  = (int) $row['product_id'];
			$by_product[ $pid ][] = $row;
		}

		// Page-level bulk form. The per-row Apply/Skip/edit forms render
		// OUTSIDE this form (a form cannot nest), so they post independently.
		echo '<form method="post" action="' . esc_url( $action_url ) . '">';
		echo '<input type="hidden" name="action" value="mbawoo_enrichment_apply_selected">';
		wp_nonce_field( self::NONCE );
		echo '<p style="display:flex;gap:12px;align-items:center;margin:12px 0">';
		submit_button( __( 'Apply selected', 'marketbasketanalysis' ), 'primary', '', false );
		printf(
			'<span style="color:#777;font-size:13px">%s</span>',
			esc_html(
				sprintf(
					/* translators: %d: maximum number of suggestions applied at once */
					__( 'Tick fields to write back in bulk (up to %d at once).', 'marketbasketanalysis' ),
					BulkApplier::BULK_APPLY_MAX
				)
			)
		);
		echo '</p>';

		// The checkboxes live in this form; render only the checkbox + the
		// before/after read-only view here. Editable + per-row apply forms
		// are emitted after this form closes (see render_row_actions).
		foreach ( $by_product as $pid => $rows ) {
			$this->render_product_card_selectors( $enricher, $pid, $rows );
		}

		echo '</form>';

		// Per-row action forms (separate, since they cannot nest in the bulk
		// form). These carry the editable textarea + Apply edited / Apply
		// as-is / Skip + the per-product Generate-blurb button.
		foreach ( $by_product as $pid => $rows ) {
			$this->render_product_card_actions( $enricher, $pid, $rows, $action_url );
		}
	}

	/**
	 * The checkbox + before/after read-only columns for one product's rows.
	 * Rendered inside the page-level bulk form.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 */
	private function render_product_card_selectors( Enricher $enricher, int $product_id, array $rows ): void {
		$name = $this->product_name( $product_id );
		echo '<article style="border:1px solid #c3c4c7;border-radius:6px;padding:16px;margin:12px 0;background:#fff">';
		printf(
			'<header style="margin-bottom:8px"><strong>%s</strong> <span style="color:#777">(#%d)</span></header>',
			esc_html( $name ),
			(int) $product_id
		);

		foreach ( $rows as $row ) {
			$cache_id = (int) $row['cache_id'];
			$ft       = (string) $row['field_type'];
			$proposed = (string) $row['generated_content'];
			$before   = $enricher->read_current_field( $product_id, $ft );

			echo '<div style="border:1px solid #e0e0e0;border-radius:4px;padding:12px;margin-top:8px">';
			printf(
				'<label style="display:inline-flex;align-items:center;gap:6px;margin-bottom:6px"><input type="checkbox" name="selected[]" value="%d"> <strong>%s</strong></label>',
				(int) $cache_id,
				esc_html( Enricher::field_label( $ft ) )
			);
			// Before / after (read-only here; the editable copy is in the
			// per-row action form below).
			echo '<div style="display:flex;gap:12px;flex-wrap:wrap">';
			echo '<div style="flex:1 1 280px;min-width:240px">';
			echo '<div style="font-size:12px;color:#888;margin-bottom:4px">' . esc_html__( 'Current (live product)', 'marketbasketanalysis' ) . '</div>';
			echo '<div style="border:1px solid #eee;border-radius:4px;padding:8px;min-height:64px;font-size:13px;white-space:pre-wrap;background:#fcfcfc;color:' . esc_attr( $before ? '#333' : '#999' ) . '">';
			echo esc_html( $this->before_display( $before ) );
			echo '</div></div>';
			echo '<div style="flex:1 1 280px;min-width:240px">';
			echo '<div style="font-size:12px;color:#888;margin-bottom:4px">' . esc_html__( 'Proposed', 'marketbasketanalysis' ) . '</div>';
			echo '<div style="border:1px solid #eee;border-radius:4px;padding:8px;min-height:64px;font-size:13px;white-space:pre-wrap;background:#fcfcfc;color:#333">';
			echo esc_html( $proposed );
			echo '</div></div>';
			echo '</div>';
			echo '</div>';
		}
		echo '</article>';
	}

	/**
	 * The editable textarea + per-row Apply edited / Apply as-is / Skip
	 * forms, plus the per-product Generate-marketing-blurb action. Rendered
	 * OUTSIDE the bulk form (forms cannot nest).
	 *
	 * @param array<int,array<string,mixed>> $rows
	 */
	private function render_product_card_actions( Enricher $enricher, int $product_id, array $rows, string $action_url ): void {
		$name      = $this->product_name( $product_id );
		$has_blurb = false;
		foreach ( $rows as $row ) {
			if ( (string) $row['field_type'] === Enricher::FIELD_MARKETING_BLURB ) {
				$has_blurb = true;
				break;
			}
		}

		echo '<article style="border:1px solid #c3c4c7;border-radius:6px;padding:16px;margin:12px 0;background:#fafafa">';
		printf(
			'<header style="margin-bottom:8px"><strong>%s</strong> <span style="color:#777">(#%d)</span>: %s</header>',
			esc_html( $name ),
			(int) $product_id,
			esc_html__( 'edit and apply', 'marketbasketanalysis' )
		);

		foreach ( $rows as $row ) {
			$cache_id = (int) $row['cache_id'];
			$ft       = (string) $row['field_type'];
			$proposed = (string) $row['generated_content'];
			$rows_n   = min( 8, max( 3, substr_count( $proposed, "\n" ) + 2 ) );

			echo '<div style="border:1px solid #e0e0e0;border-radius:4px;padding:12px;margin-top:8px;background:#fff">';
			printf( '<div style="font-weight:600;margin-bottom:6px">%s</div>', esc_html( Enricher::field_label( $ft ) ) );

			// Editable textarea + Apply edited.
			echo '<form method="post" action="' . esc_url( $action_url ) . '">';
			echo '<input type="hidden" name="action" value="mbawoo_enrichment_apply_edited">';
			printf( '<input type="hidden" name="cache_id" value="%d">', (int) $cache_id );
			printf( '<input type="hidden" name="product_id" value="%d">', (int) $product_id );
			printf( '<input type="hidden" name="field_type" value="%s">', esc_attr( $ft ) );
			wp_nonce_field( self::NONCE );
			printf(
				'<textarea name="content" rows="%d" style="width:100%%;font-family:inherit;font-size:13px" aria-label="%s">%s</textarea>',
				(int) $rows_n,
				esc_attr(
					sprintf(
						/* translators: %s: field label */
						__( 'Proposed %s', 'marketbasketanalysis' ),
						Enricher::field_label( $ft )
					)
				),
				esc_textarea( $proposed )
			);
			echo '<div style="margin-top:6px;display:flex;gap:6px">';
			submit_button( __( 'Apply edited', 'marketbasketanalysis' ), 'secondary', '', false );
			echo '</div>';
			echo '</form>';

			// Apply as-is + Skip (separate single-purpose forms).
			echo '<div style="display:flex;gap:6px;margin-top:8px">';
			echo '<form method="post" action="' . esc_url( $action_url ) . '" style="display:inline">';
			echo '<input type="hidden" name="action" value="mbawoo_enrichment_apply">';
			printf( '<input type="hidden" name="cache_id" value="%d">', (int) $cache_id );
			wp_nonce_field( self::NONCE );
			submit_button( __( 'Apply as-is', 'marketbasketanalysis' ), 'primary', '', false );
			echo '</form>';
			echo '<form method="post" action="' . esc_url( $action_url ) . '" style="display:inline">';
			echo '<input type="hidden" name="action" value="mbawoo_enrichment_skip">';
			printf( '<input type="hidden" name="cache_id" value="%d">', (int) $cache_id );
			wp_nonce_field( self::NONCE );
			submit_button( __( 'Skip', 'marketbasketanalysis' ), 'secondary', '', false );
			echo '</form>';
			echo '</div>';
			echo '</div>';
		}

		// Generate marketing blurb for this product (when none is queued).
		if ( ! $has_blurb ) {
			echo '<form method="post" action="' . esc_url( $action_url ) . '" style="margin-top:10px">';
			echo '<input type="hidden" name="action" value="mbawoo_enrichment_generate_blurb">';
			printf( '<input type="hidden" name="product_id" value="%d">', (int) $product_id );
			wp_nonce_field( self::NONCE );
			submit_button( __( 'Generate marketing blurb', 'marketbasketanalysis' ), 'secondary', '', false );
			echo '</form>';
		}

		echo '</article>';
	}

	// ---- helpers ----

	/**
	 * Shared capability check for every admin-post handler. The nonce check
	 * stays INLINE in each handler (check_admin_referer right after this
	 * call) so the static analyzer can see the nonce verification in the
	 * same scope as the $_POST reads.
	 */
	private function require_cap(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Permission denied.', 'marketbasketanalysis' ) );
		}
	}

	/**
	 * Gate for the two generator actions (scan + generate_blurb): the store's
	 * own LLM key must be configured. Returns an error code string when a
	 * gate trips, or '' when it passes. Applying an already-generated
	 * suggestion does NOT call this gate (no LLM spend).
	 */
	private function generation_gate(): string {
		if ( ! ( new ClaudeClient() )->is_configured() ) {
			return 'llm_not_configured';
		}
		return '';
	}

	/** Build the page URL with optional extra query args. */
	private function page_url( array $args = array() ): string {
		$base = admin_url( 'admin.php?page=' . self::SLUG );
		return $args === array() ? $base : add_query_arg( array_map( 'strval', $args ), $base );
	}

	/** Redirect back to the page with notice flags, then exit. */
	private function redirect( string $url, array $args ): void {
		wp_safe_redirect( add_query_arg( array_map( 'strval', $args ), $url ) );
		exit;
	}

	private function notice( string $kind, string $message ): void {
		printf(
			'<div class="notice notice-%s"><p>%s</p></div>',
			esc_attr( $kind === 'error' ? 'error' : 'success' ),
			esc_html( $message )
		);
	}

	private function before_display( ?string $before ): string {
		if ( $before === null ) {
			return __( '(current value unavailable)', 'marketbasketanalysis' );
		}
		if ( trim( $before ) === '' ) {
			return __( '(empty)', 'marketbasketanalysis' );
		}
		return $before;
	}

	private function product_name( int $product_id ): string {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( $product instanceof \WC_Product ) {
			$name = trim( (string) $product->get_name() );
			if ( $name !== '' ) {
				return $name;
			}
		}
		return sprintf(
			/* translators: %d: product id */
			__( 'Product %d', 'marketbasketanalysis' ),
			$product_id
		);
	}

	/** Compose the scan-result notice from the redirect args. */
	private function scan_message(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- one-shot redirect flags; no state change.
		$scanned   = isset( $_GET['scanned'] ) ? (int) $_GET['scanned'] : 0;
		$generated = isset( $_GET['generated_count'] ) ? (int) $_GET['generated_count'] : 0;
		$capped    = isset( $_GET['capped'] ) && (string) $_GET['capped'] === '1';
		$skipped   = isset( $_GET['skipped_at_cap'] ) ? (int) $_GET['skipped_at_cap'] : 0;
		$errors    = isset( $_GET['scan_errors'] ) ? (int) $_GET['scan_errors'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$parts = array(
			sprintf(
				/* translators: %d: number of products scanned */
				_n( 'Scanned %d product', 'Scanned %d products', $scanned, 'marketbasketanalysis' ),
				$scanned
			),
			sprintf(
				/* translators: %d: number of suggestions generated */
				_n( '%d suggestion generated', '%d suggestions generated', $generated, 'marketbasketanalysis' ),
				$generated
			),
		);
		if ( $capped ) {
			$parts[] = sprintf(
				/* translators: %d: number of low-quality products not enriched */
				_n( 'stopped at the token cap (%d product not enriched)', 'stopped at the token cap (%d products not enriched)', $skipped, 'marketbasketanalysis' ),
				$skipped
			);
		}
		if ( $errors > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of products skipped on errors */
				_n( '%d skipped on errors', '%d skipped on errors', $errors, 'marketbasketanalysis' ),
				$errors
			);
		}
		return implode( ', ', $parts ) . '.';
	}

	/**
	 * Compose the bulk-apply notice + its kind from the redirect args.
	 *
	 * @return array{0:string,1:string} [kind, message]
	 */
	private function bulk_message(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- one-shot redirect flags; no state change.
		$reason  = isset( $_GET['bulk_reason'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['bulk_reason'] ) ) : '';
		$applied = isset( $_GET['bulk_applied'] ) ? (int) $_GET['bulk_applied'] : 0;
		$already = isset( $_GET['bulk_already'] ) ? (int) $_GET['bulk_already'] : 0;
		$failed  = isset( $_GET['bulk_failed'] ) ? (int) $_GET['bulk_failed'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $reason === 'no_selection' ) {
			return array( 'error', __( 'Tick at least one field to apply.', 'marketbasketanalysis' ) );
		}
		if ( $reason === 'too_many_selected' ) {
			return array( 'error', __( 'Too many fields selected at once. Apply them in smaller batches.', 'marketbasketanalysis' ) );
		}

		$parts = array(
			sprintf(
				/* translators: %d: number applied */
				_n( '%d applied', '%d applied', $applied, 'marketbasketanalysis' ),
				$applied
			),
		);
		if ( $already > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number already applied */
				_n( '%d already applied', '%d already applied', $already, 'marketbasketanalysis' ),
				$already
			);
		}
		if ( $failed > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number that failed */
				_n( '%d failed', '%d failed', $failed, 'marketbasketanalysis' ),
				$failed
			);
		}
		return array( $failed > 0 ? 'error' : 'success', implode( ', ', $parts ) . '.' );
	}

	/** Map an error code to a friendly, present-tense message. */
	private function error_message( string $code ): string {
		switch ( $code ) {
			case 'llm_not_configured':
				return __( 'Add your AI provider key under MBA Settings to scan or generate suggestions.', 'marketbasketanalysis' );
			case 'budget_exceeded':
				return __( 'Monthly token budget is exhausted. The budget resets on the first of next month.', 'marketbasketanalysis' );
			case 'empty_content':
				return __( 'Cannot apply an empty value. Edit the proposal first.', 'marketbasketanalysis' );
			case 'expired':
				return __( 'That suggestion expired. Run a scan to regenerate it.', 'marketbasketanalysis' );
			case 'not_found':
			case 'enrichment_no_cached':
				return __( 'No cached suggestion to apply.', 'marketbasketanalysis' );
			case 'enrichment_product_missing':
			case 'product_not_found':
				return __( 'Could not load that product.', 'marketbasketanalysis' );
			case 'enrichment_invalid_product':
				return __( 'Enter a valid product ID.', 'marketbasketanalysis' );
			case 'enrichment_field_type_invalid':
				return __( 'Unsupported field type.', 'marketbasketanalysis' );
			default:
				return sprintf(
					/* translators: %s: raw error code */
					__( 'Could not complete the action: %s', 'marketbasketanalysis' ),
					$code
				);
		}
	}
}
