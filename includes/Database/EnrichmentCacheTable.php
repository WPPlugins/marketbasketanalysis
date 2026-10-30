<?php
/**
 * Schema for wp_mbawoo_reports_enrichment_cache.
 *
 * Caches LLM enrichment suggestions for 7 days, keyed by
 * (product_id, field_type). Ported from packages/shopify/app/services/
 * catalog/enricher.server.ts (Bet 1 — catalog enrichment).
 *
 * field_type ∈ {description, alt_text, category_tags, seo_meta,
 * marketing_blurb}.
 *
 * `quality_score` and `source` are additive ranking columns the catalog
 * scanner writes when it queues a thin product as a pending suggestion:
 * quality_score is the 0..100 score from QualityScorer (lower = thinner,
 * so the review queue can surface the worst listings first) and source
 * records how the row entered the queue ('manual' for the per-product
 * Generate form, 'scan' for the batch scanner). Both default to "neutral"
 * values so dbDelta backfills existing rows in place: a row added before
 * these columns existed reads quality_score=100 (treated as "unranked, do
 * not push to the top") and source='manual'. No DDL drop or rename of any
 * existing column; this is an in-place dbDelta add.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class EnrichmentCacheTable {

	public const TABLE_SUFFIX = 'mbawoo_reports_enrichment_cache';

	/** A row queued by the per-product Generate form. */
	public const SOURCE_MANUAL = 'manual';

	/** A row queued by the batch catalog scanner. */
	public const SOURCE_SCAN = 'scan';

	/** Backfill default for the quality_score column (treated as "unranked"). */
	public const DEFAULT_QUALITY_SCORE = 100;

	public static function table_name( string $prefix ): string {
		return $prefix . self::TABLE_SUFFIX;
	}

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		$table = self::table_name( $prefix );
		return "CREATE TABLE {$table} (
            cache_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            product_id BIGINT UNSIGNED NOT NULL,
            field_type VARCHAR(32) NOT NULL,
            generated_content LONGTEXT NOT NULL,
            is_applied TINYINT(1) NOT NULL DEFAULT 0,
            applied_at DATETIME NULL,
            quality_score TINYINT UNSIGNED NOT NULL DEFAULT 100,
            source VARCHAR(16) NOT NULL DEFAULT 'manual',
            generated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL,
            PRIMARY KEY (cache_id),
            UNIQUE KEY product_field (product_id, field_type),
            KEY expires_at (expires_at),
            KEY queue_rank (is_applied, quality_score, generated_at)
        ) {$charset_collate};";
	}
}
