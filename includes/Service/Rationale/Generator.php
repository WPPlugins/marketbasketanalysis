<?php
/**
 * One-shot LLM call that turns a mined rule into a one-sentence
 * shopper-facing rationale.
 *
 * Ported from packages/shopify/app/services/rationale/generate.server.ts.
 * Both validate_sentence() and the retry-once-with-stricter-suffix
 * flow mirror the TS implementation; the public API on this class is
 * generate() and validate_sentence() (the latter exported so unit
 * tests can exercise the rules without touching the LLM client).
 *
 * Validation contract, identical to the TS port:
 *   - empty / whitespace-only rejected
 *   - more than one sentence rejected
 *   - over 25 words rejected
 *   - emojis rejected
 *   - banned marketing tokens rejected
 *   - missing either product name rejected
 *
 * Failure mode: return the fallback string. The REST controller never
 * 5xx's on LLM trouble because the storefront widget needs a
 * guaranteed string to render under the card.
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Rationale;

use MarketBasketAnalysis\WooCommerce\Ai\AiClientFactory;
use MarketBasketAnalysis\WooCommerce\Ai\LlmClientInterface;

defined( 'ABSPATH' ) || exit;

final class Generator {

	private const MAX_WORDS = 25;

	/**
	 * Marketing-speak the system prompt already bans. We re-check
	 * client-side so a slip-through on either provider doesn't render
	 * "amazing must-have bundle!" under a product card.
	 *
	 * @var string[]
	 */
	private const BANNED_TOKENS = array(
		'amazing',
		'must-have',
		'must have',
		'unlock',
		'level up',
		'game-changer',
		'game changer',
		'revolutionary',
		'transform your',
	);

	/**
	 * Result codes used by validate_sentence() callers.
	 */
	public const REASON_EMPTY               = 'empty';
	public const REASON_EMOJI               = 'contains_emoji';
	public const REASON_TOO_LONG_PREFIX     = 'too_long';
	public const REASON_MULTI_SENTENCE      = 'multiple_sentences';
	public const REASON_BANNED_PREFIX       = 'banned_phrase';
	public const REASON_MISSING_PRODUCTS_A  = 'missing_product_name:A';
	public const REASON_MISSING_PRODUCTS_B  = 'missing_product_name:B';
	public const REASON_MISSING_PRODUCTS_AB = 'missing_product_name:AB';

	public function __construct(
		private readonly ?LlmClientInterface $client = null
	) {}

	/**
	 * Generate a one-sentence rationale for the given facts.
	 *
	 * Returns:
	 *   [
	 *     'sentence' => string,
	 *     'fallback' => bool,
	 *     'reason'   => string  // populated only when fallback=true
	 *   ]
	 *
	 * Never throws. On any unexpected failure we return the fallback
	 * so the calling REST controller can serve a 200 + fallback string
	 * without special-casing exceptions.
	 *
	 * @param array{
	 *   product_a_title: string,
	 *   product_b_title: string,
	 *   product_a_category: ?string,
	 *   product_b_category: ?string,
	 *   support: float,
	 *   confidence: float,
	 *   lift: float,
	 *   pair_order_count: int,
	 *   antecedent_order_count: int
	 * } $facts
	 *
	 * @return array{sentence: string, fallback: bool, reason: string}
	 */
	public function generate( array $facts, string $locale = 'en' ): array {
		if ( (float) $facts['support'] < PromptBuilder::MIN_SUPPORT_FOR_RATIONALE ) {
			return self::fallback( 'support_too_low', $locale );
		}

		$client = $this->client;
		if ( $client === null ) {
			try {
				$client = ( new AiClientFactory() )->create();
			} catch ( \Throwable $e ) {
				return self::fallback( 'client_load_failed:' . $e->getMessage(), $locale );
			}
		}
		if ( ! $client->is_configured() ) {
			return self::fallback( 'llm_not_configured', $locale );
		}

		$system_prompt = PromptBuilder::system_prompt( $locale );
		$user_prompt   = PromptBuilder::user_prompt( $facts, $locale );

		// First attempt.
		$first = $this->call_and_validate( $client, $system_prompt, $user_prompt, $facts );
		if ( $first['ok'] ) {
			return array(
				'sentence' => $first['sentence'],
				'fallback' => false,
				'reason'   => '',
			);
		}

		// Retry once with a stricter suffix. We pass the failure
		// reason back to the model so it can self-correct the specific
		// defect.
		$retry_prompt = $user_prompt . PromptBuilder::retry_suffix( $first['reason'] );
		$second       = $this->call_and_validate( $client, $system_prompt, $retry_prompt, $facts );
		if ( $second['ok'] ) {
			return array(
				'sentence' => $second['sentence'],
				'fallback' => false,
				'reason'   => '',
			);
		}

		return self::fallback( 'validation_failed_twice:' . $second['reason'], $locale );
	}

	/**
	 * Run the validation rules against an LLM-emitted candidate string.
	 *
	 * Exposed (public, static) so the unit tests can exercise the
	 * rules without spinning up an LLM client. Same return shape as
	 * call_and_validate(): either ['ok' => true, 'sentence' => string]
	 * or ['ok' => false, 'reason' => string].
	 *
	 * @param array{
	 *   product_a_title: string,
	 *   product_b_title: string,
	 *   product_a_category: ?string,
	 *   product_b_category: ?string,
	 *   support: float,
	 *   confidence: float,
	 *   lift: float,
	 *   pair_order_count: int,
	 *   antecedent_order_count: int
	 * } $facts
	 *
	 * @return array{ok: bool, sentence?: string, reason?: string}
	 */
	public static function validate_sentence( string $raw, array $facts ): array {
		$sentence = trim( $raw );
		if ( $sentence === '' ) {
			return array(
				'ok'     => false,
				'reason' => self::REASON_EMPTY,
			);
		}

		// Strip wrapping quotes the model sometimes adds despite the
		// prompt forbidding them.
		$len = function_exists( 'mb_strlen' )
			? mb_strlen( $sentence )
			: strlen( $sentence );
		if (
			$len >= 2
			&& (
				( $sentence[0] === '"' && $sentence[ strlen( $sentence ) - 1 ] === '"' )
				|| ( $sentence[0] === "'" && $sentence[ strlen( $sentence ) - 1 ] === "'" )
			)
		) {
			$sentence = trim( substr( $sentence, 1, -1 ) );
		}

		// Strip leading "Rationale:" / "Answer:" / "Response:" labels
		// the model sometimes prepends.
		$sentence = (string) preg_replace(
			'/^(rationale|answer|response)\s*:\s*/i',
			'',
			$sentence
		);

		// Emoji rejection. \p{Extended_Pictographic} via the /u
		// (PCRE-Unicode) flag matches the BMP emoji range Anthropic
		// /OpenAI actually emit in practice (no need to chase every
		// surrogate-pair codepoint when we control the prompt).
		if ( preg_match( '/\p{Extended_Pictographic}/u', $sentence ) === 1 ) {
			return array(
				'ok'     => false,
				'reason' => self::REASON_EMOJI,
			);
		}

		$words      = preg_split( '/\s+/', $sentence ) ?: array();
		$word_count = 0;
		foreach ( $words as $w ) {
			if ( $w !== '' ) {
				++$word_count;
			}
		}
		if ( $word_count > self::MAX_WORDS ) {
			return array(
				'ok'     => false,
				'reason' => self::REASON_TOO_LONG_PREFIX . ':' . $word_count . '_words',
			);
		}

		// Single-sentence check. Strip a single trailing
		// .!? so "Sentence." doesn't false-positive on two
		// terminators (the regex below looks for an interior
		// terminator followed by another word).
		$stripped = (string) preg_replace( '/[.!?]+\s*$/', '', $sentence );
		if ( preg_match( '/[.!?]\s+\S/', $stripped ) === 1 ) {
			return array(
				'ok'     => false,
				'reason' => self::REASON_MULTI_SENTENCE,
			);
		}

		$lower = function_exists( 'mb_strtolower' )
			? mb_strtolower( $sentence )
			: strtolower( $sentence );
		foreach ( self::BANNED_TOKENS as $banned ) {
			if ( strpos( $lower, $banned ) !== false ) {
				return array(
					'ok'     => false,
					'reason' => self::REASON_BANNED_PREFIX . ':' . $banned,
				);
			}
		}

		// Both product names must appear (case-insensitive). The whole
		// point of the rationale is to anchor the shopper on these
		// two products; a sentence that doesn't name them is useless
		// to the widget.
		$a_lower = function_exists( 'mb_strtolower' )
			? mb_strtolower( (string) $facts['product_a_title'] )
			: strtolower( (string) $facts['product_a_title'] );
		$b_lower = function_exists( 'mb_strtolower' )
			? mb_strtolower( (string) $facts['product_b_title'] )
			: strtolower( (string) $facts['product_b_title'] );
		$a_in    = ( $a_lower !== '' ) && ( strpos( $lower, $a_lower ) !== false );
		$b_in    = ( $b_lower !== '' ) && ( strpos( $lower, $b_lower ) !== false );
		if ( ! $a_in || ! $b_in ) {
			$reason = 'missing_product_name:';
			if ( ! $a_in ) {
				$reason .= 'A';
			}
			if ( ! $b_in ) {
				$reason .= 'B';
			}
			return array(
				'ok'     => false,
				'reason' => $reason,
			);
		}

		// Re-normalise trailing punctuation so the cached sentence
		// ends in exactly one period (cosmetic, downstream cards
		// expect a period).
		if ( substr( $sentence, -1 ) !== '.' ) {
			$sentence .= '.';
		}
		return array(
			'ok'       => true,
			'sentence' => $sentence,
		);
	}

	/**
	 * @param array{
	 *   product_a_title: string,
	 *   product_b_title: string,
	 *   product_a_category: ?string,
	 *   product_b_category: ?string,
	 *   support: float,
	 *   confidence: float,
	 *   lift: float,
	 *   pair_order_count: int,
	 *   antecedent_order_count: int
	 * } $facts
	 *
	 * @return array{ok: bool, sentence?: string, reason?: string}
	 */
	private function call_and_validate(
		LlmClientInterface $client,
		string $system_prompt,
		string $user_prompt,
		array $facts
	): array {
		try {
			$raw = $client->send_prompt( $user_prompt, $system_prompt );
		} catch ( \Throwable $e ) {
			return array(
				'ok'     => false,
				'reason' => 'send_prompt_failed:' . $e->getMessage(),
			);
		}
		return self::validate_sentence( $raw, $facts );
	}

	/**
	 * @return array{sentence: string, fallback: bool, reason: string}
	 */
	private static function fallback( string $reason, string $locale = 'en' ): array {
		return array(
			'sentence' => PromptBuilder::fallback_rationale( $locale ),
			'fallback' => true,
			'reason'   => $reason,
		);
	}
}
