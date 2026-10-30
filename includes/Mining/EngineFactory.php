<?php
/**
 * Builds mining engines by name.
 *
 * Centralizes the `new SqlPairsEngine() / new HuiEngine(...)` calls
 * that used to live inline in JobRunner::resolve_engine(). The runner
 * now takes a factory in its constructor and asks for engines by
 * name; tests can swap in a stub factory that returns fakes.
 *
 * Engine wiring (constructor deps per engine) lives in one place
 * here, not in the runner's match expression. When a new engine
 * lands, only this file knows how it's built.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Mining;

use MarketBasketAnalysis\WooCommerce\Cost\CostResolver;

defined( 'ABSPATH' ) || exit;

final class EngineFactory {

	public function __construct( private readonly \wpdb $wpdb ) {}

	/**
	 * Engine names this BUILD can construct. The WP.org build ships
	 * without HuiEngine.php, so `hui` is simply not an engine there;
	 * the full build includes it. Licensing is a separate dimension,
	 * answered by runnable().
	 *
	 * @return string[]
	 */
	public static function supported(): array {
		$engines = array( 'sql_pairs', 'fp_growth', 'seasonal_cohort', 'return_aware', 'ai_catalog' );
		if ( class_exists( '\\MarketBasketAnalysis\\WooCommerce\\Mining\\HuiEngine' ) ) {
			$engines[] = 'hui';
		}
		return $engines;
	}

	/**
	 * Engine names the merchant can run right now. This is the single
	 * source of truth for every whitelist and picker.
	 *
	 * @return string[]
	 */
	public static function runnable(): array {
		$engines = self::supported();
		return $engines;
	}

	/**
	 * Build an engine instance by canonical name. Callers check
	 * runnable() first.
	 *
	 * @throws \RuntimeException When the engine name is unknown or not
	 *                           part of this build.
	 */
	public function make( string $engine ): EngineInterface {
		return match ( $engine ) {
			'sql_pairs'       => new SqlPairsEngine(),
			'fp_growth'       => new FpGrowthEngine(),
			'seasonal_cohort' => new SeasonalCohortEngine( $this->wpdb ),
			'return_aware'    => new ReturnAwareEngine( $this->wpdb ),
			'hui'             => $this->make_hui(),
			'ai_catalog'      => AiCatalogEngine::from_settings(),
			default           => throw new \RuntimeException(
				sprintf( 'Engine "%s" is not yet supported.', esc_html( $engine ) )
			),
		};
	}

	private function make_hui(): EngineInterface {
		if ( ! class_exists( '\\MarketBasketAnalysis\\WooCommerce\\Mining\\HuiEngine' ) ) {
			throw new \RuntimeException( 'The hui engine is not part of this build.' );
		}
		return new HuiEngine( $this->wpdb, new CostResolver( $this->wpdb ) );
	}
}
