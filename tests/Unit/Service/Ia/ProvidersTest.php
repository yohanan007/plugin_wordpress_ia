<?php
/**
 * Fournisseurs : corps des requêtes, erreurs normalisées, Ollama (014), OpenAI (013), catalogue (012).
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

foreach ( array( 'openai', 'mistral', 'anthropic', 'ollama', 'custom' ) as $type ) {
	$run(
		$type . ' request and normalized response',
		static function () use ( $type, $cipher ): void {
			$GLOBALS['wpdb']->rows = serviceRows( $type );
			$GLOBALS['wpia_options']['wpia_active_configuration'] = array(
				'provider_type' => $type,
				'provider_id'   => 1,
				'account_id'    => 1,
				'chatbot_id'    => 1,
			);
			$capture = array();
			$GLOBALS['wpia_http_callback'] = static function ( string $url, array $args ) use ( &$capture, $type ): array {
				$capture = array( 'url' => $url, 'args' => $args );
				$body = 'anthropic' === $type
					? array( 'content' => array( array( 'type' => 'text', 'text' => 'Réponse' ) ), 'usage' => array( 'input_tokens' => 5, 'output_tokens' => 3 ) )
					: ( 'ollama' === $type
						? array( 'message' => array( 'content' => 'Réponse' ), 'prompt_eval_count' => 5, 'eval_count' => 3 )
						: array( 'choices' => array( array( 'message' => array( 'content' => 'Réponse' ) ) ), 'usage' => array( 'prompt_tokens' => 5, 'completion_tokens' => 3 ) ) );

				return response( 200, json_encode( $body ) );
			};

			$result = service( $cipher )->generate( 'Prompt de test' );
			assertTrue( ! is_wp_error( $result ), $type . ' should produce a normalized response' );
			assertSameValue( 'Réponse', $result['content'], $type . ' content' );
			assertSameValue( 'test-model', $result['model'], $type . ' model fallback' );
			assertSameValue( 3, $result['usage']['output_tokens'], $type . ' output token count' );
			assertSameValue( 17, $capture['args']['timeout'], $type . ' timeout' );

			$paths = array(
				'openai'    => '/chat/completions',
				'mistral'   => '/chat/completions',
				'anthropic' => '/messages',
				'ollama'    => '/api/chat',
				'custom'    => '/chat/completions',
			);
			assertTrue( str_ends_with( $capture['url'], $paths[ $type ] ), $type . ' endpoint' );
			$payload = json_decode( $capture['args']['body'], true );
			assertSameValue( 'test-model', $payload['model'], $type . ' configured model' );
			if ( in_array( $type, array( 'anthropic', 'openai' ), true ) ) {
				assertTrue( ! array_key_exists( 'temperature', $payload ), $type . ' must not send temperature' );
			} else {
				assertSameValue( 0.4, 'ollama' === $type ? $payload['options']['temperature'] : $payload['temperature'], $type . ' temperature' );
			}
			$token_caps = array(
				'ollama' => $payload['options']['num_predict'] ?? null,
				'openai' => $payload['max_completion_tokens'] ?? null,
			);
			assertSameValue( 64, array_key_exists( $type, $token_caps ) ? $token_caps[ $type ] : $payload['max_tokens'], $type . ' token cap' );
			if ( 'openai' === $type ) {
				assertTrue( ! array_key_exists( 'max_tokens', $payload ), 'openai must not send max_tokens' );
			}
			if ( 'ollama' === $type ) {
				assertSameValue( '30m', $payload['keep_alive'] ?? null, 'ollama keep_alive' );
				assertTrue( is_int( $payload['options']['num_ctx'] ?? null ), 'ollama num_ctx' );
			} else {
				assertTrue( ! array_key_exists( 'keep_alive', $payload ) && ! str_contains( $capture['args']['body'], 'num_ctx' ), $type . ' must not send keep_alive nor num_ctx' );
			}
			assertTrue( ! str_contains( $capture['args']['body'], 'test-secret-never-log' ), $type . ' must not include the secret in the body' );

			if ( 'anthropic' === $type ) {
				assertSameValue( 'test-secret-never-log', $capture['args']['headers']['x-api-key'], 'Anthropic API key header' );
			} elseif ( 'ollama' !== $type ) {
				assertSameValue( 'Bearer test-secret-never-log', $capture['args']['headers']['Authorization'], $type . ' authorization header' );
			}
		}
	);
}

$failureCases = array(
	'timeout' => array( new WP_Error( 'http_request_failed', 'cURL error: operation timed out' ), 'wpia_timeout' ),
	'network error' => array( new WP_Error( 'http_request_failed', 'private endpoint details' ), 'wpia_network_error' ),
	'authentication' => array( response( 401, '{"error":"sensitive vendor response"}' ), 'wpia_authentication_error' ),
	'invalid JSON' => array( response( 200, '{invalid' ), 'wpia_invalid_response' ),
	'invalid structure' => array( response( 200, '{"message":"missing choices"}' ), 'wpia_invalid_response' ),
	'empty response' => array( response( 200, '{"choices":[{"message":{"content":""}}]}' ), 'wpia_empty_response' ),
);

foreach ( $failureCases as $name => $case ) {
	$run(
		$name . ' is normalized without leaking provider details',
		static function () use ( $case, $cipher ): void {
			$GLOBALS['wpdb']->rows = serviceRows( 'openai' );
			$GLOBALS['wpia_options']['wpia_active_configuration'] = array(
				'provider_type' => 'openai',
				'provider_id'   => 1,
				'account_id'    => 1,
				'chatbot_id'    => 1,
			);
			$GLOBALS['wpia_http_callback'] = static function ( string $url, array $args ) use ( $case ): array|WP_Error {
				return $case[0];
			};
			$result = service( $cipher )->generate( 'private prompt' );
			assertTrue( is_wp_error( $result ), 'failure should return WP_Error' );
			assertSameValue( $case[1], $result->get_error_code(), 'normalized error code' );
			assertTrue( ! str_contains( $result->get_error_message(), 'private endpoint' ), 'error must not reveal endpoint' );
			assertTrue( ! str_contains( $result->get_error_message(), 'sensitive vendor response' ), 'error must not reveal provider body' );
			$log = end( $GLOBALS['wpdb']->logs );
			assertTrue( ! str_contains( $log['message'], 'private prompt' ), 'logs must not contain prompts' );
			assertTrue( ! str_contains( $log['message'], 'test-secret-never-log' ), 'logs must not contain keys' );
		}
	);
}

$run(
	'missing key fails before HTTP call',
	static function () use ( $cipher ): void {
		$GLOBALS['wpdb']->rows = serviceRows( 'openai', '' );
		$GLOBALS['wpia_options']['wpia_active_configuration'] = array(
			'provider_type' => 'openai',
			'provider_id'   => 1,
			'account_id'    => 1,
			'chatbot_id'    => 1,
		);
		$called = false;
		$decrypt_calls = $cipher->decryptCalls;
		$GLOBALS['wpia_http_callback'] = static function ( string $url, array $args ) use ( &$called ): array {
			$called = true;
			return response( 200, '{}' );
		};
		$result = service( $cipher )->generate( 'Prompt' );
		assertTrue( is_wp_error( $result ), 'missing key should fail' );
		assertSameValue( 'wpia_missing_api_key', $result->get_error_code(), 'missing-key error code' );
		assertTrue( ! $called, 'missing key must not make an HTTP request' );
		assertSameValue( $decrypt_calls, $cipher->decryptCalls, 'missing key must not trigger decryption' );
	}
);

$run(
	'plaintext legacy key is rejected without decrypting or sending it',
	static function () use ( $cipher ): void {
		$GLOBALS['wpdb']->rows = serviceRows( 'openai', 'legacy-plaintext-secret' );
		$GLOBALS['wpia_options']['wpia_active_configuration'] = array(
			'provider_type' => 'openai',
			'provider_id'   => 1,
			'account_id'    => 1,
			'chatbot_id'    => 1,
		);
		$called = false;
		$decrypt_calls = $cipher->decryptCalls;
		$GLOBALS['wpia_http_callback'] = static function ( string $url, array $args ) use ( &$called ): array {
			$called = true;
			return response( 200, '{}' );
		};
		$result = service( $cipher )->generate( 'Prompt' );
		assertTrue( is_wp_error( $result ), 'plaintext secret should fail' );
		assertSameValue( 'wpia_secret_error', $result->get_error_code(), 'plaintext-key error code' );
		assertTrue( ! $called, 'plaintext key must not be sent' );
		assertSameValue( $decrypt_calls, $cipher->decryptCalls, 'plaintext key must not be decrypted' );
	}
);

foreach ( array( 'openai', 'mistral', 'anthropic', 'ollama', 'custom' ) as $type ) {
	$run(
		$type . ': generate() sends exactly the historical request body',
		static function () use ( $type, $cipher ): void {
			$capture = chatFixture( $type );
			assertTrue( ! is_wp_error( service( $cipher )->generate( 'Bonjour' ) ), 'generate should succeed' );
			$system   = array( 'role' => 'system', 'content' => 'Réponds brièvement.' );
			$user     = array( 'role' => 'user', 'content' => 'Bonjour' );
			$chat_compatible = array( 'model' => 'test-model', 'messages' => array( $system, $user ), 'temperature' => 0.4, 'max_tokens' => 80 );
			$expected        = array(
				'openai'    => array( 'model' => 'test-model', 'messages' => array( $system, $user ), 'max_completion_tokens' => 80 ),
				'mistral'   => $chat_compatible + array( 'reasoning_effort' => 'none' ),
				'custom'    => $chat_compatible,
				'anthropic' => array( 'model' => 'test-model', 'max_tokens' => 80, 'messages' => array( $user ), 'system' => 'Réponds brièvement.' ),
				'ollama'    => array( 'model' => 'test-model', 'messages' => array( $system, $user ), 'stream' => false, 'keep_alive' => '30m', 'options' => array( 'temperature' => 0.4, 'num_predict' => 80, 'num_ctx' => 12288 ) ),
			);
			assertSameValue( json_encode( $expected[ $type ], JSON_UNESCAPED_UNICODE ), $capture->body, $type . ' body' );
		}
	);

	$run(
		$type . ': two consecutive user messages are merged',
		static function () use ( $type, $cipher ): void {
			$capture = chatFixture( $type );
			$result  = service( $cipher )->generateChat( array( 'messages' => array(
				array( 'role' => 'user', 'content' => 'a' ),
				array( 'role' => 'user', 'content' => 'b' ),
			) ) );
			assertTrue( ! is_wp_error( $result ), 'merge request should succeed' );
			assertSameValue( array( array( 'role' => 'user', 'content' => "a\n\nb" ) ), sentMessages( $capture->payload ), $type . ' merged messages' );
		}
	);
}

$run(
	'ollama: num_ctx is derived from the settings, rounded and bounded',
	static function (): void {
		$defaults = WPIA\Admin\AdminSettings::defaults();
		$size     = static fn( array $overrides, int $max_tokens = 1024 ): int => WPIA\Service\Ia\Fournisseur\OllamaContextSize::calculer( array_merge( $defaults, $overrides ), $max_tokens );

		assertSameValue( 16384, $size( array() ), 'default settings' );
		assertSameValue( 12288, $size( array( 'history_enabled' => 0 ) ), 'history disabled' );
		assertSameValue( 131072, $size( array( 'context_token_budget' => 100000, 'history_token_budget' => 20000 ), 128000 ), 'upper bound' );
		assertSameValue( 0, $size( array() ) % WPIA\Service\Ia\Fournisseur\OllamaContextSize::PALIER, 'rounded to the step' );
		assertSameValue( $size( array() ), $size( array( 'context_token_budget' => 6100 ) ), 'a small change keeps the same value' );
	}
);

$run(
	'ollama: wpia_ollama_num_ctx filter is validated and bounded',
	static function (): void {
		$defaults = WPIA\Admin\AdminSettings::defaults();
		// Les clés numériques deviennent des entiers : la chaîne numérique est testée à part.
		$cases    = array( 20000 => 20000, 100 => 2048, 999999 => 131072, 'abc' => 16384, ' 4096x' => 16384 );
		$recu     = null;
		try {
			foreach ( $cases as $filtre => $attendu ) {
				$GLOBALS['wpia_filters']['wpia_ollama_num_ctx'] = static function ( $valeur, $reglages ) use ( $filtre, &$recu ) {
					$recu = array( $valeur, $reglages['context_token_budget'] );
					return $filtre;
				};
				assertSameValue( $attendu, WPIA\Service\Ia\Fournisseur\OllamaContextSize::calculer( $defaults, 1024 ), 'filter ' . var_export( $filtre, true ) );
				assertSameValue( array( 16384, 6000 ), $recu, 'filter receives the computed value and the settings' );
			}
			$GLOBALS['wpia_filters']['wpia_ollama_num_ctx'] = static fn() => '32768';
			assertSameValue( 32768, WPIA\Service\Ia\Fournisseur\OllamaContextSize::calculer( $defaults, 1024 ), 'numeric string filter' );
			$GLOBALS['wpia_filters']['wpia_ollama_num_ctx'] = static fn() => null;
			assertSameValue( 16384, WPIA\Service\Ia\Fournisseur\OllamaContextSize::calculer( $defaults, 1024 ), 'filter returning null' );
		} finally {
			unset( $GLOBALS['wpia_filters']['wpia_ollama_num_ctx'] );
		}
	}
);

$run(
	'ollama: a prompt that may exceed num_ctx is logged without content',
	static function () use ( $cipher ): void {
		$capture = chatFixture( 'ollama' );
		$GLOBALS['wpdb']->logs = array();
		assertTrue( ! is_wp_error( service( $cipher )->generate( 'Bonjour' ) ), 'small prompt should succeed' );
		assertSameValue( array(), array_values( array_filter( $GLOBALS['wpdb']->logs, static fn( array $log ): bool => 'ollama' === $log['categorie'] ) ), 'no warning for a small prompt' );

		$GLOBALS['wpdb']->rows['chatbot'][1]['system_prompt'] = str_repeat( 'secret ', 1200 );
		$GLOBALS['wpia_filters']['wpia_ollama_num_ctx']        = static fn() => 2048;
		try {
			assertTrue( ! is_wp_error( service( $cipher )->generate( 'Bonjour' ) ), 'long prompt is still sent' );
		} finally {
			unset( $GLOBALS['wpia_filters']['wpia_ollama_num_ctx'] );
		}
		assertSameValue( 2048, $capture->payload['options']['num_ctx'], 'filtered num_ctx is sent' );
		$warnings = array_values( array_filter( $GLOBALS['wpdb']->logs, static fn( array $log ): bool => 'ollama' === $log['categorie'] ) );
		assertSameValue( 1, count( $warnings ), 'one overflow warning' );
		assertSameValue( 'warning', $warnings[0]['niveau'], 'warning level' );
		assertTrue( str_contains( $warnings[0]['message'], 'num_ctx (2048)' ) && ! str_contains( $warnings[0]['message'], 'secret' ), 'warning holds numbers only' );
	}
);

$run(
	'openai: reasoning_effort is sent only to reasoning models',
	static function () use ( $cipher ): void {
		$cases = array(
			'gpt-4o-mini'       => null,
			'gpt-4.1'           => null,
			'gpt-6.2-sol'       => 'low',
			'GPT-5'             => 'low',
			'o4-mini'           => 'low',
			'o3'                => 'low',
			'gpt-5-chat-latest' => null,
			'omni-test'         => null,
		);
		foreach ( $cases as $model => $effort ) {
			$capture = chatFixture( 'openai' );
			$GLOBALS['wpdb']->rows['chatbot'][1]['modele'] = $model;
			assertTrue( ! is_wp_error( service( $cipher )->generate( 'Bonjour' ) ), $model . ' generate should succeed' );
			assertSameValue( $model, $capture->payload['model'], $model . ' configured model' );
			assertSameValue( $effort, $capture->payload['reasoning_effort'] ?? null, $model . ' reasoning_effort' );
			assertTrue( ! array_key_exists( 'temperature', $capture->payload ), $model . ' must not send temperature' );
			assertTrue( ! array_key_exists( 'max_tokens', $capture->payload ), $model . ' must not send max_tokens' );
		}
	}
);

$run(
	'catalog: Anthropic defaults to claude-haiku-5-5',
	static function (): void {
		assertSameValue( 'claude-haiku-5-5', WPIA\Service\Ia\AIProviderCatalog::all()['anthropic']['model'], 'anthropic default model' );
	}
);
