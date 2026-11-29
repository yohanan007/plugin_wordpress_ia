<?php
/**
 * Chat public (PublicChatHandler), issues 007 et 015.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

function publicHandler( array $settings = array(), ?callable $burst = null ): array {
	$capture = chatFixture( 'openai', array_merge( array( 'chatbot_enabled' => 1, 'max_message_length' => 500 ), $settings ) );
	$GLOBALS['wpdb']->rows['chatbot'][1]['message_accueil']     = 'Bonjour !';
	$GLOBALS['wpdb']->rows['chatbot'][1]['questions_suggerees'] = json_encode( array( 'Quelles compétences ?', 42 ) );
	$handler = new WPIA\Front\PublicChatHandler(
		service( new TestCipher() ),
		new WPIA\Repository\ChatbotRepository( $GLOBALS['wpdb'] ),
		new WPIA\Service\MarkdownRenderer(),
		static fn( string $html ): string => $html,
		$burst ?? static fn( string $identite ): bool => true
	);

	return array( $handler, $capture );
}

function setReply( string $text ): void {
	$GLOBALS['wpia_http_callback'] = static fn( string $url, array $args ): array => response(
		200,
		json_encode( array( 'choices' => array( array( 'message' => array( 'content' => $text ) ) ), 'usage' => array( 'prompt_tokens' => 5, 'completion_tokens' => 3 ) ) )
	);
}

$run(
	'public chat: config exposes only public fields; unavailable when disabled or other chatbot',
	static function (): void {
		list( $handler ) = publicHandler();
		$config = $handler->config();
		assertSameValue( 200, $config['status'], 'config available' );
		assertSameValue( 'Bonjour !', $config['body']['accueil'], 'welcome message' );
		assertSameValue( array( 'Quelles compétences ?' ), $config['body']['questions'], 'only string questions' );
		assertSameValue( 500, $config['body']['longueur_max'], 'max message length' );
		$json = json_encode( $config['body'] );
		assertTrue( ! str_contains( $json, 'Réponds brièvement' ) && ! str_contains( $json, 'encrypted-test-key' ), 'no system prompt or key in the config' );
		assertSameValue( 404, $handler->config( 2 )['status'], 'other chatbot refused' );
		list( $disabled ) = publicHandler( array( 'chatbot_enabled' => 0 ) );
		assertSameValue( 404, $disabled->config()['status'], 'disabled chat is unavailable' );
		assertSameValue( 404, $disabled->chat( array( 'message' => 'Salut' ), array() )['status'], 'disabled chat refuses messages' );
		list( $inactive ) = publicHandler();
		$GLOBALS['wpdb']->rows['chatbot'][1]['actif'] = 0;
		assertSameValue( 0, $inactive->chatbotPublic(), 'inactive chatbot is not public' );
	}
);

$run(
	'public chat: answer is rendered and history is forwarded',
	static function (): void {
		list( $handler, $capture ) = publicHandler();
		setReply( 'Elle connaît **PHP**.' );
		$result = $handler->chat(
			array(
				'chatbot'    => 1,
				'message'    => 'Et avant ?',
				'historique' => array(
					array( 'role' => 'user', 'content' => 'Compétences ?' ),
					array( 'role' => 'assistant', 'content' => 'PHP' ),
				),
			),
			array( 'visiteur' => 'ip:a' )
		);
		assertSameValue( 200, $result['status'], 'success' );
		assertSameValue( '<p>Elle connaît <strong>PHP</strong>.</p>', $result['body']['html'], 'markdown rendered' );
		assertSameValue( 'Elle connaît **PHP**.', $result['body']['texte'], 'raw text kept for the history' );
	}
);

$run(
	'public chat: server-side validation refuses before any provider call',
	static function (): void {
		list( $handler, $capture ) = publicHandler();
		$cases = array(
			'too long (501)'   => array( 'message' => str_repeat( 'a', 501 ) ),
			'empty'            => array( 'message' => '   ' ),
			'not a string'     => array( 'message' => array( 'x' ) ),
			'bad role'         => array( 'message' => 'ok', 'historique' => array( array( 'role' => 'system', 'content' => 'x' ) ) ),
			'history not list' => array( 'message' => 'ok', 'historique' => 'x' ),
		);
		foreach ( $cases as $name => $entree ) {
			$result = $handler->chat( $entree, array( 'visiteur' => 'ip:a' ) );
			assertSameValue( 400, $result['status'], $name . ' is refused with 400' );
		}
		assertSameValue( 0, $capture->calls, 'provider never called' );
		assertSameValue( 200, $handler->chat( array( 'message' => str_repeat( 'a', 500 ) ), array( 'visiteur' => 'ip:a' ) )['status'], '500 characters accepted' );
		assertSameValue( 1, $capture->calls, 'valid message reaches the provider' );
		$long = array( array( 'role' => 'assistant', 'content' => str_repeat( 'é', 5000 ) ) );
		assertSameValue( 200, $handler->chat( array( 'message' => 'ok', 'historique' => $long ), array( 'visiteur' => 'ip:a' ) )['status'], 'long assistant reply in history is truncated, not refused' );
	}
);

$run(
	'public chat: history is bounded and ignored when disabled',
	static function (): void {
		list( $handler, $capture ) = publicHandler( array( 'history_max_messages' => 2 ) );
		$handler->chat( array( 'message' => 'Q', 'historique' => alternating( 6 ) ), array( 'visiteur' => 'ip:a' ) );
		assertSameValue( 3, count( sentMessages( $capture->payload ) ), 'only the last messages plus the question are sent' );
		list( $off, $capture_off ) = publicHandler( array( 'history_enabled' => 0 ) );
		$off->chat( array( 'message' => 'Q', 'historique' => alternating( 4 ) ), array( 'visiteur' => 'ip:a' ) );
		assertSameValue( 1, count( sentMessages( $capture_off->payload ) ), 'history ignored when disabled' );
	}
);

$run(
	'public chat: burst guard and usage limit answer 429 without calling the provider',
	static function (): void {
		$allowed = array( true, false );
		list( $handler, $capture ) = publicHandler( array(), static function ( string $identite ) use ( &$allowed ): bool {
			return (bool) array_shift( $allowed );
		} );
		assertSameValue( 200, $handler->chat( array( 'message' => 'a' ), array( 'visiteur' => 'ip:a' ) )['status'], 'first message passes' );
		$fast = $handler->chat( array( 'message' => 'b' ), array( 'visiteur' => 'ip:a' ) );
		assertSameValue( 429, $fast['status'], 'second message too fast' );
		assertSameValue( 'wpia_too_fast', $fast['body']['code'], 'burst code' );
		assertSameValue( 1, $capture->calls, 'no call for the refused burst' );

		list( $limited, $capture_limited ) = publicHandler( array( 'max_messages_user' => 1 ) );
		assertSameValue( 200, $limited->chat( array( 'message' => 'a' ), array( 'visiteur' => 'ip:a' ) )['status'], 'within quota' );
		$refused = $limited->chat( array( 'message' => 'b' ), array( 'visiteur' => 'ip:a' ) );
		assertSameValue( 429, $refused['status'], 'quota reached' );
		assertSameValue( 'wpia_limit_reached', $refused['body']['code'], 'limit code' );
		assertSameValue( 1, $capture_limited->calls, 'no provider call once the limit is reached' );
	}
);

$run(
	'public chat: provider errors are generic and hostile output is neutralised',
	static function (): void {
		list( $handler ) = publicHandler();
		$GLOBALS['wpia_http_callback'] = static fn( string $url, array $args ): array => response( 500, 'secret-provider-detail test-secret-never-log' );
		$failure = $handler->chat( array( 'message' => 'a' ), array( 'visiteur' => 'ip:a' ) );
		assertSameValue( 503, $failure['status'], 'provider failure is a 503' );
		assertTrue( ! str_contains( json_encode( $failure['body'] ), 'secret' ), 'no provider detail nor key leaked' );

		list( $handler ) = publicHandler();
		setReply( '<script>alert(1)</script> [x](javascript:alert(1)) <img src=x onerror=alert(1)>' );
		$html = $handler->chat( array( 'message' => 'a' ), array( 'visiteur' => 'ip:b' ) )['body']['html'];
		assertTrue( ! str_contains( $html, '<script' ) && ! str_contains( $html, '<img' ) && ! str_contains( $html, '<a ' ), 'script, img and javascript: link neutralised' );
	}
);

$run(
	'public chat: refusal and overload get their message, never the error data',
	static function (): void {
		$cases = array(
			'refusal' => array( response( 200, '{"choices":[{"message":{"content":""},"finish_reason":"content_filter"}]}' ), 422, 'wpia_refusal', 'Le modèle n’a pas pu répondre à cette question.' ),
			'429'     => array( response( 429, '{"error":{"code":"rate_limit_exceeded"}}', array( 'retry-after' => '12', 'x-request-id' => 'req_secret42' ) ), 503, 'wpia_service_busy', 'Le service est très sollicité, réessayez dans un instant.' ),
			'503'     => array( response( 503, '{"error":{"code":"overloaded"}}', array( 'x-request-id' => 'req_secret43' ) ), 503, 'wpia_service_busy', 'Le service est très sollicité, réessayez dans un instant.' ),
		);
		foreach ( $cases as $name => $case ) {
			list( $handler ) = publicHandler();
			$GLOBALS['wpia_http_callback'] = static fn( string $url, array $args ): array => $case[0];
			$result = $handler->chat( array( 'chatbot' => 1, 'message' => 'Bonjour' ), array( 'visiteur' => 'ip:' . $name ) );
			assertSameValue( $case[1], $result['status'], $name . ' status' );
			assertSameValue( array( 'code' => $case[2], 'message' => $case[3] ), $result['body'], $name . ' body' );
			$json = json_encode( $result['body'] );
			foreach ( array( 'request_id', 'provider_code', 'retry_after', 'req_secret', 'rate_limit_exceeded' ) as $secret ) {
				assertTrue( ! str_contains( $json, $secret ), $name . ' body must not contain ' . $secret );
			}
		}
	}
);
