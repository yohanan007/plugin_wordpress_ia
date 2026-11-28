<?php

namespace WPIA\Service\Ia\Fournisseur;

class OpenAiProvider extends AbstractProvider {
	/**
	 * Effort de raisonnement envoyé aux modèles qui l'acceptent : `low` suffit
	 * pour un chatbot de FAQ et limite la latence et le coût. Non réglable dans l'admin.
	 */
	private const EFFORT_RAISONNEMENT = 'low';

	/**
	 * @param array<string, mixed> $parameters
	 * @return array|\WP_Error
	 */
	public function generate( string $base_url, string $api_key, array $parameters ): array|\WP_Error {
		// Pas de `temperature` : les modèles de raisonnement (GPT-5, GPT-6, o*) la
		// refusent (400). On ne cherche pas à les détecter pour elle : la température
		// configurée ne s'applique jamais aux chatbots OpenAI.
		// `max_completion_tokens` remplace `max_tokens` (déprécié, refusé par les
		// modèles de raisonnement) ; il compte aussi les tokens de raisonnement.
		$payload = array(
			'model'                 => $parameters['model'],
			'messages'              => $this->buildChatMessages( $parameters['systeme'], $parameters['messages'] ),
			'max_completion_tokens' => $parameters['max_tokens'],
		);
		if ( $this->estModeleRaisonnement( (string) $parameters['model'] ) ) {
			$payload['reasoning_effort'] = self::EFFORT_RAISONNEMENT;
		}

		return $this->post(
			untrailingslashit( $base_url ) . '/chat/completions',
			array( 'Authorization' => 'Bearer ' . $api_key ),
			$payload,
			$parameters['timeout']
		);
	}

	/**
	 * Modèles qui acceptent `reasoning_effort` : `gpt-5*`, `gpt-6*` et `o` suivi
	 * d'un chiffre (`o3`, `o4-mini`…). Les variantes `-chat` (`gpt-5-chat-latest`)
	 * ne raisonnent pas et refusent le paramètre, comme `gpt-4o-mini` ou `gpt-4.1`.
	 */
	private function estModeleRaisonnement( string $model ): bool {
		$model = strtolower( trim( $model ) );

		return 1 === preg_match( '/^(gpt-5|gpt-6|o\d)/', $model )
			&& ! str_contains( $model, '-chat' );
	}
}
