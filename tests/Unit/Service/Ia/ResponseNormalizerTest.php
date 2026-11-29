<?php
/**
 * ResponseNormalizer : morceaux de contenu, raison d'arrêt, refus et erreurs HTTP (issues 012 et 015).
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

use WPIA\Service\Usage\UsageLimiter;

$run(
	'normalizer: chat completions content parts keep only text, thinking is dropped',
	static function (): void {
		$normalizer = new WPIA\Service\Ia\ResponseNormalizer();
		$normalize  = static fn( array $content ) => $normalizer->normalize(
			'mistral',
			response( 200, json_encode( array( 'choices' => array( array( 'message' => array( 'content' => $content ) ) ) ) ) ),
			'm'
		);

		$thinking = array( 'type' => 'thinking', 'thinking' => array( array( 'type' => 'text', 'text' => 'je réfléchis' ) ) );
		$result   = $normalize( array( $thinking, array( 'type' => 'text', 'text' => 'Bonjour' ) ) );
		assertSameValue( 'Bonjour', $result['content'], 'thinking + text gives the text only' );

		$result = $normalize( array( $thinking ) );
		assertSameValue( 'wpia_empty_response', $result->get_error_code(), 'thinking only is an empty response' );

		$result = $normalize( array( array( 'type' => 'thinking', 'text' => 'secret' ), array( 'type' => 'text', 'text' => 'ok' ) ) );
		assertSameValue( 'ok', $result['content'], 'a non-text part with a text key is never shown' );

		$result = $normalize( array( array( 'text' => 'Bon' ), array( 'text' => 'jour' ) ) );
		assertSameValue( 'Bonjour', $result['content'], 'parts without type are still accepted' );

		$result = $normalize( array( 'Bonjour' ) );
		assertSameValue( 'wpia_invalid_response', $result->get_error_code(), 'a non-array part is invalid' );

		$result = $normalize( array( array( 'type' => 'text', 'text' => 123 ) ) );
		assertSameValue( 'wpia_invalid_response', $result->get_error_code(), 'a text part without string text is invalid' );

		$result = $normalize( array() );
		assertSameValue( 'wpia_empty_response', $result->get_error_code(), 'an empty part list is an empty response' );
	}
);

/**
 * Lance generate() avec une réponse donnée et un limiteur observable.
 *
 * @return array{0:array|WP_Error,1:InMemoryUsageStore,2:array<int, array<string, string>>}
 */
function providerOutcome( string $type, array $response ): array {
	chatFixture( $type );
	$GLOBALS['wpdb']->logs         = array();
	$GLOBALS['wpia_http_callback'] = static fn( string $url, array $args ): array => $response;
	$store  = new InMemoryUsageStore();
	$result = service( new TestCipher(), new UsageLimiter( $store, new TestClock( '2026-01-01 12:00:00' ) ) )
		->generate( 'private prompt', array( 'visiteur' => 'u:1' ) );

	return array( $result, $store, $GLOBALS['wpdb']->logs );
}

function siteTokens( InMemoryUsageStore $store ): int {
	return $store->tokens( WPIA\Service\Usage\UsageKey::site( '2026-01-01' ) );
}

function apiLogs( array $logs ): string {
	return implode( "\n", array_map( static fn( array $log ): string => $log['niveau'] . ' ' . $log['message'], array_filter( $logs, static fn( array $log ): bool => 'api' === $log['categorie'] ) ) );
}

$run(
	'stop reason: Anthropic max_tokens keeps the text, flags it and logs info',
	static function (): void {
		list( $result, $store, $logs ) = providerOutcome( 'anthropic', response( 200, json_encode( array(
			'content'     => array( array( 'type' => 'text', 'text' => 'Bonjour' ) ),
			'stop_reason' => 'max_tokens',
			'usage'       => array( 'input_tokens' => 5, 'output_tokens' => 3 ),
		) ) ) );
		assertTrue( ! is_wp_error( $result ), 'truncated response is served' );
		assertSameValue( 'Bonjour', $result['content'], 'partial text kept' );
		assertSameValue( true, $result['tronquee'], 'truncation flag' );
		assertSameValue( 'max_tokens', $result['raison_arret'], 'stop reason' );
		assertSameValue( 'info Response truncated (anthropic, max_tokens).', apiLogs( $logs ), 'one info line' );
		assertSameValue( 8, siteTokens( $store ), 'real usage confirmed' );
	}
);

$run(
	'stop reason: complete responses carry no truncation flag',
	static function (): void {
		foreach ( array(
			'openai'    => array( 'choices' => array( array( 'message' => array( 'content' => 'ok' ), 'finish_reason' => 'stop' ) ) ),
			'anthropic' => array( 'content' => array( array( 'type' => 'text', 'text' => 'ok' ) ), 'stop_reason' => 'end_turn' ),
			'ollama'    => array( 'message' => array( 'content' => 'ok' ), 'done_reason' => 'stop' ),
		) as $type => $body ) {
			list( $result, , $logs ) = providerOutcome( $type, response( 200, json_encode( $body ) ) );
			assertTrue( ! is_wp_error( $result ) && ! isset( $result['tronquee'] ), $type . ' complete response' );
			assertSameValue( '', apiLogs( $logs ), $type . ' no api log' );
		}
	}
);

$run(
	'stop reason: OpenAI length, Mistral model_length and Ollama length',
	static function (): void {
		list( $result ) = providerOutcome( 'openai', response( 200, '{"choices":[{"message":{"content":""},"finish_reason":"length"}]}' ) );
		assertSameValue( 'wpia_empty_response', $result->get_error_code(), 'empty truncated text stays an empty response' );

		list( $result ) = providerOutcome( 'mistral', response( 200, '{"choices":[{"message":{"content":"Bon"},"finish_reason":"model_length"}]}' ) );
		assertSameValue( 'model_length', $result['raison_arret'], 'mistral model_length is a truncation' );

		list( $result, , $logs ) = providerOutcome( 'ollama', response( 200, '{"message":{"content":"Bon"},"done_reason":"length"}' ) );
		assertSameValue( true, $result['tronquee'], 'ollama length is a truncation' );
		assertSameValue( 'info Response truncated (ollama, length).', apiLogs( $logs ), 'ollama info line' );
	}
);

$run(
	'stop reason: refusals are wpia_refusal and their tokens stay counted',
	static function (): void {
		list( $result, $store ) = providerOutcome( 'anthropic', response( 200, '{"content":[{"type":"text","text":"Je ne peux"}],"stop_reason":"refusal","usage":{"input_tokens":5,"output_tokens":3}}' ) );
		assertSameValue( 'wpia_refusal', $result->get_error_code(), 'anthropic refusal' );
		assertSameValue( 'Le modèle n’a pas pu répondre à cette question.', $result->get_error_message(), 'refusal message' );
		assertTrue( siteTokens( $store ) > 0, 'refused response is confirmed to the limiter' );

		list( $result ) = providerOutcome( 'anthropic', response( 200, '{"content":[],"stop_reason":"refusal"}' ) );
		assertSameValue( 'wpia_refusal', $result->get_error_code(), 'refusal without content is not an invalid response' );

		list( $result ) = providerOutcome( 'openai', response( 200, '{"choices":[{"message":{"content":"Part"},"finish_reason":"content_filter"}]}' ) );
		assertSameValue( 'wpia_refusal', $result->get_error_code(), 'openai content_filter' );

		list( $result ) = providerOutcome( 'custom', response( 200, '{"choices":[{"message":{"content":null},"finish_reason":"content_filter"}]}' ) );
		assertSameValue( 'wpia_refusal', $result->get_error_code(), 'custom content_filter' );

		list( $result ) = providerOutcome( 'mistral', response( 200, '{"choices":[{"message":{"content":"x"},"finish_reason":"error"}]}' ) );
		assertSameValue( 'wpia_provider_error', $result->get_error_code(), 'mistral finish_reason error' );
	}
);

$run(
	'http errors: 429 with retry-after, 503 and 529 release the reservation',
	static function (): void {
		list( $result, $store ) = providerOutcome( 'openai', response( 429, '{"error":{"message":"Rate limit","type":"requests","code":"rate_limit_exceeded"}}', array( 'Retry-After' => '12', 'X-Request-Id' => 'req_abc123' ) ) );
		assertSameValue( 'wpia_rate_limited', $result->get_error_code(), '429 code' );
		assertSameValue( 'Le service est très sollicité, réessayez dans un instant.', $result->get_error_message(), '429 message' );
		assertSameValue( 12, $result->get_error_data()['retry_after'], 'retry_after in seconds' );
		assertSameValue( 0, siteTokens( $store ), 'reservation cancelled' );

		list( $result ) = providerOutcome( 'openai', response( 429, '{}', array( 'retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT' ) ) );
		assertTrue( ! isset( $result->get_error_data()['retry_after'] ), 'an HTTP date is ignored' );

		list( $result ) = providerOutcome( 'openai', response( 429, '{}', array( 'retry-after' => '99999' ) ) );
		assertSameValue( 3600, $result->get_error_data()['retry_after'], 'retry_after is capped' );

		list( $result ) = providerOutcome( 'mistral', response( 503, '' ) );
		assertSameValue( 'wpia_provider_unavailable', $result->get_error_code(), '503 code' );

		list( $result, $store ) = providerOutcome( 'anthropic', response( 529, '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}' ) );
		assertSameValue( 'wpia_provider_unavailable', $result->get_error_code(), '529 code' );
		assertSameValue( 'overloaded_error', $result->get_error_data()['provider_code'], 'anthropic error.type' );
		assertSameValue( 0, siteTokens( $store ), '529 reservation cancelled' );
	}
);

$run(
	'http errors: the log has the machine code and request id, never the message or key',
	static function (): void {
		list( $result, , $logs ) = providerOutcome( 'openai', response(
			401,
			'{"error":{"message":"Incorrect API key provided: sk-abc123secret","type":"invalid_request_error","code":"invalid_api_key"}}',
			array( 'x-request-id' => 'req_0123456789abcdef' )
		) );
		assertSameValue( 'wpia_authentication_error', $result->get_error_code(), '401 code' );
		$log = apiLogs( $logs );
		assertSameValue( 'error AI generation failed (openai, wpia_authentication_error, HTTP 401, invalid_api_key, req_0123456789abcdef).', $log, 'enriched log line' );
		assertTrue( ! str_contains( $log, 'sk-abc' ), 'log never contains the key fragment' );
		assertTrue( ! str_contains( $log, 'Incorrect' ), 'log never contains the provider message' );

		list( , , $logs ) = providerOutcome( 'mistral', response( 400, '{"object":"error","message":"Model foo not found","type":"invalid_request_error","code":"unknown_model"}' ) );
		assertTrue( str_contains( apiLogs( $logs ), 'HTTP 400, unknown_model' ), 'mistral top-level code' );

		list( $result, , $logs ) = providerOutcome( 'anthropic', response( 400, '{"type":"error","error":{"type":"invalid_request_error","message":"max_tokens: bad"}}', array( 'request-id' => 'req_018abc' ) ) );
		assertSameValue( 'wpia_provider_error', $result->get_error_code(), '400 code' );
		assertTrue( str_contains( apiLogs( $logs ), '(anthropic, wpia_provider_error, HTTP 400, invalid_request_error, req_018abc)' ), 'anthropic code and request-id' );

		list( $result ) = providerOutcome( 'openai', response( 500, '{"code":1500}', array( 'x-request-id' => 'bad id; <script>' ) ) );
		assertSameValue( '1500', $result->get_error_data()['provider_code'], 'integer code kept as a string' );
		assertTrue( ! isset( $result->get_error_data()['request_id'] ), 'a malformed request id is ignored' );

		list( $result, , $logs ) = providerOutcome( 'ollama', response( 404, '{"error":"model \"x\" not found, try pulling it first"}' ) );
		assertTrue( ! isset( $result->get_error_data()['provider_code'] ), 'ollama free-text error yields no code' );
		assertSameValue( 'error AI generation failed (ollama, wpia_provider_error, HTTP 404).', apiLogs( $logs ), 'ollama log line' );
	}
);

$run(
	'http errors: a quota refusal is not logged as a provider HTTP 429',
	static function (): void {
		limitSettings( array( 'max_messages_user' => 0 ) );
		activeOpenAi();
		$GLOBALS['wpdb']->logs = array();
		$result = service( new TestCipher(), new UsageLimiter( new InMemoryUsageStore(), new TestClock( '2026-01-01 12:00:00' ) ) )
			->generate( 'Bonjour', array( 'visiteur' => 'u:1' ) );
		assertSameValue( 'wpia_limit_reached', $result->get_error_code(), 'quota refusal' );
		$log = apiLogs( $GLOBALS['wpdb']->logs );
		assertTrue( str_contains( $log, '(limits, wpia_limit_reached)' ), 'quota log line: ' . $log );
		assertTrue( ! str_contains( $log, 'HTTP' ), 'no HTTP status for a quota refusal' );
	}
);
