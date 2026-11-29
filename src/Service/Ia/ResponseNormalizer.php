<?php

namespace WPIA\Service\Ia;

use JsonException;

class ResponseNormalizer {
	private const MAX_RESPONSE_SIZE = 1048576;
	private const MAX_RETRY_AFTER   = 3600;

	/** Raisons d'arrêt d'une réponse coupée par la limite de tokens ou de contexte. */
	private const TRUNCATION_REASONS = array( 'length', 'max_tokens', 'model_length', 'model_context_window_exceeded' );

	/** Raisons d'arrêt d'un refus ou d'un filtrage, renvoyés avec un HTTP 200. */
	private const REFUSAL_REASONS = array( 'refusal', 'content_filter' );

	/**
	 * @param array|\WP_Error $response
	 * @return array{content:string,model:string,usage:array{input_tokens:?int,output_tokens:?int,total_tokens:?int,cache_read_tokens?:int},tronquee?:bool,raison_arret?:string}|\WP_Error
	 */
	public function normalize( string $provider, $response, string $configured_model ): array|\WP_Error {
		if ( is_wp_error( $response ) ) {
			$error = strtolower( $response->get_error_code() . ' ' . $response->get_error_message() );
			if ( str_contains( $error, 'timeout' ) || str_contains( $error, 'timed out' ) ) {
				return $this->error( 'wpia_timeout', __( 'Le délai de réponse du fournisseur est dépassé.', 'plugin-wordpress-ia' ) );
			}

			return $this->error( 'wpia_network_error', __( 'Le fournisseur est momentanément inaccessible.', 'plugin-wordpress-ia' ) );
		}

		if ( ! is_array( $response ) ) {
			return $this->error( 'wpia_invalid_response', __( 'Le fournisseur a retourné une réponse invalide.', 'plugin-wordpress-ia' ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			return $this->httpError( $response, $status );
		}

		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || '' === trim( $body ) || strlen( $body ) > self::MAX_RESPONSE_SIZE ) {
			return $this->error( 'wpia_invalid_response', __( 'Le fournisseur a retourné une réponse invalide.', 'plugin-wordpress-ia' ), $status );
		}

		try {
			$data = json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException $exception ) {
			return $this->error( 'wpia_invalid_response', __( 'Le fournisseur a retourné une réponse invalide.', 'plugin-wordpress-ia' ), $status );
		}

		if ( ! is_array( $data ) ) {
			return $this->error( 'wpia_invalid_response', __( 'Le fournisseur a retourné une réponse invalide.', 'plugin-wordpress-ia' ), $status );
		}

		// La raison d'arrêt passe avant le contenu : un refus peut arriver sans aucun texte.
		$stop_reason = $this->extractStopReason( $provider, $data );
		if ( null !== $stop_reason && in_array( $stop_reason, self::REFUSAL_REASONS, true ) ) {
			return $this->error( 'wpia_refusal', __( 'Le modèle n’a pas pu répondre à cette question.', 'plugin-wordpress-ia' ), $status );
		}
		if ( 'error' === $stop_reason ) {
			return $this->error( 'wpia_provider_error', __( 'Le fournisseur n’a pas pu traiter la demande.', 'plugin-wordpress-ia' ), $status );
		}

		if ( ! $this->hasContentField( $provider, $data ) ) {
			return $this->error( 'wpia_invalid_response', __( 'Le fournisseur a retourné une réponse invalide.', 'plugin-wordpress-ia' ), $status );
		}

		$content = $this->extractContent( $provider, $data );
		if ( null === $content ) {
			return $this->error( 'wpia_invalid_response', __( 'Le fournisseur a retourné une réponse invalide.', 'plugin-wordpress-ia' ), $status );
		}
		if ( '' === trim( $content ) ) {
			return $this->error( 'wpia_empty_response', __( 'Le fournisseur n’a retourné aucun texte.', 'plugin-wordpress-ia' ), $status );
		}

		$model = isset( $data['model'] ) && is_string( $data['model'] ) && '' !== $data['model']
			? sanitize_text_field( $data['model'] )
			: $configured_model;

		$result = array(
			'content' => $content,
			'model'   => $model,
			'usage'   => $this->extractUsage( $provider, $data ),
		);

		// Réponse coupée : le texte partiel est conservé (il est utile et a été facturé).
		if ( null !== $stop_reason && in_array( $stop_reason, self::TRUNCATION_REASONS, true ) ) {
			$result['tronquee']     = true;
			$result['raison_arret'] = $stop_reason;
		}

		return $result;
	}

	/**
	 * `finish_reason` (OpenAI, Mistral, personnalisé), `stop_reason` (Anthropic) ou
	 * `done_reason` (Ollama). Toujours passée par sanitize_key() : elle finit dans le journal.
	 *
	 * @param array<string, mixed> $data
	 */
	private function extractStopReason( string $provider, array $data ): ?string {
		if ( 'anthropic' === $provider ) {
			$reason = $data['stop_reason'] ?? null;
		} elseif ( 'ollama' === $provider ) {
			$reason = $data['done_reason'] ?? null;
		} else {
			$reason = isset( $data['choices'][0] ) && is_array( $data['choices'][0] ) ? ( $data['choices'][0]['finish_reason'] ?? null ) : null;
		}

		if ( ! is_string( $reason ) || '' === $reason ) {
			return null;
		}

		$reason = substr( sanitize_key( $reason ), 0, 64 );
		return '' === $reason ? null : $reason;
	}

	/**
	 * Réponse HTTP hors 2xx. Seuls un code machine et l'identifiant de requête sont
	 * extraits pour le journal : jamais le message, qui peut reprendre un morceau de clé.
	 *
	 * @param array<string, mixed> $response
	 */
	private function httpError( array $response, int $status ): \WP_Error {
		$data = array( 'status' => $status );

		$provider_code = $this->extractProviderCode( wp_remote_retrieve_body( $response ) );
		if ( null !== $provider_code ) {
			$data['provider_code'] = $provider_code;
		}

		$request_id = $this->extractRequestId( $response );
		if ( null !== $request_id ) {
			$data['request_id'] = $request_id;
		}

		if ( 401 === $status || 403 === $status ) {
			return new \WP_Error( 'wpia_authentication_error', __( 'L’authentification auprès du fournisseur a échoué.', 'plugin-wordpress-ia' ), $data );
		}

		if ( 429 === $status || 503 === $status || 529 === $status ) {
			$retry_after = $this->extractRetryAfter( $response );
			if ( null !== $retry_after ) {
				$data['retry_after'] = $retry_after;
			}

			return new \WP_Error(
				429 === $status ? 'wpia_rate_limited' : 'wpia_provider_unavailable',
				__( 'Le service est très sollicité, réessayez dans un instant.', 'plugin-wordpress-ia' ),
				$data
			);
		}

		return new \WP_Error( 'wpia_provider_error', __( 'Le fournisseur n’a pas pu traiter la demande.', 'plugin-wordpress-ia' ), $data );
	}

	/**
	 * Ordre : error.code, error.type (OpenAI, Anthropic), puis code, type (Mistral).
	 * Ollama renvoie `error` sous forme de chaîne libre : aucun code n'en est tiré.
	 *
	 * @param mixed $body
	 */
	private function extractProviderCode( $body ): ?string {
		if ( ! is_string( $body ) || '' === trim( $body ) || strlen( $body ) > self::MAX_RESPONSE_SIZE ) {
			return null;
		}

		$data = json_decode( $body, true, 32 );
		if ( ! is_array( $data ) ) {
			return null;
		}

		$candidates = array();
		if ( isset( $data['error'] ) && is_array( $data['error'] ) ) {
			$candidates[] = $data['error']['code'] ?? null;
			$candidates[] = $data['error']['type'] ?? null;
		}
		$candidates[] = $data['code'] ?? null;
		$candidates[] = $data['type'] ?? null;

		foreach ( $candidates as $candidate ) {
			if ( ! is_string( $candidate ) && ! is_int( $candidate ) ) {
				continue;
			}
			$code = substr( sanitize_key( (string) $candidate ), 0, 64 );
			if ( '' !== $code ) {
				return $code;
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $response
	 */
	private function extractRequestId( array $response ): ?string {
		foreach ( array( 'x-request-id', 'request-id' ) as $name ) {
			$value = $this->header( $response, $name );
			if ( null !== $value && 1 === preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $value ) ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * Seule la forme en secondes est lue ; une date HTTP est ignorée.
	 *
	 * @param array<string, mixed> $response
	 */
	private function extractRetryAfter( array $response ): ?int {
		$value = $this->header( $response, 'retry-after' );
		if ( null === $value || '' === $value || ! ctype_digit( $value ) || strlen( $value ) > 10 ) {
			return null;
		}

		return min( (int) $value, self::MAX_RETRY_AFTER );
	}

	/**
	 * wp_remote_retrieve_header() renvoie un tableau quand l'en-tête est répété.
	 *
	 * @param array<string, mixed> $response
	 */
	private function header( array $response, string $name ): ?string {
		$value = wp_remote_retrieve_header( $response, $name );
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}

		return is_string( $value ) && '' !== $value ? trim( $value ) : null;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function hasContentField( string $provider, array $data ): bool {
		if ( 'anthropic' === $provider ) {
			return isset( $data['content'] ) && is_array( $data['content'] );
		}

		if ( 'ollama' === $provider ) {
			return isset( $data['message'] ) && is_array( $data['message'] ) && array_key_exists( 'content', $data['message'] );
		}

		return isset( $data['choices'][0]['message'] )
			&& is_array( $data['choices'][0]['message'] )
			&& array_key_exists( 'content', $data['choices'][0]['message'] );
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function extractContent( string $provider, array $data ): ?string {
		if ( 'anthropic' === $provider ) {
			if ( ! isset( $data['content'] ) || ! is_array( $data['content'] ) ) {
				return null;
			}

			$parts = array();
			foreach ( $data['content'] as $block ) {
				if ( ! is_array( $block ) || ! isset( $block['type'], $block['text'] ) || 'text' !== $block['type'] || ! is_string( $block['text'] ) ) {
					continue;
				}
				$parts[] = $block['text'];
			}

			return empty( $parts ) ? null : implode( '', $parts );
		}

		if ( 'ollama' === $provider ) {
			return isset( $data['message']['content'] ) && is_string( $data['message']['content'] )
				? $data['message']['content']
				: null;
		}

		if ( ! isset( $data['choices'][0]['message']['content'] ) ) {
			return null;
		}

		$content = $data['choices'][0]['message']['content'];
		if ( is_string( $content ) ) {
			return $content;
		}

		if ( ! is_array( $content ) ) {
			return null;
		}

		// Morceaux au format chat completions. Seuls les morceaux texte sont gardés :
		// les autres (`thinking` de Mistral Small 4, `reference`…) sont ignorés pour
		// ne jamais montrer le raisonnement au visiteur. Un morceau sans `type` mais
		// avec `text` reste accepté. Aucun morceau texte → '' (wpia_empty_response).
		$parts = array();
		foreach ( $content as $part ) {
			if ( ! is_array( $part ) ) {
				return null;
			}
			$type = $part['type'] ?? 'text';
			if ( 'text' !== $type ) {
				continue;
			}
			if ( ! isset( $part['text'] ) || ! is_string( $part['text'] ) ) {
				return null;
			}
			$parts[] = $part['text'];
		}

		return implode( '', $parts );
	}

	/**
	 * `input_tokens` compte TOUS les tokens d'entrée traités, cache compris, car c'est
	 * ce que le limiteur doit voir. Anthropic les sépare (input_tokens exclut le cache) :
	 * on additionne. Chez OpenAI, prompt_tokens inclut déjà les tokens en cache.
	 * `cache_read_tokens` n'est présent que si le fournisseur le renvoie.
	 *
	 * @param array<string, mixed> $data
	 * @return array{input_tokens:?int,output_tokens:?int,total_tokens:?int,cache_read_tokens?:int}
	 */
	private function extractUsage( string $provider, array $data ): array {
		$cache_read = null;
		if ( 'ollama' === $provider ) {
			$input  = $data['prompt_eval_count'] ?? null;
			$output = $data['eval_count'] ?? null;
		} else {
			$usage  = isset( $data['usage'] ) && is_array( $data['usage'] ) ? $data['usage'] : array();
			$input  = $usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null;
			$output = $usage['output_tokens'] ?? $usage['completion_tokens'] ?? null;

			if ( 'anthropic' === $provider ) {
				$cache_read     = $this->tokenCount( $usage['cache_read_input_tokens'] ?? null );
				$cache_creation = $this->tokenCount( $usage['cache_creation_input_tokens'] ?? null );
				if ( is_numeric( $input ) && (int) $input >= 0 ) {
					$input = (int) $input + ( $cache_read ?? 0 ) + ( $cache_creation ?? 0 );
				}
			} elseif ( isset( $usage['prompt_tokens_details'] ) && is_array( $usage['prompt_tokens_details'] ) ) {
				$cache_read = $this->tokenCount( $usage['prompt_tokens_details']['cached_tokens'] ?? null );
			}
		}

		$input  = $this->tokenCount( $input );
		$output = $this->tokenCount( $output );

		$result = array(
			'input_tokens'  => $input,
			'output_tokens' => $output,
			'total_tokens'  => null !== $input && null !== $output ? $input + $output : null,
		);
		if ( null !== $cache_read ) {
			$result['cache_read_tokens'] = $cache_read;
		}

		return $result;
	}

	/**
	 * @param mixed $value
	 */
	private function tokenCount( $value ): ?int {
		return is_numeric( $value ) && (int) $value >= 0 ? (int) $value : null;
	}

	private function error( string $code, string $message, int $status = 0 ): \WP_Error {
		return new \WP_Error(
			$code,
			$message,
			$status > 0 ? array( 'status' => $status ) : null
		);
	}
}
