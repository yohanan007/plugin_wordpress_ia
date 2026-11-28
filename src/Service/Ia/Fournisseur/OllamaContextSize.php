<?php

namespace WPIA\Service\Ia\Fournisseur;

/**
 * Taille du contexte (`options.num_ctx`) envoyée à Ollama (issue 014).
 *
 * Ollama tronque le prompt sans erreur quand il dépasse `num_ctx`, et recharge
 * le modèle quand la valeur change. La taille est donc déduite des réglages
 * (budgets maximaux), pas du prompt réel : elle reste stable d'une requête à
 * l'autre et ne change que si l'administrateur modifie ses réglages.
 */
final class OllamaContextSize {
	public const MIN = 2048;
	public const MAX = 131072;

	/** Arrondi : une petite modification de réglage ne change pas la valeur. */
	public const PALIER = 4096;

	/** Règles de 009, cadrage, nom du site, séparateurs. */
	private const MARGE_REGLES = 1000;

	/**
	 * TokenEstimator compte 4 caractères par token ; en français, avec les
	 * tokenizers des modèles locaux, c'est plutôt 3 à 3,5.
	 */
	public const FACTEUR_SOUS_ESTIMATION = 1.25;

	/**
	 * @param array<string, mixed> $reglages   Réglages de AdminSettings::get().
	 * @param int                  $max_tokens Limite de sortie : num_ctx contient aussi la réponse.
	 */
	public static function calculer( array $reglages, int $max_tokens ): int {
		$besoin = (int) ( $reglages['context_token_budget'] ?? 0 )
			+ (int) ( $reglages['prompt_admin_max_tokens'] ?? 0 )
			+ ( empty( $reglages['history_enabled'] ) ? 0 : (int) ( $reglages['history_token_budget'] ?? 0 ) )
			+ (int) ceil( (int) ( $reglages['max_message_length'] ?? 0 ) / 3 )
			+ self::MARGE_REGLES
			+ max( 0, $max_tokens );

		$calcule = self::borner( (int) ( ceil( $besoin * self::FACTEUR_SOUS_ESTIMATION / self::PALIER ) * self::PALIER ) );

		$filtre = function_exists( 'apply_filters' ) ? apply_filters( 'wpia_ollama_num_ctx', $calcule, $reglages ) : $calcule;
		$filtre = is_int( $filtre ) || is_string( $filtre ) ? filter_var( $filtre, FILTER_VALIDATE_INT ) : false;

		return false === $filtre ? $calcule : self::borner( $filtre );
	}

	/**
	 * Vrai quand le prompt estimé risque de ne pas tenir dans num_ctx.
	 *
	 * @param int $estimation Tokens estimés (entrée et sortie), comme UsageLimiter::estimer().
	 */
	public static function depasse( int $estimation, int $num_ctx ): bool {
		return $estimation * self::FACTEUR_SOUS_ESTIMATION > $num_ctx;
	}

	private static function borner( int $valeur ): int {
		return min( self::MAX, max( self::MIN, $valeur ) );
	}
}
