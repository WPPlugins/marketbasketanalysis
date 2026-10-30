<?php
/**
 * Orchestrates a single mining run: claim job → extract orders →
 * pick engine → mine → persist rules → mark done.
 *
 * One method (`run`) is the entire happy path. Failure modes are
 * caught at the top level and persisted to the job row as a failed
 * status — we never let an exception bubble past the runner, since
 * callers include WP-Cron (silent) and the admin AJAX surface (where
 * an unhandled exception leaks a stack trace into the UI).
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

use MarketBasketAnalysis\WooCommerce\Diagnostics\DiagnosticEvents;
use MarketBasketAnalysis\WooCommerce\Repository\JobRepository;
use MarketBasketAnalysis\WooCommerce\Repository\OpportunityRepository;
use MarketBasketAnalysis\WooCommerce\Repository\RuleRepository;
use MarketBasketAnalysis\WooCommerce\Repository\SubstitutionRepository;

defined( 'ABSPATH' ) || exit;

final class JobRunner {

	/**
	 * Engine and config transparency: the diagnostic event store. The
	 * runner records a structured event at each phase (extract, mine,
	 * score, promote, complete) with the real metrics it computes, so the
	 * Diagnostics admin page can show a merchant exactly what happened.
	 *
	 * WooCommerce mining is ENTIRELY LOCAL: sql_pairs, fp_growth, hui, and
	 * ai_catalog all run in-process here, so every phase is locally
	 * observable and instrumented below. Unlike the OroCommerce build,
	 * there is no separately-hosted mining backend whose per-phase metrics
	 * would be invisible to this process. The one sub-step that is not
	 * phase-observable is the LLM call INSIDE the ai_catalog engine (it
	 * calls the merchant's own provider key directly), but the engine's own
	 * start and end are still captured by the engine_selected / mined
	 * events, so the run remains fully accounted for.
	 *
	 * Best-effort by construction: DiagnosticEvents::record_event never
	 * throws, so instrumentation can never break a mining run.
	 */
	private DiagnosticEvents $diagnostics;

	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly JobRepository $jobs,
		private readonly RuleRepository $rules,
		private readonly OpportunityRepository $opportunities,
		private readonly SubstitutionRepository $substitutions,
		private readonly OrderExtractor $extractor,
		private readonly EngineFactory $engine_factory,
		?DiagnosticEvents $diagnostics = null
	) {
		// Default to a live store so existing call sites (JobsPage,
		// Cli\Commands) keep working unchanged; tests can inject a stub.
		$this->diagnostics = $diagnostics ?? new DiagnosticEvents( $wpdb );
	}

	/**
	 * @return array{
	 *   job_id: int,
	 *   status: string,
	 *   rules_emitted: int,
	 *   transactions: int,
	 *   runtime_ms: int,
	 *   error?: string,
	 * }
	 */
	public function run( int $job_id ): array {
		$row = $this->jobs->get( $job_id );
		if ( $row === null ) {
			return array(
				'job_id'        => $job_id,
				'status'        => 'not_found',
				'rules_emitted' => 0,
				'transactions'  => 0,
				'runtime_ms'    => 0,
				'error'         => 'Job not found.',
			);
		}

		if ( ! $this->jobs->mark_running( $job_id ) ) {
			// Another worker already claimed it.
			return array(
				'job_id'        => $job_id,
				'status'        => 'already_claimed',
				'rules_emitted' => 0,
				'transactions'  => 0,
				'runtime_ms'    => 0,
			);
		}

		$started          = microtime( true );
		$requested_engine = (string) $row['engine'];

		try {
			$cfg             = $this->jobs->to_config( $row );
			$extract_started = microtime( true );
			$transactions    = $this->extractor->transactions_in_window( $cfg->window_days() );

			// Live-progress denominator: the transaction count for the
			// window, written once the extract stage finishes so the
			// Jobs-page poller can render a determinate bar. Best-effort
			// (mirrors the BigCommerce totalOrders write): the bar falls
			// back to indeterminate if this is left at 0.
			$total_transactions = count( $transactions );
			$this->jobs->set_total_transactions( $job_id, $total_transactions );

			// Diagnostics: order count for the window (orders_counted) +
			// the extracted-corpus summary, mirroring the BigCommerce
			// runJob events. Phase clock measures extraction wall time.
			$unique_skus_extracted = $this->count_unique_skus( $transactions );
			$this->diagnostics->record_event(
				array(
					'category' => DiagnosticEvents::CATEGORY_MINING,
					'phase'    => 'extracting',
					'code'     => 'orders_counted',
					'message'  => sprintf(
						'Counted %d transactions in the %d-day window.',
						$total_transactions,
						$cfg->window_days()
					),
					'job_id'   => $job_id,
					'detail'   => array( 'total_transactions' => $total_transactions ),
				)
			);
			$this->diagnostics->record_event(
				array(
					'category'    => DiagnosticEvents::CATEGORY_MINING,
					'phase'       => 'extracting',
					'code'        => 'extracted',
					'message'     => sprintf(
						'Extracted %d transactions over %d unique products.',
						$total_transactions,
						$unique_skus_extracted
					),
					'job_id'      => $job_id,
					'detail'      => array(
						'transactions' => $total_transactions,
						'unique_skus'  => $unique_skus_extracted,
					),
					'duration_ms' => (int) round( ( microtime( true ) - $extract_started ) * 1000 ),
				)
			);

			// Memory cap: bail out before the engine allocates the
			// item-to-id table when the catalog crossed the threshold.
			// fp_growth + hui both build per-item structures sized by
			// unique SKU count; on a 200k-SKU catalog a default run
			// would OOM the PHP worker. Filterable so operators on
			// big-iron hosts can lift the ceiling.
			$unique_skus = $this->count_unique_skus( $transactions );
			/** @var int $max_skus */
			$max_skus = (int) apply_filters( 'mbawoo_max_skus', 50000 );
			if ( $unique_skus > $max_skus ) {
				$message    = sprintf(
					'Mining aborted: unique SKU count %d exceeds mbawoo_max_skus cap %d. Tighten window_days or raise the filter.',
					$unique_skus,
					$max_skus
				);
				$elapsed_ms = (int) round( ( microtime( true ) - $started ) * 1000 );
				$this->diagnostics->record_event(
					array(
						'category' => DiagnosticEvents::CATEGORY_MINING,
						'phase'    => 'extracting',
						'level'    => DiagnosticEvents::LEVEL_WARN,
						'code'     => 'sku_cap_exceeded',
						'message'  => $message,
						'job_id'   => $job_id,
						'detail'   => array(
							'sku_count' => $unique_skus,
							'cap'       => $max_skus,
						),
					)
				);
				$this->jobs->mark_failed( $job_id, $message );
				$summary = array(
					'job_id'        => $job_id,
					'status'        => 'failed',
					'rules_emitted' => 0,
					'transactions'  => count( $transactions ),
					'runtime_ms'    => $elapsed_ms,
					'error'         => $message,
				);
				do_action( 'mbawoo_job_failed', $job_id, $summary );
				return $summary;
			}

			if ( $transactions === array() ) {
				// Empty corpus is a legitimate outcome — new store,
				// or status filter excludes everything. We mark the
				// job done with zero rules rather than failed.
				$metrics = new MiningMetrics( 0, 0, 0, 0 );
				$this->rules->delete_for_job( $job_id );
				$elapsed_ms = (int) round( ( microtime( true ) - $started ) * 1000 );
				$this->jobs->mark_done( $job_id, $metrics, $elapsed_ms );
				$this->diagnostics->record_event(
					array(
						'category'    => DiagnosticEvents::CATEGORY_MINING,
						'phase'       => 'persisted',
						'code'        => 'completed',
						'message'     => 'Mining run completed with zero transactions in the window, so no rules were produced.',
						'job_id'      => $job_id,
						'detail'      => array(
							'transactions'  => 0,
							'rules_emitted' => 0,
						),
						'duration_ms' => $elapsed_ms,
					)
				);
				// New completed job → invalidate warm recommendation
				// caches so the storefront/REST don't keep serving the
				// previous job's results past the TTL.
				\MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver::flush_recommendation_cache();
				return array(
					'job_id'        => $job_id,
					'status'        => 'done',
					'rules_emitted' => 0,
					'transactions'  => 0,
					'runtime_ms'    => $elapsed_ms,
				);
			}

			$engine = $this->resolve_engine( $requested_engine );

			// Engine selection diagnostics. Woo mining is local and the
			// runner does NOT silently fall back (an engine this build
			// cannot run throws, landing in job_failed below), so on the
			// happy path the engine that runs equals the engine requested.
			$this->diagnostics->record_event(
				array(
					'category' => DiagnosticEvents::CATEGORY_MINING,
					'phase'    => 'mining',
					'code'     => 'engine_selected',
					'message'  => sprintf( 'Selected the %s engine.', $this->engine_label( $requested_engine ) ),
					'job_id'   => $job_id,
					'detail'   => array( 'engine' => $requested_engine ),
				)
			);

			// Re-run safety: nuke prior rules for this job_id before
			// inserting. Idempotent for retries.
			$this->rules->delete_for_job( $job_id );

			$mine_started = microtime( true );
			$result       = $engine->mine( $cfg, $transactions );
			$this->rules->insert_for_job( $job_id, $result->rules );
			$mine_ms = (int) round( ( microtime( true ) - $mine_started ) * 1000 );

			$this->diagnostics->record_event(
				array(
					'category'    => DiagnosticEvents::CATEGORY_MINING,
					'phase'       => 'mining',
					'code'        => 'mined',
					'message'     => sprintf(
						'Mined %d rules with the %s engine.',
						$result->metrics->rules_emitted,
						$this->engine_label( $requested_engine )
					),
					'job_id'      => $job_id,
					'detail'      => array(
						'rules_emitted'         => $result->metrics->rules_emitted,
						'transactions_analyzed' => $result->metrics->transactions_analyzed,
						'engine_used'           => $requested_engine,
					),
					'duration_ms' => $mine_ms,
				)
			);

			// Scoring on Woo happens inside the engine's utility computation
			// and the promotion step; record the rule count that was scored
			// and persisted so the deep log accounts for the scoring phase.
			$this->diagnostics->record_event(
				array(
					'category' => DiagnosticEvents::CATEGORY_MINING,
					'phase'    => 'scoring',
					'code'     => 'scored',
					'message'  => sprintf( 'Scored %d rules.', $result->metrics->rules_emitted ),
					'job_id'   => $job_id,
					'detail'   => array( 'rules_emitted' => $result->metrics->rules_emitted ),
				)
			);

			// Mining + rule persistence is the stage that scans every
			// transaction, so once it lands the progress bar is
			// effectively complete. Tick processed up to the full corpus
			// (mirrors the BigCommerce processedOrders write). The status
			// stays "running" until mark_done() below; the remaining
			// substitution + promotion work is small and bounded.
			$this->jobs->set_processed_transactions( $job_id, $total_transactions );

			// Build substitutions from the same transactions. Answers
			// "if X is unavailable, what's the closest replacement?".
			// Runs in the same try so the job is atomic: rules +
			// substitutes either both persist or both fail.
			$substitution_builder = new SubstitutionBuilder();
			$substitution_rows    = $substitution_builder->build( $transactions );
			$this->substitutions->insert_for_job( $job_id, $substitution_rows );

			// Promote rules → opportunities so the admin grid has
			// something to show as soon as the job finishes. Runs
			// inside the same try so promotion failures fail the
			// job (rather than landing a half-baked state).
			$promoter           = new OpportunityPromoter( $this->wpdb, $this->opportunities );
			$promoted_count     = $promoter->promote_for_job( $job_id );
			$substitution_count = count( $substitution_rows );

			$this->diagnostics->record_event(
				array(
					'category' => DiagnosticEvents::CATEGORY_PROMOTION,
					'phase'    => 'persisted',
					'code'     => 'persisted',
					'message'  => sprintf(
						'Persisted %d substitutions and promoted %d opportunities.',
						$substitution_count,
						(int) $promoted_count
					),
					'job_id'   => $job_id,
					'detail'   => array(
						'substitutions_built'    => $substitution_count,
						'opportunities_promoted' => (int) $promoted_count,
					),
				)
			);

			$elapsed_ms = (int) round( ( microtime( true ) - $started ) * 1000 );
			$this->jobs->mark_done( $job_id, $result->metrics, $elapsed_ms );

			$this->diagnostics->record_event(
				array(
					'category'    => DiagnosticEvents::CATEGORY_MINING,
					'phase'       => 'persisted',
					'code'        => 'completed',
					'message'     => sprintf(
						'Mining run completed in %ds using the %s engine.',
						(int) round( $elapsed_ms / 1000 ),
						$this->engine_label( $requested_engine )
					),
					'job_id'      => $job_id,
					'detail'      => array(
						'duration_ms'   => $elapsed_ms,
						'engine_used'   => $requested_engine,
						'rules_emitted' => $result->metrics->rules_emitted,
					),
					'duration_ms' => $elapsed_ms,
				)
			);

			// New completed job → invalidate warm recommendation caches.
			// The new job_id already shadows old keys, but bumping the
			// generation salt drops the previous job's warm entries
			// immediately rather than letting them age out over the TTL.
			\MarketBasketAnalysis\WooCommerce\Frontend\RecommendationsResolver::flush_recommendation_cache();

			$summary = array(
				'job_id'        => $job_id,
				'status'        => 'done',
				'rules_emitted' => $result->metrics->rules_emitted,
				'transactions'  => $result->metrics->transactions_analyzed,
				'runtime_ms'    => $elapsed_ms,
			);

			// Fire the completion hook AFTER persistence + scoring
			// so listeners (Notifier::on_job_completed) can read the
			// final opportunities table. Synchronous: any email +
			// webhook costs are inside this caller's request.
			do_action( 'mbawoo_job_completed', $job_id, $summary );

			return $summary;
		} catch ( \Throwable $e ) {
			$elapsed_ms = (int) round( ( microtime( true ) - $started ) * 1000 );

			// A spent provider rate-limit budget is not a misconfiguration:
			// tag it with a distinct code + LLM category so the onboarding
			// run surfaces a rate-limit-specific terminal state instead of the
			// generic "check the Jobs page" hint, and mark_failed stores the
			// clean LlmRateLimitException message (no raw 429 body reaches the
			// Jobs page).
			$is_rate_limited = $e instanceof \MarketBasketAnalysis\WooCommerce\Ai\LlmRateLimitException;

			$this->jobs->mark_failed( $job_id, $e->getMessage() );
			$this->diagnostics->record_event(
				array(
					'category'    => $is_rate_limited ? DiagnosticEvents::CATEGORY_LLM : DiagnosticEvents::CATEGORY_MINING,
					'level'       => DiagnosticEvents::LEVEL_ERROR,
					'code'        => $is_rate_limited ? 'rate_limited_terminal' : 'job_failed',
					'message'     => sprintf( 'Mining run failed: %s', mb_substr( $e->getMessage(), 0, 200 ) ),
					'job_id'      => $job_id,
					'detail'      => array( 'reason' => mb_substr( $e->getMessage(), 0, 1000 ) ),
					'duration_ms' => $elapsed_ms,
				)
			);
			$summary = array(
				'job_id'        => $job_id,
				'status'        => 'failed',
				'rules_emitted' => 0,
				'transactions'  => 0,
				'runtime_ms'    => $elapsed_ms,
				'error'         => $e->getMessage(),
			);
			do_action( 'mbawoo_job_failed', $job_id, $summary );
			return $summary;
		}
	}

	/**
	 * Human-readable engine label for diagnostic messages. Mirrors the
	 * engineLabel() helper in the BigCommerce runJob. Falls back to the
	 * canonical name for any engine added later.
	 */
	private function engine_label( string $engine ): string {
		return match ( $engine ) {
			'sql_pairs'       => 'SQL pairs',
			'fp_growth'       => 'FP-Growth',
			'seasonal_cohort' => 'seasonal cohort',
			'return_aware'    => 'return-aware',
			'hui'             => 'revenue-weighted HUI',
			'ai_catalog'      => 'AI Catalog',
			default           => $engine,
		};
	}

	/**
	 * Count distinct product_ids across every transaction. Used by the
	 * memory-cap guard above; kept as a separate method so unit tests
	 * can exercise the threshold without spinning up an engine.
	 *
	 * @param array<int, int[]> $transactions
	 */
	private function count_unique_skus( array $transactions ): int {
		$seen = array();
		foreach ( $transactions as $items ) {
			foreach ( $items as $pid ) {
				$seen[ (int) $pid ] = true;
			}
		}
		return count( $seen );
	}

	private function resolve_engine( string $name ): EngineInterface {

		return $this->engine_factory->make( $name );
	}
}
