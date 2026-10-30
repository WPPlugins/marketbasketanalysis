<?php
/**
 * Schema definition for the connector OAuth-install table
 * (wp_mbawoo_reports_integration_connection).
 *
 * One row per (store_id, provider). Stores the AES-256-GCM-encrypted
 * access + refresh tokens, the granted scope, and provider-specific
 * metadata (team_id / workspace_id / channel_id / actor_id ...).
 *
 * Encryption at rest:
 *   - cipher = AES-256-GCM
 *   - key    = first 32 bytes of sha256( wp_salt('secure_auth') )
 *   - format = base64( iv || ciphertext || tag )
 * See ConnectionRepository::encrypt / decrypt.
 *
 * Columns:
 *   connection_id    BIGINT UNSIGNED  surrogate primary key
 *   provider         VARCHAR(32)      slack|linear|notion|hubspot|salesforce
 *   store_id         INT UNSIGNED     singleton (0) on WC
 *   external_account VARCHAR(255)     team_id / workspace_id (provider's notion of "tenant")
 *   access_token_enc TEXT             AES-256-GCM ciphertext (base64 wrapped)
 *   refresh_token_enc TEXT NULL       same encoding, for providers that issue one
 *   scope            VARCHAR(512)     space- or comma-delimited grant
 *   expires_at       DATETIME NULL    token expiry (Slack tokens are long-lived; HubSpot's are not)
 *   metadata_json    LONGTEXT NULL    provider-specific shape — keep as opaque JSON
 *   created_at       DATETIME         install timestamp
 *   updated_at       DATETIME         last refresh / metadata change
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Database;

defined( 'ABSPATH' ) || exit;

final class IntegrationConnectionTable {

	public const TABLE_SUFFIX = 'mbawoo_reports_integration_connection';

	public static function table_name( string $prefix ): string {
		return $prefix . self::TABLE_SUFFIX;
	}

	public static function create_table_sql( string $prefix, string $charset_collate ): string {
		$table = self::table_name( $prefix );
		return "CREATE TABLE {$table} (
            connection_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            provider VARCHAR(32) NOT NULL,
            store_id INT UNSIGNED NOT NULL DEFAULT 0,
            external_account VARCHAR(255) NOT NULL DEFAULT '',
            access_token_enc TEXT NOT NULL,
            refresh_token_enc TEXT NULL,
            scope VARCHAR(512) NOT NULL DEFAULT '',
            expires_at DATETIME NULL,
            metadata_json LONGTEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (connection_id),
            UNIQUE KEY provider_store (provider, store_id),
            KEY provider (provider)
        ) {$charset_collate};";
	}
}
