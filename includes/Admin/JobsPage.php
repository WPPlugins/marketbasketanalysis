<?php
/**
 * Jobs admin page: list of recent mining runs + a "Run Now" form that
 * creates a job and dispatches the runner OUT OF BAND.
 *
 * The admin POST now only creates the job row (status=queued) and
 * enqueues the actual mining work to run on a background request:
 * Action Scheduler's async queue when WooCommerce's bundled copy is
 * available, otherwise a WP-Cron one-off event. The page then polls
 * (meta-refresh) until the row flips to done/failed. This keeps the
 * mining pipeline (extract, mine, score, promote, plus the
 * mbawoo_job_completed email + webhook side effects) off the operator's
 * request thread, so "Run Now" returns immediately instead of blocking
 * for 5 to 60s and risking an admin-request timeout on large catalogs.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Admin;

use MarketBasketAnalysis\WooCommerce\Mining\EngineFactory;
use MarketBasketAnalysis\WooCommerce\Mining\JobRunner;
use MarketBasketAnalysis\WooCommerce\Mining\OrderExtractor;
use MarketBasketAnalysis\WooCommerce\Repository\JobRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;
use MarketBasketAnalysis\WooCommerce\Repository\RuleRepository;
use MarketBasketAnalysis\WooCommerce\Repository\SubstitutionRepository;

defined( 'ABSPATH' ) || exit;

final class JobsPage {

	public const SLUG  = 'mbawoo-jobs';
	public const NONCE = 'mbawoo_run_job_nonce';

	/**
	 * Nonce action for the live-progress AJAX poll. Separate from the
	 * run-job nonce so a leaked read-only progress nonce can't be
	 * replayed to trigger a run.
	 */
	public const PROGRESS_NONCE = 'mbawoo_job_progress_nonce';

	/** admin-ajax action name the live-progress poller hits. */
	public const PROGRESS_ACTION = 'mbawoo_job_progress';

	/**
	 * Hook fired on a background request to run a queued mining job.
	 * Dispatched via Action Scheduler (as_enqueue_async_action) or, as
	 * a fallback, WP-Cron (wp_schedule_single_event). The single int
	 * arg is the job_id to run.
	 */
	public const RUN_HOOK = 'mbawoo_run_job_async';

	/**
	 * Action Scheduler group so the queued jobs are filterable in
	 * WooCommerce > Status > Scheduled Actions.
	 */
	private const AS_GROUP = 'marketbasketanalysis';

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 62 );
		add_action( 'admin_post_mbawoo_run_job', array( $this, 'handle_run_job' ) );
		// Live-progress AJAX poll: the Jobs page's progress panel fetches
		// this every couple of seconds while a job is in flight. Logged-in
		// admins only (no nopriv handler), gated again on capability +
		// nonce inside the handler.
		add_action( 'wp_ajax_' . self::PROGRESS_ACTION, array( $this, 'ajax_job_progress' ) );
		// Enqueue the poller script only on our Jobs screen.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_progress_assets' ) );
	}

	/**
	 * Register ONLY the out-of-band runner listener. Called by Plugin
	 * on EVERY request context (not just admin/WP-CLI) because the
	 * background worker fires on wp-cron.php (front-end, not is_admin)
	 * or on Action Scheduler's queue-runner request. If this were
	 * bundled into register_hooks() (which is admin-only) the WP-Cron
	 * fallback dispatch would have no listener and queued jobs would
	 * never run. Accepts the job_id arg.
	 */
	public function register_async_runner(): void {
		add_action( self::RUN_HOOK, array( $this, 'run_job_async' ), 10, 1 );
	}

	public function register_menu(): void {
		// Hidden page (no menu row): reached from the Home screen, which
		// AdminMenu::HIDDEN_PAGES keeps highlighted while this page is open.
		add_submenu_page(
			'',
			__( 'MBA: Jobs', 'marketbasketanalysis' ),
			__( 'MBA: Jobs', 'marketbasketanalysis' ),
			AdminMenu::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function handle_run_job(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to run mining jobs.', 'marketbasketanalysis' ) );
		}
		check_admin_referer( self::NONCE );

		global $wpdb;

		$engine = sanitize_text_field( wp_unslash( $_POST['engine'] ?? 'fp_growth' ) );
		// Whitelist, never trust POSTed engine name into the runner.
		// EngineFactory::runnable() is the single source of truth for
		// which engines can run.
		if ( ! in_array( $engine, \MarketBasketAnalysis\WooCommerce\Mining\EngineFactory::runnable(), true ) ) {
			$engine = 'sql_pairs';
		}
		$days = max( 1, min( 730, absint( $_POST['days'] ?? 90 ) ) );

		// Only create the job row here (status=queued). The mining
		// pipeline runs out of band on a background request (see
		// run_job_async()), so this admin POST returns immediately.
		$jobs = new JobRepository( $wpdb );

		$job_id = $jobs->create(
			array(
				'engine'           => $engine,
				'window_days'      => $days,
				'min_support'      => (float) get_option( 'mbawoo_min_support', '0.01' ),
				'min_confidence'   => (float) get_option( 'mbawoo_min_confidence', '0.30' ),
				'min_lift'         => (float) get_option( 'mbawoo_min_lift', '1.5' ),
				'max_itemset_size' => (int) get_option( 'mbawoo_max_itemset_size', 3 ),
				'max_rules'        => (int) get_option( 'mbawoo_max_rules', 5000 ),
			)
		);

		if ( $job_id === 0 ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => self::SLUG,
						'mbawoo_error' => 'create',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$this->dispatch_async( $job_id );

		// Redirect straight back to the list with a "queued" flag; the
		// render path polls the row until it flips to done/failed.
		$redirect = add_query_arg(
			array(
				'page'          => self::SLUG,
				'mbawoo_queued' => $job_id,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Enqueue the mining run on a background request. Prefers Action
	 * Scheduler (bundled with WooCommerce) so the work runs on AS's own
	 * queue-runner request with retry/visibility in WC > Status >
	 * Scheduled Actions. Falls back to a WP-Cron one-off event when AS
	 * isn't loaded (e.g. a stripped WC build). Either way the job runs
	 * off the operator's request thread.
	 */
	private function dispatch_async( int $job_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::RUN_HOOK, array( $job_id ), self::AS_GROUP );
			return;
		}
		// WP-Cron fallback: schedule ~now. WP-Cron is request-driven, so
		// the next front-end/admin request (or a system cron hitting
		// wp-cron.php) picks it up. spawn_cron() nudges it along so the
		// operator doesn't wait for organic traffic on a quiet store.
		if ( ! wp_next_scheduled( self::RUN_HOOK, array( $job_id ) ) ) {
			wp_schedule_single_event( time(), self::RUN_HOOK, array( $job_id ) );
			if ( function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}
		}
	}

	/**
	 * Background worker: build the runner and execute one queued job.
	 * Invoked by Action Scheduler or WP-Cron via self::RUN_HOOK. Runs
	 * with no operator request waiting on it, so the email + webhook
	 * side effects fired by JobRunner (mbawoo_job_completed) are off the
	 * admin thread. JobRunner::run is internally guarded (atomic claim +
	 * top-level try/catch), so a duplicate dispatch is a safe no-op
	 * ("already_claimed") and failures persist to the job row.
	 *
	 * @param int $job_id
	 */
	public function run_job_async( $job_id ): void {
		$job_id = (int) $job_id;
		if ( $job_id <= 0 ) {
			return;
		}

		global $wpdb;
		$jobs           = new JobRepository( $wpdb );
		$rules          = new RuleRepository( $wpdb );
		$opportunities  = new OpportunityRepository( $wpdb );
		$substitutions  = new SubstitutionRepository( $wpdb );
		$extractor      = new OrderExtractor( $wpdb );
		$engine_factory = new EngineFactory( $wpdb );
		$runner         = new JobRunner( $wpdb, $jobs, $rules, $opportunities, $substitutions, $extractor, $engine_factory );

		$runner->run( $job_id );
	}

	/**
	 * Enqueue the live-progress poller on the Jobs screen only. The
	 * script is a tiny dependency-free poller (no jQuery) shipped as a
	 * committed source file (no build step); it reads its config off the
	 * localized mbawooJobProgress object. Loaded only when a job is actually
	 * in flight so we don't run a poller on a quiet Jobs page.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_progress_assets( string $hook_suffix ): void {
		// Only on our Jobs screen. WC submenu pages get a hook suffix
		// shaped like "woocommerce_page_mbawoo-jobs"; the page slug is a
		// suffix of it. Cross-check get_current_screen() too so a theme
		// that mangles the hook suffix can't accidentally widen the
		// enqueue. Either signal carrying the slug is enough.
		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id   = $screen !== null ? (string) $screen->id : '';
		$on_our_page = strpos( $hook_suffix, self::SLUG ) !== false
			|| strpos( $screen_id, self::SLUG ) !== false;
		if ( ! $on_our_page ) {
			return;
		}

		$job_id = $this->in_flight_job_id();
		if ( $job_id === 0 ) {
			// Nothing running: no need to ship the poller.
			return;
		}

		wp_enqueue_script(
			'mbawoo-job-progress',
			plugins_url( 'assets/js/job-progress.js', MBAWOO_PLUGIN_FILE ),
			array(),
			MBAWOO_VERSION,
			true
		);
		wp_localize_script(
			'mbawoo-job-progress',
			'mbawooJobProgress',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'action'   => self::PROGRESS_ACTION,
				'nonce'    => wp_create_nonce( self::PROGRESS_NONCE ),
				'jobId'    => $job_id,
				'interval' => 2000,
				'i18n'     => array(
					// Consumed by the JS poller's mini-printf (%1$s style),
					// not PHP printf, so the percent sign is a literal
					// single %, not an escaped %%.
					/* translators: 1: processed count, 2: total count, 3: percentage (0-100) */
					'progress'  => __( '%1$s / %2$s transactions (%3$s percent)', 'marketbasketanalysis' ),
					/* translators: %s: processed count */
					'processed' => __( '%s transactions processed', 'marketbasketanalysis' ),
					'running'   => __( 'Mining in progress', 'marketbasketanalysis' ),
					'done'      => __( 'Done. Reloading the latest results.', 'marketbasketanalysis' ),
					'failed'    => __( 'The job failed. See the jobs list below.', 'marketbasketanalysis' ),
				),
			)
		);
	}

	/**
	 * AJAX endpoint backing the live-progress poller. Returns the running
	 * job's processed/total transaction counts + status as JSON. Mirrors
	 * the BigCommerce useFetcher poll of the Jobs loader. Read-only:
	 * verifies capability + the progress nonce, never mutates anything.
	 */
	public function ajax_job_progress(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		check_ajax_referer( self::PROGRESS_NONCE, 'nonce' );

		$job_id = isset( $_GET['job_id'] ) ? (int) $_GET['job_id'] : 0;
		if ( $job_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'bad_job_id' ), 400 );
		}

		global $wpdb;
		$progress = ( new JobRepository( $wpdb ) )->get_progress( $job_id );
		if ( $progress === null ) {
			wp_send_json_error( array( 'message' => 'not_found' ), 404 );
		}

		$status  = $progress['status'];
		$running = in_array( $status, array( JobRepository::STATUS_QUEUED, JobRepository::STATUS_RUNNING ), true );
		wp_send_json_success(
			array(
				'jobId'        => $job_id,
				'status'       => $status,
				'running'      => $running,
				'processed'    => $progress['processed'],
				'total'        => $progress['total'],
				'rulesEmitted' => $progress['rules_emitted'],
				'transactions' => $progress['transactions_analyzed'],
			)
		);
	}

	/**
	 * The id of the most-recent job if it's still queued or running, else
	 * 0. Drives both the meta-refresh fallback and whether we ship the
	 * JS poller. A single cheap indexed read on the jobs table.
	 */
	private function in_flight_job_id(): int {
		global $wpdb;
		$table = $wpdb->prefix . 'mbawoo_jobs';
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT job_id, status FROM %i ORDER BY job_id DESC LIMIT 1',
				$table
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return 0;
		}
		$status = (string) ( $row['status'] ?? '' );
		if ( $status !== JobRepository::STATUS_QUEUED && $status !== JobRepository::STATUS_RUNNING ) {
			return 0;
		}
		return (int) ( $row['job_id'] ?? 0 );
	}

	public function render(): void {
		if ( ! current_user_can( AdminMenu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'marketbasketanalysis' ) );
		}

		echo '<div class="wrap" style="' . esc_attr( AdminLayout::wrap_style() ) . '">';
		echo '<h1>' . esc_html__( 'MarketBasketAnalysis: Jobs', 'marketbasketanalysis' ) . '</h1>';

		// While a job is still queued/running, auto-refresh so the
		// operator sees the status flip without manually reloading.
		// Behind <noscript>: when JS is on, the live-progress poller
		// (assets/js/job-progress.js) drives the bar + reloads on
		// completion, so the meta-refresh would only cause a redundant
		// full-page reload. No-JS browsers still get the refresh.
		$this->maybe_render_poll_refresh();

		$this->render_result_notice();

		// Live progress panel: the bar + processed/total readout the JS
		// poller fills in while a job runs. Mirrors the BigCommerce
		// ProgressPanel. Rendered (hidden) only when a job is in flight;
		// the enqueue gate ships the poller on the same condition.
		$this->render_progress_panel();

		$this->render_run_form();

		$table = new JobsListTable();
		$table->prepare_items();
		$table->display();

		echo '</div>';
	}

	/**
	 * Render the live-progress panel: a determinate progress bar + a
	 * processed/total readout the JS poller updates in place while the
	 * most-recent job runs. Mirrors the BigCommerce ProgressPanel (phase
	 * label + processed/total + bar). Renders nothing when no job is in
	 * flight, so a quiet Jobs page stays clean. The data-* attributes are
	 * the contract the poller reads/writes against.
	 */
	private function render_progress_panel(): void {
		$job_id = $this->in_flight_job_id();
		if ( $job_id === 0 ) {
			return;
		}
		?>
		<div
			id="mbawoo-job-progress"
			role="status"
			aria-live="polite"
			data-job-id="<?php echo esc_attr( (string) $job_id ); ?>"
			style="background:#f0f6fc;border:1px solid #c5d9ed;border-radius:4px;padding:0.9em 1.1em;margin:1em 0;"
		>
			<div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:0.5em;">
				<strong style="color:#0a4b78;">
					<?php esc_html_e( 'Mining in progress', 'marketbasketanalysis' ); ?>
					<span class="spinner is-active" style="float:none;margin:0 0 0 6px;"></span>
				</strong>
				<span class="mbawoo-job-progress-readout" style="font-size:0.9em;color:#3c434a;"></span>
			</div>
			<div style="height:10px;border-radius:999px;background:#dbe4ff;overflow:hidden;">
				<div
					class="mbawoo-job-progress-bar"
					style="height:100%;width:0;background:#2271b1;border-radius:999px;transition:width 0.4s ease;"
				></div>
			</div>
			<p style="font-size:0.85em;color:#646970;margin:0.5em 0 0;">
				<?php esc_html_e( 'This page updates automatically while the job runs. You can leave it open.', 'marketbasketanalysis' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Emit a short meta-refresh while the most recent job is still
	 * queued or running, so the async pipeline's progress surfaces in
	 * the list without an AJAX poller. Stops refreshing once the row
	 * reaches a terminal state (done/failed) or when there are no
	 * in-flight jobs. A meta-refresh (vs. JS) keeps this dependency-free
	 * and works even with scripts disabled.
	 */
	private function maybe_render_poll_refresh(): void {
		if ( $this->in_flight_job_id() === 0 ) {
			return;
		}
		// 5s cadence: long enough not to hammer the admin, short enough
		// that a quick job (the common case) shows "done" within a tick
		// or two. The URL keeps the queued flag so the notice persists.
		// Wrapped in <noscript> so it's the fallback only when the JS
		// progress poller isn't running; otherwise the poller reloads on
		// completion and this would just double the work.
		$url = add_query_arg(
			array(
				'page'           => self::SLUG,
				'mbawoo_polling' => '1',
			),
			admin_url( 'admin.php' )
		);
		printf( '<noscript><meta http-equiv="refresh" content="5;url=%s" /></noscript>', esc_url( $url ) );
	}

	private function render_run_form(): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="card" style="margin:1em 0;padding:1em;max-width:none;">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="action" value="mbawoo_run_job" />
			<label style="margin-right:1em;">
				<?php esc_html_e( 'Engine', 'marketbasketanalysis' ); ?>
				<select name="engine">
					<option value="fp_growth" selected>fp_growth (recommended)</option>
					<option value="sql_pairs">sql_pairs (pairs only, fastest at scale)</option>
					<option value="seasonal_cohort">seasonal_cohort (season-aware pairs)</option>
					<option value="return_aware">return_aware (discounts refund-prone pairs)</option>
					<option value="ai_catalog">ai_catalog (cold-start, bring your own AI key)</option>
				</select>
			</label>
			<label style="margin-right:1em;">
				<?php esc_html_e( 'Window (days)', 'marketbasketanalysis' ); ?>
				<input type="number" name="days" value="90" min="1" max="730" style="width:90px;" />
			</label>
			<?php submit_button( __( 'Run Now', 'marketbasketanalysis' ), 'primary', 'submit', false ); ?>
			<p class="description" style="margin-top:0.5em;">
				<?php esc_html_e( 'Runs in the background. The job is queued immediately and this page refreshes until it reports done or failed. Typical runtime: a few seconds per 10k orders.', 'marketbasketanalysis' ); ?>
				<?php
				echo ' ' . wp_kses( Help::link( Help::CAMPAIGN_MINING_JOBS, __( 'About mining jobs and progress', 'marketbasketanalysis' ) ), Kses::allowed() );
				?>
			</p>
			<?php
			?>
		</form>
		<?php
	}

	private function render_result_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
		if ( isset( $_GET['mbawoo_error'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Failed to create mining job. See debug log.', 'marketbasketanalysis' ) . '</p></div>';
			return;
		}

		// Async flow: the POST redirects here with mbawoo_queued=<job_id>
		// right after enqueuing. We read the live row so the notice
		// tracks the real status as the background worker advances it
		// (queued → running → done | failed) across meta-refreshes.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by our own redirect; no state change.
		$job_id = isset( $_GET['mbawoo_queued'] ) ? (int) $_GET['mbawoo_queued'] : 0;
		if ( $job_id <= 0 ) {
			return;
		}

		global $wpdb;
		$jobs = new JobRepository( $wpdb );
		$row  = $jobs->get( $job_id );
		if ( $row === null ) {
			return;
		}
		$status = (string) ( $row['status'] ?? '' );
		// Friendly creation-rank so the notice matches the "Job #N"
		// numbering in the list table below (never the raw job_id).
		$seq = $jobs->seq_for( $job_id );

		switch ( $status ) {
			case JobRepository::STATUS_DONE:
				printf(
					'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
					esc_html(
						sprintf(
						/* translators: 1: friendly job number, 2: rules count, 3: transactions count */
							__( 'Job #%1$d done, %2$d rules from %3$d transactions.', 'marketbasketanalysis' ),
							$seq,
							(int) ( $row['rules_emitted'] ?? 0 ),
							(int) ( $row['transactions_analyzed'] ?? 0 )
						)
					)
				);
				break;
			case JobRepository::STATUS_FAILED:
				printf(
					'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
					esc_html(
						sprintf(
						/* translators: 1: friendly job number, 2: error message */
							__( 'Job #%1$d failed: %2$s', 'marketbasketanalysis' ),
							$seq,
							(string) ( $row['error_message'] ?? 'unknown' )
						)
					)
				);
				break;
			default:
				// queued / running: in-flight. The page is meta-refreshing
				// (see maybe_render_poll_refresh) so this updates itself.
				printf(
					'<div class="notice notice-info"><p>%s <span class="spinner is-active" style="float:none;margin:0 0 0 6px;"></span></p></div>',
					esc_html(
						sprintf(
						/* translators: 1: friendly job number, 2: status */
							__( 'Job #%1$d %2$s, running in the background. This page refreshes automatically.', 'marketbasketanalysis' ),
							$seq,
							$status
						)
					)
				);
				break;
		}
	}
}
