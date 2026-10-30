<?php
/**
 * Merchant-facing A/B testing ("Experiments") service, WC port.
 *
 * The named product layer on top of the per-feature measurement engines
 * already in the plugin (checkout assembly, rationale). It owns:
 *
 *   1. CRUD + lifecycle for the unified experiment definition
 *      (create / start / pause / resume / stop / delete) over
 *      wp_mbawoo_reports_experiment.
 *   2. Live assignment lookup for the one wired surface (fbt_recs):
 *      get_running( 'fbt_recs' ) feeds the storefront FBT split.
 *   3. Deterministic FNV-1a arm assignment so a shopper never flips
 *      between control and treatment across PDP re-renders and the
 *      conversion-join can re-derive the arm without persisting one row
 *      per session.
 *
 * Mirrors packages/shopify/app/services/experiments/experiments.server.ts
 * (CRUD + lifecycle) and assign.server.ts (FNV-1a bucketing). The
 * results rollup + lift math live in Service\Experiment\Analytics so the
 * stat code is single-sourced.
 *
 * WC is single-site, so store_id is 0 on a single-store install.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Experiment;

defined( 'ABSPATH' ) || exit;

final class Experiment {

	public const ARM_TREATMENT = 'treatment';
	public const ARM_CONTROL   = 'control';

	public const STATUS_DRAFT   = 'draft';
	public const STATUS_RUNNING = 'running';
	public const STATUS_PAUSED  = 'paused';
	public const STATUS_STOPPED = 'stopped';

	private const DEFAULT_SPLIT_PCT = 50;

	public function __construct(
		private readonly \wpdb $wpdb
	) {}

	public function register_hooks(): void {
		// No hooks of its own. The admin page calls CRUD/lifecycle
		// directly; the storefront beacon calls assign_arm + get_running;
		// the Conversion service owns the woocommerce_thankyou hook so the
		// surfaces stay separable.
	}

	private function table(): string {
		return $this->wpdb->prefix . 'mbawoo_reports_experiment';
	}

	/**
	 * @return array<int, string>
	 */
	public static function statuses(): array {
		return array(
			self::STATUS_DRAFT,
			self::STATUS_RUNNING,
			self::STATUS_PAUSED,
			self::STATUS_STOPPED,
		);
	}

	/**
	 * Clamp a traffic-split percent to 0..100. Non-numeric falls back to
	 * the 50% default, matching the Shopify clampSplit helper.
	 */
	public static function clamp_split( mixed $value ): int {
		if ( ! is_numeric( $value ) ) {
			return self::DEFAULT_SPLIT_PCT;
		}
		$pct = (int) $value;
		if ( $pct < 0 ) {
			return 0;
		}
		if ( $pct > 100 ) {
			return 100;
		}
		return $pct;
	}

	/**
	 * 32-bit FNV-1a hash reduced mod 100. Pure / deterministic. PHP has
	 * no Math.imul so each intermediate is masked to 32 bits by hand.
	 * Byte-identical to the Shopify fnv1aBucket + the checkout harness.
	 */
	public static function fnv1a_bucket( string $key ): int {
		$hash = 0x811c9dc5;
		$len  = strlen( $key );
		for ( $i = 0; $i < $len; $i++ ) {
			$hash ^= ord( $key[ $i ] );
			$hash  = ( $hash * 0x01000193 ) & 0xFFFFFFFF;
		}
		return $hash % 100;
	}

	/**
	 * Deterministic arm for one experiment + shopper session.
	 *
	 *   pct <= 0   -> everyone control.
	 *   pct >= 100 -> everyone treatment.
	 *   otherwise  -> bucket on fnv1a("{experiment_id}:{session}") % 100;
	 *                 treatment iff bucket < pct.
	 *
	 * Keying on experiment_id (not store) means two experiments bucket
	 * independently, so a shopper isn't correlated into the same arm
	 * across unrelated tests. Pure function (no DB) for unit testing.
	 */
	public static function assign_arm( int $experiment_id, string $session_key, int $traffic_split_pct ): string {
		$pct = self::clamp_split( $traffic_split_pct );
		if ( $pct <= 0 ) {
			return self::ARM_CONTROL;
		}
		if ( $pct >= 100 ) {
			return self::ARM_TREATMENT;
		}
		$bucket = self::fnv1a_bucket( $experiment_id . ':' . $session_key );
		return $bucket < $pct ? self::ARM_TREATMENT : self::ARM_CONTROL;
	}

	/**
	 * Normalize a raw DB row to the typed experiment shape.
	 *
	 * @param array<string, mixed> $row
	 * @return array{
	 *   experiment_id: int, store_id: int, name: string, surface: string,
	 *   hypothesis: string, goal_metric: string, control_arm: string,
	 *   treatment_arm: string, traffic_split_pct: int, status: string,
	 *   created_at: string, started_at: ?string, stopped_at: ?string
	 * }
	 */
	private static function to_record( array $row ): array {
		$surface = (string) ( $row['surface'] ?? Catalog::SURFACE_FBT_RECS );
		if ( ! Catalog::is_surface( $surface ) ) {
			$surface = Catalog::SURFACE_FBT_RECS;
		}
		$goal = (string) ( $row['goal_metric'] ?? Catalog::GOAL_CONVERSION_RATE );
		if ( ! Catalog::is_goal_metric( $goal ) ) {
			$goal = Catalog::GOAL_CONVERSION_RATE;
		}
		$status = (string) ( $row['status'] ?? self::STATUS_DRAFT );
		if ( ! in_array( $status, self::statuses(), true ) ) {
			$status = self::STATUS_DRAFT;
		}
		return array(
			'experiment_id'     => (int) ( $row['experiment_id'] ?? 0 ),
			'store_id'          => (int) ( $row['store_id'] ?? 0 ),
			'name'              => (string) ( $row['name'] ?? '' ),
			'surface'           => $surface,
			'hypothesis'        => (string) ( $row['hypothesis'] ?? '' ),
			'goal_metric'       => $goal,
			'control_arm'       => (string) ( $row['control_arm'] ?? self::ARM_CONTROL ),
			'treatment_arm'     => (string) ( $row['treatment_arm'] ?? self::ARM_TREATMENT ),
			'traffic_split_pct' => self::clamp_split( $row['traffic_split_pct'] ?? self::DEFAULT_SPLIT_PCT ),
			'status'            => $status,
			'created_at'        => (string) ( $row['created_at'] ?? '' ),
			'started_at'        => isset( $row['started_at'] ) ? (string) $row['started_at'] : null,
			'stopped_at'        => isset( $row['stopped_at'] ) ? (string) $row['stopped_at'] : null,
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function list_all( int $store_id = 0 ): array {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$table} WHERE store_id = %d ORDER BY created_at DESC, experiment_id DESC",
				$store_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		return array_map( array( self::class, 'to_record' ), $rows );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function get( int $experiment_id, int $store_id = 0 ): ?array {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$table} WHERE experiment_id = %d AND store_id = %d LIMIT 1",
				$experiment_id,
				$store_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? self::to_record( $row ) : null;
	}

	/**
	 * The single running experiment for a (store, surface), if any. Used
	 * by the wired storefront surface to decide whether to split. We keep
	 * at most one running per (store, surface) by stopping the previous
	 * one on start (see start()).
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_running( string $surface, int $store_id = 0 ): ?array {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE store_id = %d AND surface = %s AND status = %s
				 ORDER BY started_at DESC, experiment_id DESC LIMIT 1",
				$store_id,
				$surface,
				self::STATUS_RUNNING
			),
			ARRAY_A
		);
		return is_array( $row ) ? self::to_record( $row ) : null;
	}

	/**
	 * Create a draft experiment. Returns the new experiment_id, or 0 on
	 * validation failure / write error.
	 *
	 * @param array{
	 *   name?: string, surface?: string, hypothesis?: string,
	 *   goal_metric?: string, traffic_split_pct?: int|string
	 * } $input All keys optional; name + surface are validated at runtime
	 *          since the array is built from a submitted admin form.
	 */
	public function create( array $input, int $store_id = 0 ): int {
		$name = trim( (string) ( $input['name'] ?? '' ) );
		if ( '' === $name ) {
			return 0;
		}
		$surface = (string) ( $input['surface'] ?? '' );
		if ( ! Catalog::is_surface( $surface ) ) {
			return 0;
		}
		$goal = (string) ( $input['goal_metric'] ?? Catalog::GOAL_CONVERSION_RATE );
		if ( ! Catalog::is_goal_metric( $goal ) ) {
			$goal = Catalog::GOAL_CONVERSION_RATE;
		}
		$meta = Catalog::meta( $surface );

		$ok = $this->wpdb->insert(
			$this->table(),
			array(
				'store_id'          => $store_id,
				'name'              => $name,
				'surface'           => $surface,
				'hypothesis'        => trim( (string) ( $input['hypothesis'] ?? '' ) ),
				'goal_metric'       => $goal,
				'control_arm'       => self::ARM_CONTROL,
				'treatment_arm'     => self::ARM_TREATMENT,
				'traffic_split_pct' => self::clamp_split( $input['traffic_split_pct'] ?? self::DEFAULT_SPLIT_PCT ),
				'status'            => self::STATUS_DRAFT,
				'created_at'        => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		if ( false === $ok ) {
			return 0;
		}
		// Surface-level constraint check kept after the meta read so a
		// future contributor can't add a surface without meta.
		unset( $meta );
		return (int) $this->wpdb->insert_id;
	}

	/**
	 * Move an experiment to "running". Enforces one-running-per-surface
	 * by stopping any other running experiment on the same surface first,
	 * so the storefront assignment source is unambiguous. started_at is
	 * stamped only on the first start so pause/resume keeps the original
	 * analytics window floor.
	 */
	public function start( int $experiment_id, int $store_id = 0 ): bool {
		$exp = $this->get( $experiment_id, $store_id );
		if ( null === $exp ) {
			return false;
		}
		$now   = gmdate( 'Y-m-d H:i:s' );
		$table = $this->table();

		// Stop other running experiments on the same surface.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$table}
				 SET status = %s, stopped_at = %s
				 WHERE store_id = %d AND surface = %s AND status = %s AND experiment_id <> %d",
				self::STATUS_STOPPED,
				$now,
				$store_id,
				(string) $exp['surface'],
				self::STATUS_RUNNING,
				$experiment_id
			)
		);

		$started_at = ( null !== $exp['started_at'] && '' !== $exp['started_at'] )
			? (string) $exp['started_at']
			: $now;

		return $this->update_status(
			$experiment_id,
			$store_id,
			self::STATUS_RUNNING,
			array(
				'started_at' => $started_at,
				'stopped_at' => null,
			)
		);
	}

	public function pause( int $experiment_id, int $store_id = 0 ): bool {
		if ( null === $this->get( $experiment_id, $store_id ) ) {
			return false;
		}
		return $this->update_status( $experiment_id, $store_id, self::STATUS_PAUSED );
	}

	public function stop( int $experiment_id, int $store_id = 0 ): bool {
		if ( null === $this->get( $experiment_id, $store_id ) ) {
			return false;
		}
		return $this->update_status(
			$experiment_id,
			$store_id,
			self::STATUS_STOPPED,
			array( 'stopped_at' => gmdate( 'Y-m-d H:i:s' ) )
		);
	}

	public function update_traffic_split( int $experiment_id, int $traffic_split_pct, int $store_id = 0 ): bool {
		if ( null === $this->get( $experiment_id, $store_id ) ) {
			return false;
		}
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$table} SET traffic_split_pct = %d WHERE experiment_id = %d AND store_id = %d",
				self::clamp_split( $traffic_split_pct ),
				$experiment_id,
				$store_id
			)
		);
		return false !== $ok;
	}

	public function delete( int $experiment_id, int $store_id = 0 ): bool {
		$ok = $this->wpdb->delete(
			$this->table(),
			array(
				'experiment_id' => $experiment_id,
				'store_id'      => $store_id,
			),
			array( '%d', '%d' )
		);
		return false !== $ok;
	}

	/**
	 * Shared status mutation. $extra carries optional started_at /
	 * stopped_at writes (stopped_at = null clears the column).
	 *
	 * @param array{started_at?: string, stopped_at?: string|null} $extra
	 */
	private function update_status( int $experiment_id, int $store_id, string $status, array $extra = array() ): bool {
		$data   = array( 'status' => $status );
		$format = array( '%s' );
		if ( array_key_exists( 'started_at', $extra ) ) {
			$data['started_at'] = (string) $extra['started_at'];
			$format[]           = '%s';
		}
		if ( array_key_exists( 'stopped_at', $extra ) ) {
			// null clears stopped_at on resume; wpdb maps a PHP null to
			// SQL NULL when the value is null in the data array.
			$data['stopped_at'] = $extra['stopped_at'];
			$format[]           = '%s';
		}
		$ok = $this->wpdb->update(
			$this->table(),
			$data,
			array(
				'experiment_id' => $experiment_id,
				'store_id'      => $store_id,
			),
			$format,
			array( '%d', '%d' )
		);
		return false !== $ok;
	}
}
