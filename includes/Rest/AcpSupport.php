<?php
/**
 * ACP (Agentic Commerce Protocol) translation helpers.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * PHP analog of the Shopify backend's
 * app/services/recommendations/acp.server.ts. Keeps the WooCommerce
 * plugin's ACP responses byte-compatible with the Shopify app's so a
 * single agent contract works across both platforms.
 *
 * ACP spec: https://github.com/agentic-commerce-protocol/agentic-commerce-protocol
 * Pinned to spec version: 2026-04-17 (matches ACP_SPEC_VERSION in the
 * Shopify backend so the cross-platform `API-Version` header agrees).
 *
 * Scope of what we implement (read-only, discovery-oriented):
 *
 *   1. /.well-known/agentic-commerce
 *        Discovery document advertising our recommendation +
 *        substitution endpoints (served by AcpDiscovery, NOT through
 *        the /wp-json REST router — WordPress does not route
 *        /.well-known there).
 *   2. /wp-json/marketbasketanalysis/acp/v1/recommendations
 *        ACP-shaped `ProductsResponse` of FBT recommendations. Wraps
 *        the same mined-rules lookup the native
 *        /marketbasketanalysis/v1/recommendations endpoint uses.
 *   3. /wp-json/marketbasketanalysis/acp/v1/substitutions
 *        ACP-shaped `ProductsResponse` of substitution candidates.
 *        Wraps the same SubstitutionRepository lookup the native
 *        /marketbasketanalysis/v1/substitutions endpoint uses.
 *
 * Auth: ACP uses `Authorization: Bearer <api-key>` — identical to our
 * native REST API, so we accept the same `mba_live_...` keys resolved
 * through ApiKeyRepository.
 *
 * Out of scope (deferred, advertised as not_implemented in the
 * discovery doc so agents skip us for these):
 *   - /checkout_sessions (agentic checkout + payment delegation). MBA
 *     is a recommendation engine, not a payment processor.
 *   - /feeds POST + PATCH (merchant-managed feed ingestion). Our feed
 *     is generated server-side from the merchant's WooCommerce catalog
 *     at mining time, not user-uploaded.
 */
final class AcpSupport {

	/**
	 * ACP spec version we conform to. Pinned to the same value the
	 * Shopify backend exports as ACP_SPEC_VERSION so the cross-platform
	 * `API-Version` response header (and the discovery doc) agree.
	 */
	public const SPEC_VERSION = '2026-04-17';

	/**
	 * Translate one mined recommendation row into an ACP `Product`.
	 *
	 * Mirrors recommendationToAcpProduct() in acp.server.ts. The
	 * `mba_signals` extension block carries the confidence + WooCommerce
	 * product metadata so agents can rank or filter; vanilla ACP clients
	 * ignore unknown fields per the spec convention.
	 *
	 * WooCommerce stores numeric product ids; we expose them as strings
	 * in the ACP `id` / variant `id` fields because the ACP `Product.id`
	 * and `Variant.id` are spec'd as strings (the Shopify port carries
	 * GIDs there). SKU is used as the variant id when present, falling
	 * back to the product id, matching the Shopify mapping.
	 *
	 * @param array{
	 *   product_id: int,
	 *   sku: string,
	 *   title: string,
	 *   vendor: ?string,
	 *   product_type: string,
	 *   confidence: float
	 * } $rec
	 *
	 * @return array<string, mixed>
	 */
	public static function recommendation_to_product( array $rec ): array {
		$title = $rec['title'] !== '' ? $rec['title'] : $rec['sku'];
		return array(
			'id'          => (string) $rec['product_id'],
			'title'       => $title,
			'variants'    => array(
				array(
					'id'    => $rec['sku'] !== '' ? $rec['sku'] : (string) $rec['product_id'],
					'title' => $title,
				),
			),
			'mba_signals' => array(
				'confidence'   => (float) $rec['confidence'],
				'vendor'       => $rec['vendor'],
				'product_type' => $rec['product_type'],
			),
		);
	}

	/**
	 * Translate one substitution row into an ACP `Product`.
	 *
	 * Mirrors substitutionToAcpProduct() in acp.server.ts. The standard
	 * ACP `ProductsResponse` has no native "substitute-for" semantic, so
	 * we carry the score + reason inside the `mba_signals` extension.
	 *
	 * @param array{
	 *   product_id: int,
	 *   sku: string,
	 *   title: string,
	 *   vendor: ?string,
	 *   product_type: string,
	 *   score: float,
	 *   reason: string
	 * } $sub
	 *
	 * @return array<string, mixed>
	 */
	public static function substitution_to_product( array $sub ): array {
		$title = $sub['title'] !== '' ? $sub['title'] : $sub['sku'];
		return array(
			'id'          => (string) $sub['product_id'],
			'title'       => $title,
			'variants'    => array(
				array(
					'id'    => $sub['sku'] !== '' ? $sub['sku'] : (string) $sub['product_id'],
					'title' => $title,
				),
			),
			'mba_signals' => array(
				'score'        => (float) $sub['score'],
				'reason'       => $sub['reason'],
				'vendor'       => $sub['vendor'],
				'product_type' => $sub['product_type'],
			),
		);
	}

	/**
	 * Build an ACP `Error` body. Mirrors the AcpError shape in
	 * acp.server.ts: { type, code, message, param? }.
	 *
	 * @return array<string, string>
	 */
	public static function error_body( string $type, string $code, string $message, string $param = '' ): array {
		$body = array(
			'type'    => $type,
			'code'    => $code,
			'message' => $message,
		);
		if ( $param !== '' ) {
			$body['param'] = $param;
		}
		return $body;
	}
}
