<?php
/**
 * Prompt assembly for the per-rule rationale generator.
 *
 * Ported from packages/shopify/app/services/rationale/prompts.ts so
 * the system + user prompt are identical across platforms. Same
 * Anthropic / OpenAI client surface (single-turn user + system), same
 * one-sentence hard contract, same fallback string.
 *
 * Design notes carried over verbatim from the TS port:
 *   - System prompt is a hard contract, ONE sentence, no fluff, no
 *     emojis, must include a concrete pair-orders metric.
 *   - User prompt is data-only (rule metrics + product titles), no
 *     few-shot, so the model doesn't bias every output toward a
 *     single example phrasing.
 *   - Numbers are pre-formatted in the prompt (e.g. "73%") rather
 *     than handed raw because the Haiku-class models occasionally
 *     drop digits when asked to round.
 *
 * The shape of a "facts" array matches the TS RationaleRuleFacts:
 *   - product_a_title           string
 *   - product_b_title           string
 *   - product_a_category        string|null
 *   - product_b_category        string|null
 *   - support                   float, 0..1
 *   - confidence                float, 0..1
 *   - lift                      float
 *   - pair_order_count          int, baskets that contained both
 *   - antecedent_order_count    int, baskets that contained A
 *
 * @package MarketBasketAnalysis
 */

declare(strict_types=1);

namespace MarketBasketAnalysis\WooCommerce\Service\Rationale;

defined( 'ABSPATH' ) || exit;

final class PromptBuilder {

	/**
	 * Backcompat: English fallback. Pre-i18n callers reference this.
	 */
	public const FALLBACK_RATIONALE = 'Frequently bought together';

	/**
	 * Minimum rule.support we will ask the LLM to rationalise. Below
	 * this the pair-orders count is too small for a "X% of buyers"
	 * claim to be statistically meaningful, so we short-circuit to the
	 * fallback copy. Mirrors the TS MIN_SUPPORT_FOR_RATIONALE.
	 */
	public const MIN_SUPPORT_FOR_RATIONALE = 0.01;

	/**
	 * Closed set of locales the generator can target (multi-platform
	 * parity port, mirror of Shopify SUPPORTED_LOCALES).
	 */
	public const SUPPORTED_LOCALES = array( 'en', 'es', 'fr', 'de', 'pt', 'ja' );

	public const DEFAULT_LOCALE = 'en';

	/**
	 * English names of each locale, used in the "Reply in {language}"
	 * directive embedded in the user prompt. English names anchor
	 * better than native-language ones for the routing models.
	 */
	public const LANGUAGE_NAMES = array(
		'en' => 'English',
		'es' => 'Spanish',
		'fr' => 'French',
		'de' => 'German',
		'pt' => 'Portuguese',
		'ja' => 'Japanese',
	);

	/**
	 * Per-locale fallback strings. Used when the LLM is unconfigured,
	 * fails validation, or the rule's support is too low.
	 */
	public const FALLBACK_RATIONALES = array(
		'en' => 'Frequently bought together',
		'es' => 'Comprados juntos con frecuencia',
		'fr' => 'Frequemment achetes ensemble',
		'de' => 'Haeufig zusammen gekauft',
		'pt' => 'Frequentemente comprados juntos',
		'ja' => 'よく一緒に購入されています',
	);

	/**
	 * Per-locale marketing-fluff blocklist. Generator merges with the
	 * locale-specific list at validation time.
	 */
	public const BANNED_TOKENS_BY_LOCALE = array(
		'en' => array(
			'amazing',
			'must-have',
			'must have',
			'unlock',
			'level up',
			'game-changer',
			'game changer',
			'revolutionary',
			'transform your',
		),
		'es' => array(
			'increible',
			'imprescindible',
			'desbloquea',
			'revolucionario',
			'transforma tu',
		),
		'fr' => array(
			'incroyable',
			'incontournable',
			'revolutionnaire',
			'transformez votre',
		),
		'de' => array(
			'unglaublich',
			'unverzichtbar',
			'revolutionaer',
			'verwandeln sie ihr',
		),
		'pt' => array(
			'incrivel',
			'imperdivel',
			'revolucionario',
			'transforme seu',
		),
		'ja' => array(
			'革命的',
			'驚くべき',
			'必須',
		),
	);

	/**
	 * Normalise an incoming locale string (e.g. "es-MX") to a supported
	 * primary tag. Unknown / null -> DEFAULT_LOCALE. Never throws.
	 */
	public static function resolve_locale( ?string $input ): string {
		if ( null === $input || '' === $input ) {
			return self::DEFAULT_LOCALE;
		}
		$primary = strtolower( (string) preg_replace( '/[-_].*$/', '', $input ) );
		if ( in_array( $primary, self::SUPPORTED_LOCALES, true ) ) {
			return $primary;
		}
		return self::DEFAULT_LOCALE;
	}

	/**
	 * Walk an Accept-Language header and return the first supported
	 * locale, or null when none match.
	 */
	public static function pick_locale_from_accept_language( ?string $header ): ?string {
		if ( null === $header || '' === $header ) {
			return null;
		}
		$parts = explode( ',', $header );
		foreach ( $parts as $raw ) {
			$tag = trim( explode( ';', $raw )[0] ?? '' );
			if ( '' === $tag ) {
				continue;
			}
			$primary = strtolower( (string) preg_replace( '/[-_].*$/', '', $tag ) );
			if ( in_array( $primary, self::SUPPORTED_LOCALES, true ) ) {
				return $primary;
			}
		}
		return null;
	}

	public static function fallback_rationale( string $locale ): string {
		return self::FALLBACK_RATIONALES[ $locale ] ?? self::FALLBACK_RATIONALES['en'];
	}

	/**
	 * System prompt for the given locale. Pre-i18n callers can omit
	 * the argument and get the English copy.
	 */
	public static function system_prompt( string $locale = 'en' ): string {
		switch ( $locale ) {
			case 'es':
				return implode(
					' ',
					array(
						'Eres un comerciante de comercio electronico que escribe una justificacion de UNA oracion',
						'explicando a un comprador por que dos productos suelen comprarse juntos.',
						'Reglas estrictas que DEBES seguir:',
						'- Responde con exactamente UNA oracion. Sin preambulo, sin segunda oracion, sin lista.',
						'- Maximo 25 palabras.',
						"- Sin emojis. Sin signos de exclamacion. Sin lenguaje publicitario (nada de 'increible', 'imprescindible').",
						"- Incluye la metrica concreta de pedidos por pareja, como porcentaje o 'X de Y'.",
						'- Menciona los dos nombres de producto exactamente como te los dan.',
						'- Texto plano. Sin markdown, sin comillas, sin JSON.',
					)
				);
			case 'fr':
				return implode(
					' ',
					array(
						"Vous etes un marchand e-commerce qui redige une justification d'UNE phrase",
						'expliquant a un acheteur pourquoi deux produits sont souvent achetes ensemble.',
						'Regles strictes a respecter:',
						'- Repondez avec exactement UNE phrase. Pas de preambule, pas de seconde phrase.',
						'- 25 mots maximum.',
						"- Pas d'emojis. Pas de jargon marketing (pas de 'incroyable', 'incontournable').",
						"- Incluez la metrique concrete de commandes appariees, en pourcentage ou 'X sur Y'.",
						'- Mentionnez les deux noms de produit exactement comme donnes.',
						'- Texte brut uniquement. Pas de markdown, pas de JSON.',
					)
				);
			case 'de':
				return implode(
					' ',
					array(
						'Sie sind ein E-Commerce-Merchandiser, der eine EIN-Satz-Begruendung schreibt,',
						'warum zwei Produkte haeufig zusammen gekauft werden.',
						'Strenge Regeln, die Sie befolgen MUESSEN:',
						'- Antworten Sie mit genau EINEM Satz.',
						'- Maximal 25 Woerter.',
						"- Keine Emojis. Kein Marketing-Jargon (kein 'unglaublich', 'unverzichtbar').",
						"- Geben Sie die konkrete Paar-Bestellungs-Metrik an, als Prozentsatz oder 'X von Y'.",
						'- Nennen Sie beide Produktnamen genau wie angegeben.',
						'- Nur Klartext. Kein Markdown, kein JSON.',
					)
				);
			case 'pt':
				return implode(
					' ',
					array(
						'Voce e um comerciante de e-commerce escrevendo uma justificativa de UMA frase',
						'explicando ao comprador por que dois produtos sao frequentemente comprados juntos.',
						'Regras rigorosas que voce DEVE seguir:',
						'- Responda com exatamente UMA frase.',
						'- Maximo de 25 palavras.',
						"- Sem emojis. Sem linguagem promocional (nada de 'incrivel', 'imperdivel').",
						"- Inclua a metrica concreta de pedidos do par, como porcentagem ou 'X de Y'.",
						'- Mencione ambos os nomes de produto exatamente como dados.',
						'- Apenas texto simples. Sem markdown, sem JSON.',
					)
				);
			case 'ja':
				return implode(
					' ',
					array(
						'あなたは、2つの製品がよく一緒に購入される理由を買い物客に伝える',
						'一文の理由文を書くEコマースのマーチャンダイザーです。',
						'厳守すべきルール:',
						'- 必ず1文のみで答えてください。',
						'- 最大25語(words)。',
						'- 絵文字、感嘆符、宣伝的な表現は使用しないでください。',
						'- ユーザーが提供する具体的なペア注文指標を、パーセントまたは「YのうちX」の形式で含めてください。',
						'- 両方の製品名を、与えられたまま正確に記載してください。',
						'- プレーンテキストのみ。Markdown、引用符、JSONは不可。',
					)
				);
			case 'en':
			default:
				return implode(
					' ',
					array(
						'You are an ecommerce merchandiser writing a one-sentence rationale that',
						'tells a shopper why two products are commonly bought together.',
						'Hard rules you MUST follow:',
						'- Reply with exactly ONE sentence. No preamble, no second sentence, no list.',
						'- 25 words maximum.',
						"- No emojis. No exclamation marks. No marketing fluff (no 'amazing', 'must-have', 'unlock', 'level up').",
						"- Include the concrete pair-orders metric the user gives you, framed as a percent or 'X of Y'.",
						'- Mention both product names exactly as given. Do not rename, abbreviate, or trademark them.',
						'- Plain text only. No markdown, no quotes around the sentence, no JSON.',
					)
				);
		}
	}

	/**
	 * Build the user prompt from rule facts. Keys mirror the TS
	 * RationaleRuleFacts shape but in snake_case for PHP-side
	 * consistency.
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
	 */
	public static function user_prompt( array $facts, string $locale = 'en' ): string {
		$support_pct    = number_format( (float) $facts['support'] * 100, 1, '.', '' );
		$confidence_pct = (string) (int) round( (float) $facts['confidence'] * 100 );
		$lift           = number_format( (float) $facts['lift'], 2, '.', '' );

		$category_line = '';
		if (
			isset( $facts['product_a_category'], $facts['product_b_category'] )
			&& $facts['product_a_category'] !== null
			&& $facts['product_b_category'] !== null
			&& $facts['product_a_category'] !== ''
			&& $facts['product_b_category'] !== ''
		) {
			$category_line = sprintf(
				'Category context: %s -> %s.',
				$facts['product_a_category'],
				$facts['product_b_category']
			);
		}

		$lines = array(
			'Product A: ' . $facts['product_a_title'],
			'Product B: ' . $facts['product_b_title'],
			$category_line,
			sprintf(
				'Pair-orders in the mining window: %d of %d baskets containing Product A also contained Product B.',
				(int) $facts['pair_order_count'],
				(int) $facts['antecedent_order_count']
			),
			sprintf(
				'Confidence: %s%% of Product A buyers also bought Product B.',
				$confidence_pct
			),
			sprintf( 'Support: %s%% of all baskets.', $support_pct ),
			'Lift: ' . $lift . '.',
			'',
			sprintf(
				'Write one sentence (<=25 words) explaining why a shopper buying Product A would also want Product B, citing the confidence percentage or the "X of Y baskets" figure as concrete evidence. Reply in %s.',
				self::LANGUAGE_NAMES[ $locale ] ?? self::LANGUAGE_NAMES['en']
			),
		);

		// Drop the (possibly empty) category line so the prompt stays
		// tight; mirrors the .filter(l => l !== "") in the TS port.
		$lines = array_values(
			array_filter(
				$lines,
				static fn ( string $line ): bool => $line !== ''
			)
		);

		return implode( "\n", $lines );
	}

	/**
	 * The retry suffix the Generator appends to the user prompt on the
	 * second attempt. Kept here (next to the prompt definitions) so
	 * all model-facing text lives in one file.
	 */
	public static function retry_suffix( string $reason ): string {
		return "\n\nYour previous reply was rejected because: " . $reason
			. '. Reply with ONE sentence, <=25 words, plain text, no emojis, no marketing fluff.'
			. ' Include the pair-orders metric verbatim.';
	}
}
