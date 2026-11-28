<?php

namespace WPIA\Service\Ia\Fournisseur;

class OllamaProvider extends AbstractProvider {
	/** Durée de maintien du modèle en mémoire (5 minutes par défaut chez Ollama). */
	public const KEEP_ALIVE = '30m';

	/**
	 * @param array<string, mixed> $parameters `num_ctx` est calculé par OllamaContextSize.
	 * @return array|\WP_Error
	 */
	public function generate( string $base_url, string $api_key, array $parameters ): array|\WP_Error {
		$messages = $this->buildChatMessages( $parameters['systeme'], $parameters['messages'] );

		return $this->post(
			untrailingslashit( $base_url ) . '/api/chat',
			array(),
			array(
				'model'      => $parameters['model'],
				'messages'   => $messages,
				'stream'     => false,
				'keep_alive' => self::KEEP_ALIVE,
				'options'    => array(
					'temperature' => $parameters['temperature'],
					'num_predict' => $parameters['max_tokens'],
					'num_ctx'     => $parameters['num_ctx'],
				),
			),
			$parameters['timeout'],
			true
		);
	}
}
