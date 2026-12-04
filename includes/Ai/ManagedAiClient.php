<?php
/**
 * MBA's managed AI: AI for Plus stores with no key to set up.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Ai;

use MarketBasketAnalysis\WooCommerce\Capabilities;
use MarketBasketAnalysis\WooCommerce\Service\Mining\HostedClient;

defined( 'ABSPATH' ) || exit;

/**
 * A Plus store gets AI through MBA's hosted backend, capped per store per
 * month (the budget of its plan step). The merchant's own provider key is
 * the fallback and always wins when present (AiClientFactory::select()). A
 * Free store never reaches this client: is_available() needs a connected
 * MBA Plus licence.
 *
 * OPT-IN. This client contacts a server outside the store, so it stays off
 * until the merchant ticks "Use MBA's AI for suggestions" in Settings
 * (OPT_ENABLED, off by default). Connecting a licence alone does not switch
 * it on.
 *
 * WHAT IS SENT. Catalog text only: for each product its id, name, first
 * category, price, and cost when one is set. For the sense check, the two
 * product names and categories of a pair and how many orders held both.
 * For bundle copy, the product names. Never a customer, an order row, an
 * email or an address. Every request also carries the licence key and the
 * site URL, as every hosted request does (Service\Mining\HostedClient).
 *
 * Endpoints (hosted backend, see docs/PRICING-2026-11.md for the budget):
 *
 *   POST api/v1/ai/pairings     { products, target_ids, max_pairs_per_target? }
 *                               -> { pairs, covered, remaining, usage }
 *   POST api/v1/ai/sense-check  { pairs } -> { verdicts, usage }
 *   POST api/v1/ai/bundle-copy  { titles } -> { name, description, usage }
 *   GET  api/v1/ai/usage        -> { budget_usd, spent_usd, resets_on, plan_step }
 *
 * Every method returns an array with `ok`. On failure `error` is one of the
 * ERROR_* values and nothing throws, so a mining run that calls this never
 * fails because of it.
 *
 * This class also implements LlmClientInterface so the factory can hand it
 * to code written against that interface. It serves the three tasks above
 * and takes no free prompt: send_prompt() throws.
 */
class ManagedAiClient implements LlmClientInterface {

	/** 'yes' when the merchant opted in to managed AI. Off by default. */
	public const OPT_ENABLED = 'mbawoo_managed_ai_enabled';

	/** The most products one pairings request may carry. */
	public const MAX_PRODUCTS_PER_REQUEST = 5000;

	/** The most pairs one sense-check request carries. */
	public const MAX_SENSE_CHECK_PAIRS = 100;

	public const ERROR_NOT_AVAILABLE    = 'not_available';
	public const ERROR_UNAUTHORIZED     = 'unauthorized';
	public const ERROR_PLUS_REQUIRED    = 'plus_required';
	public const ERROR_BUDGET_EXHAUSTED = 'budget_exhausted';
	public const ERROR_AI_UNAVAILABLE   = 'ai_unavailable';
	public const ERROR_TRANSPORT        = 'transport';

	/** Transient holding the last usage answer, so Settings does not call out on every load. */
	private const USAGE_TRANSIENT = 'mbawoo_managed_ai_usage';

	private HostedClient $hosted;

	public function __construct( ?HostedClient $hosted = null ) {
		$this->hosted = $hosted ?? new HostedClient();
	}

	/** True when the merchant ticked the managed AI checkbox. */
	public static function is_opted_in(): bool {
		return get_option( self::OPT_ENABLED, 'no' ) === 'yes';
	}

	/**
	 * True when managed AI may be used: the merchant opted in and MBA Plus
	 * is connected. A Free store is never available, so it never spends
	 * MBA's tokens.
	 */
	public static function is_available(): bool {
		return self::is_opted_in() && Capabilities::plus_connected();
	}

	public function is_configured(): bool {
		return self::is_available();
	}

	/**
	 * Managed AI answers set tasks, not free prompts.
	 *
	 * @throws \RuntimeException Always.
	 */
	public function send_prompt( string $user_prompt, ?string $system_prompt = null ): string {
		throw new \RuntimeException( 'Managed AI does not take a free prompt. Use pairings(), sense_check() or bundle_copy().' );
	}

	public function set_retry_notifier( ?callable $notifier ): void {
		// Nothing to notify: the hosted backend handles provider retries.
		unset( $notifier );
	}

	/**
	 * Ask for pairings for the target products.
	 *
	 * @param array<int, array{id:int, title:string, type?:string, price:float, cost?:float}> $products   Catalog text, at most MAX_PRODUCTS_PER_REQUEST.
	 * @param int[]                                                                             $target_ids The products that need a pairing.
	 * @param int|null                                                                          $max_pairs_per_target Optional cap per target.
	 *
	 * @return array{ok:bool, error?:string, resets_on?:string, pairs?:array<int, array{a_id:int, b_id:int, confidence:float, reason:string}>, covered?:int, remaining?:int}
	 */
	public function pairings( array $products, array $target_ids, ?int $max_pairs_per_target = null ): array {
		$payload = array(
			'products'   => array_values( array_slice( $products, 0, self::MAX_PRODUCTS_PER_REQUEST ) ),
			'target_ids' => array_values( array_map( 'intval', $target_ids ) ),
		);
		if ( $max_pairs_per_target !== null && $max_pairs_per_target > 0 ) {
			$payload['max_pairs_per_target'] = $max_pairs_per_target;
		}
		$result = $this->call( 'POST', 'api/v1/ai/pairings', $payload );
		if ( ! $result['ok'] ) {
			return $result;
		}
		$body  = $result['body'];
		$pairs = array();
		foreach ( (array) ( $body['pairs'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$a = (int) ( $row['a_id'] ?? 0 );
			$b = (int) ( $row['b_id'] ?? 0 );
			if ( $a <= 0 || $b <= 0 || $a === $b ) {
				continue;
			}
			$pairs[] = array(
				'a_id'       => $a,
				'b_id'       => $b,
				'confidence' => max( 0.0, min( 1.0, (float) ( $row['confidence'] ?? 0 ) ) ),
				'reason'     => self::clean_sentence( (string) ( $row['reason'] ?? '' ) ),
			);
		}
		return array(
			'ok'        => true,
			'pairs'     => $pairs,
			'covered'   => max( 0, (int) ( $body['covered'] ?? count( $target_ids ) ) ),
			'remaining' => max( 0, (int) ( $body['remaining'] ?? 0 ) ),
		);
	}

	/**
	 * Ask whether each order-based pair makes sense.
	 *
	 * @param array<int, array{a:array{id:int, title:string, type?:string}, b:array{id:int, title:string, type?:string}, times_bought_together:int}> $pairs At most MAX_SENSE_CHECK_PAIRS.
	 *
	 * @return array{ok:bool, error?:string, resets_on?:string, verdicts?:array<int, array{a_id:int, b_id:int, verdict:string, reason:string}>}
	 */
	public function sense_check( array $pairs ): array {
		$result = $this->call(
			'POST',
			'api/v1/ai/sense-check',
			array( 'pairs' => array_values( array_slice( $pairs, 0, self::MAX_SENSE_CHECK_PAIRS ) ) )
		);
		if ( ! $result['ok'] ) {
			return $result;
		}
		$verdicts = array();
		foreach ( (array) ( $result['body']['verdicts'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$verdict = \MarketBasketAnalysis\WooCommerce\Mining\PairSource::normalise_verdict( (string) ( $row['verdict'] ?? '' ) );
			$a       = (int) ( $row['a_id'] ?? 0 );
			$b       = (int) ( $row['b_id'] ?? 0 );
			if ( $verdict === '' || $a <= 0 || $b <= 0 ) {
				continue;
			}
			$verdicts[] = array(
				'a_id'    => $a,
				'b_id'    => $b,
				'verdict' => $verdict,
				'reason'  => self::clean_sentence( (string) ( $row['reason'] ?? '' ) ),
			);
		}
		return array(
			'ok'       => true,
			'verdicts' => $verdicts,
		);
	}

	/**
	 * Ask for a bundle name and description.
	 *
	 * @param string[] $titles Product names in the bundle.
	 *
	 * @return array{ok:bool, error?:string, resets_on?:string, name?:string, description?:string}
	 */
	public function bundle_copy( array $titles ): array {
		$result = $this->call( 'POST', 'api/v1/ai/bundle-copy', array( 'titles' => array_values( array_map( 'strval', $titles ) ) ) );
		if ( ! $result['ok'] ) {
			return $result;
		}
		return array(
			'ok'          => true,
			'name'        => self::clean_sentence( (string) ( $result['body']['name'] ?? '' ) ),
			'description' => self::clean_sentence( (string) ( $result['body']['description'] ?? '' ) ),
		);
	}

	/**
	 * This month's managed AI usage. Cached for ten minutes, and refreshed
	 * from the `usage` block of any task answer, so the Settings screen
	 * does not contact the backend on every load.
	 *
	 * @return array{ok:bool, error?:string, budget_usd?:float, spent_usd?:float, resets_on?:string, plan_step?:string}
	 */
	public function usage( bool $refresh = false ): array {
		if ( ! $refresh ) {
			$cached = get_transient( self::USAGE_TRANSIENT );
			if ( is_array( $cached ) && isset( $cached['budget_usd'] ) ) {
				return array( 'ok' => true ) + $cached;
			}
		}
		$result = $this->call( 'GET', 'api/v1/ai/usage', null );
		if ( ! $result['ok'] ) {
			return $result;
		}
		$usage = self::usage_fields( $result['body'] );
		set_transient( self::USAGE_TRANSIENT, $usage, 10 * MINUTE_IN_SECONDS );
		return array( 'ok' => true ) + $usage;
	}

	/**
	 * One call to the hosted backend, with the contract's error answers
	 * mapped to ERROR_* values. Never throws.
	 *
	 * @param array<string, mixed>|null $payload
	 * @return array{ok:bool, error?:string, resets_on?:string, body?:array<string, mixed>}
	 */
	private function call( string $method, string $path, ?array $payload ): array {
		if ( ! self::is_available() ) {
			return array(
				'ok'    => false,
				'error' => self::ERROR_NOT_AVAILABLE,
			);
		}
		try {
			$response = $this->hosted->request( $method, $path, $payload );
		} catch ( \Throwable $e ) {
			return array(
				'ok'    => false,
				'error' => self::ERROR_TRANSPORT,
			);
		}
		$status = (int) $response['status'];
		$body   = is_array( $response['body'] ) ? $response['body'] : array();

		if ( $status >= 200 && $status < 300 ) {
			// Any answer may carry the month's usage; keep the latest.
			if ( isset( $body['usage'] ) && is_array( $body['usage'] ) && isset( $body['usage']['budget_usd'] ) ) {
				set_transient( self::USAGE_TRANSIENT, self::usage_fields( $body['usage'] ), 10 * MINUTE_IN_SECONDS );
			}
			return array(
				'ok'   => true,
				'body' => $body,
			);
		}

		$error = self::ERROR_TRANSPORT;
		if ( 401 === $status ) {
			$error = self::ERROR_UNAUTHORIZED;
		} elseif ( 402 === $status ) {
			$error = self::ERROR_PLUS_REQUIRED;
		} elseif ( 429 === $status ) {
			$error = self::ERROR_BUDGET_EXHAUSTED;
		} elseif ( 503 === $status ) {
			$error = self::ERROR_AI_UNAVAILABLE;
		}
		$failure = array(
			'ok'    => false,
			'error' => $error,
		);
		if ( isset( $body['resets_on'] ) ) {
			$failure['resets_on'] = sanitize_text_field( (string) $body['resets_on'] );
		}
		return $failure;
	}

	/**
	 * The usage numbers of an answer, typed.
	 *
	 * @param array<string, mixed> $raw
	 * @return array{budget_usd:float, spent_usd:float, resets_on:string, plan_step:string}
	 */
	private static function usage_fields( array $raw ): array {
		return array(
			'budget_usd' => max( 0.0, (float) ( $raw['budget_usd'] ?? 0 ) ),
			'spent_usd'  => max( 0.0, (float) ( $raw['spent_usd'] ?? 0 ) ),
			'resets_on'  => sanitize_text_field( (string) ( $raw['resets_on'] ?? '' ) ),
			'plan_step'  => sanitize_key( (string) ( $raw['plan_step'] ?? '' ) ),
		);
	}

	/** One line of plain text from the backend, capped. */
	private static function clean_sentence( string $text ): string {
		$text = trim( wp_strip_all_tags( $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 2000 ) : substr( $text, 0, 2000 );
	}
}
