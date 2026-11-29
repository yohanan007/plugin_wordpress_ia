<?php
/**
 * Génération multi-tours : historique envoyé, budget et refus (issue 008 lot A).
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'history: only the last 6 history messages are sent, the first being a user message',
	static function () use ( $cipher ): void {
		$capture  = chatFixture( 'openai', array( 'history_max_messages' => 6 ) );
		$messages = array_merge( alternating( 10 ), array( array( 'role' => 'user', 'content' => 'question' ) ) );
		assertTrue( ! is_wp_error( service( $cipher )->generateChat( array( 'messages' => $messages ) ) ), 'chat should succeed' );
		$sent = sentMessages( $capture->payload );
		assertSameValue( 7, count( $sent ), '6 history messages plus the question' );
		assertSameValue( 'm5', $sent[0]['content'], 'oldest kept message' );
		assertSameValue( 'user', $sent[0]['role'], 'first kept message is a user message' );
		assertSameValue( 'question', $sent[6]['content'], 'question is last' );
		assertSameValue( 'system', $capture->payload['messages'][0]['role'], 'system message first' );
	}
);

$run(
	'history: an odd maximum drops one more message to start with a user message',
	static function () use ( $cipher ): void {
		$capture  = chatFixture( 'openai', array( 'history_max_messages' => 5 ) );
		$messages = array_merge( alternating( 10 ), array( array( 'role' => 'user', 'content' => 'question' ) ) );
		service( $cipher )->generateChat( array( 'messages' => $messages ) );
		$sent = sentMessages( $capture->payload );
		assertSameValue( 5, count( $sent ), '4 history messages plus the question' );
		assertSameValue( 'm7', $sent[0]['content'], 'first kept message' );
	}
);

$run(
	'history: the token budget removes the oldest messages two by two, never the question',
	static function () use ( $cipher ): void {
		$capture = chatFixture( 'openai', array( 'history_max_messages' => 20, 'history_token_budget' => 250 ) );
		$long    = str_repeat( 'x', 400 );
		$history = alternating( 10 );
		foreach ( $history as $i => $message ) {
			$history[ $i ]['content'] = $message['content'] . $long;
		}
		$messages = array_merge( $history, array( array( 'role' => 'user', 'content' => $long . 'question' ) ) );
		assertTrue( ! is_wp_error( service( $cipher )->generateChat( array( 'messages' => $messages ) ) ), 'chat should succeed' );
		$sent = sentMessages( $capture->payload );
		assertSameValue( 3, count( $sent ), '2 history messages plus the question' );
		assertSameValue( 'user', $sent[0]['role'], 'first kept message is a user message' );
		assertTrue( str_ends_with( $sent[2]['content'], 'question' ), 'question is kept in full' );
	}
);

$run(
	'history disabled: only the question is sent and invalid history is still refused',
	static function () use ( $cipher ): void {
		$capture  = chatFixture( 'openai', array( 'history_enabled' => 0 ) );
		$messages = array_merge( alternating( 10 ), array( array( 'role' => 'user', 'content' => 'question' ) ) );
		assertTrue( ! is_wp_error( service( $cipher )->generateChat( array( 'messages' => $messages ) ) ), 'chat should succeed' );
		assertSameValue( array( array( 'role' => 'user', 'content' => 'question' ) ), sentMessages( $capture->payload ), 'only the question' );

		$bad = array( array( 'role' => 'system', 'content' => 'x' ), array( 'role' => 'user', 'content' => 'question' ) );
		$result = service( $cipher )->generateChat( array( 'messages' => $bad ) );
		assertSameValue( 'wpia_invalid_request', $result->get_error_code(), 'invalid history refused even when disabled' );
	}
);

$run(
	'limiter reservation covers the kept history only',
	static function () use ( $cipher ): void {
		$long     = str_repeat( 'x', 400 );
		$history  = alternating( 10 );
		foreach ( $history as $i => $message ) {
			$history[ $i ]['content'] = $long;
		}
		$messages = array_merge( $history, array( array( 'role' => 'user', 'content' => 'q' ) ) );

		// 10 messages d'historique = 1 000 tokens : au-delà du plafond de 400.
		$capture = chatFixture( 'openai', array( 'daily_token_limit' => 400, 'history_max_messages' => 20, 'history_token_budget' => 20000 ) );
		$result  = service( $cipher )->generateChat( array( 'messages' => $messages ) );
		assertSameValue( 'wpia_limit_reached', $result->get_error_code(), 'full history exceeds the daily limit' );
		assertSameValue( 0, $capture->calls, 'refused before the provider call' );

		// Tronqué à 200 tokens : l'estimation tient dans le plafond.
		$capture = chatFixture( 'openai', array( 'daily_token_limit' => 400, 'history_max_messages' => 20, 'history_token_budget' => 250 ) );
		assertTrue( ! is_wp_error( service( $cipher )->generateChat( array( 'messages' => $messages ) ) ), 'truncated history fits' );

		// Historique désactivé : seule la question compte.
		$capture = chatFixture( 'openai', array( 'daily_token_limit' => 400, 'history_enabled' => 0 ) );
		assertTrue( ! is_wp_error( service( $cipher )->generateChat( array( 'messages' => $messages ) ) ), 'disabled history fits' );
	}
);

$run(
	'invalid conversations are refused without provider call',
	static function () use ( $cipher ): void {
		$capture = chatFixture( 'openai' );
		$user    = array( 'role' => 'user', 'content' => 'question' );
		$cases   = array(
			'empty list'         => array(),
			'last is assistant'  => array( $user, array( 'role' => 'assistant', 'content' => 'réponse' ) ),
			'system role'        => array( array( 'role' => 'system', 'content' => 'x' ), $user ),
			'unknown role'       => array( array( 'role' => 'tool', 'content' => 'x' ), $user ),
			'empty content'      => array( array( 'role' => 'assistant', 'content' => '  ' ), $user ),
			'non-string content' => array( array( 'role' => 'assistant', 'content' => array( 'x' ) ), $user ),
			'41 messages'        => array_merge( alternating( 40 ), array( $user ) ),
			'8001 characters'    => array( array( 'role' => 'user', 'content' => str_repeat( 'é', 8001 ) ) ),
		);
		foreach ( $cases as $name => $messages ) {
			$result = service( $cipher )->generateChat( array( 'messages' => $messages ) );
			assertTrue( is_wp_error( $result ), $name . ' should be refused' );
			assertSameValue( 'wpia_invalid_request', $result->get_error_code(), $name . ' error code' );
		}
		assertSameValue( 0, $capture->calls, 'no provider call' );

		$ok = service( $cipher )->generateChat( array( 'messages' => array( array( 'role' => 'user', 'content' => str_repeat( 'é', 8000 ) ) ) ) );
		assertTrue( ! is_wp_error( $ok ), '8000 characters are accepted' );
	}
);

$run(
	'chatbot_id must be the active chatbot, and failures never log the conversation',
	static function () use ( $cipher ): void {
		$capture = chatFixture( 'openai' );
		$request = array( 'messages' => array( array( 'role' => 'user', 'content' => 'secret-question' ) ) );

		assertTrue( ! is_wp_error( service( $cipher )->generateChat( $request + array( 'chatbot_id' => 1 ) ) ), 'active chatbot accepted' );
		assertSameValue( 1, $capture->calls, 'one call for the active chatbot' );

		$result = service( $cipher )->generateChat( $request + array( 'chatbot_id' => 2 ) );
		assertSameValue( 'wpia_configuration_error', $result->get_error_code(), 'other chatbot refused' );

		$GLOBALS['wpdb']->rows['chatbot'][1]['actif'] = 0;
		$result = service( $cipher )->generateChat( $request + array( 'chatbot_id' => 1 ) );
		assertSameValue( 'wpia_configuration_error', $result->get_error_code(), 'inactive chatbot refused' );
		assertSameValue( 1, $capture->calls, 'no call for refused chatbots' );
		assertTrue( ! str_contains( json_encode( $GLOBALS['wpdb']->logs ), 'secret-question' ), 'logs must not contain the conversation' );
	}
);
