<?php
/**
 * Fonctions d'aide partagées par plusieurs fichiers de tests. Une aide qui ne sert
 * qu'à un fichier reste dans ce fichier.
 */

declare(strict_types=1);

use WPIA\Service\Usage\UsageLimiter;

function limitSettings( array $overrides = array() ): void {
	$GLOBALS['wpia_options']['wpia_admin_settings'] = array_merge(
		array(
			'max_tokens_request'      => 100,
			'api_timeout'             => 17,
			'daily_token_limit'       => 1000,
			'max_messages_user'       => 3,
			'max_tokens_conversation' => 600,
			'token_alert_threshold'   => 80,
		),
		$overrides
	);
}

function activeOpenAi(): void {
	$GLOBALS['wpdb']->rows = serviceRows( 'openai' );
	$GLOBALS['wpdb']->rows['chatbot'][1]['max_tokens'] = 100;
	$GLOBALS['wpia_options']['wpia_active_configuration'] = array(
		'provider_type' => 'openai',
		'provider_id'   => 1,
		'account_id'    => 1,
		'chatbot_id'    => 1,
	);
}

function serviceRows( string $provider, string $api_key = 'wpia:v1:encrypted-test-key' ): array {
	$urls = array(
		'openai'    => 'https://api.openai.com/v1',
		'mistral'   => 'https://api.mistral.ai/v1',
		'anthropic' => 'https://api.anthropic.com/v1',
		'ollama'    => 'http://localhost:11434',
		'custom'    => 'https://custom.example/v1',
	);

	return array(
		'fournisseur_ia' => array(
			1 => array( 'id' => 1, 'designation' => $provider, 'url_api' => $urls[ $provider ], 'actif' => 1 ),
		),
		'compte_api' => array(
			1 => array( 'id' => 1, 'fournisseur_id' => 1, 'api_key' => $api_key, 'actif' => 1 ),
		),
		'chatbot' => array(
			1 => array(
				'id'            => 1,
				'compte_api_id' => 1,
				'modele'        => 'test-model',
				'system_prompt' => 'Réponds brièvement.',
				'max_tokens'    => 80,
				'temperature'   => '0.4',
				'actif'         => 1,
			),
		),
	);
}

function response( int $status, string $body, array $headers = array() ): array {
	return array(
		'headers'  => array_change_key_case( $headers, CASE_LOWER ),
		'response' => array( 'code' => $status ),
		'body'     => $body,
	);
}

/** Assembleur réel, sans document ni accès base. */
function emptyAssembler(): WPIA\Service\Prompt\PromptAssembler {
	$keywords = new WPIA\Service\Document\KeywordNormalizer( 'test-key' );
	$context  = new WPIA\Service\Document\ContextBuilder( new ContextSections( new wpdb() ), new ContextCipher(), $keywords );

	return new WPIA\Service\Prompt\PromptAssembler( new WPIA\Service\Prompt\PromptBuilder(), $context, new ReadyDocuments( new wpdb() ) );
}

function service( TestCipher $cipher, ?UsageLimiter $limiter = null, ?WPIA\Service\Prompt\PromptAssembler $assembler = null ): WPIA\Service\Ia\AiGenerationService {
	return new WPIA\Service\Ia\AiGenerationService(
		$GLOBALS['wpdb'],
		$cipher,
		null,
		$limiter ?? new UsageLimiter( new InMemoryUsageStore(), new TestClock( '2026-01-01 12:00:00' ) ),
		null,
		$assembler ?? new PlainAssembler()
	);
}

/**
 * Ligne wpia_chatbot de référence pour les tests de cadrage.
 *
 * @return array<string, string>
 */
function chatbotCadre( array $overrides = array() ): array {
	return array_merge(
		array(
			'sujet'               => 'le parcours de Yohanan, développeur PHP',
			'ton'                 => 'neutre',
			'langue'              => 'visiteur',
			'message_accueil'     => 'Bonjour !',
			'message_hors_sujet'  => 'Je ne parle que du parcours de Yohanan.',
			'questions_suggerees' => '["Quelles sont ses compétences ?"]',
			'system_prompt'       => 'Mets en avant les projets WordPress.',
			'marqueur_temoin'     => 'wpia-0123456789abcdef',
		),
		$overrides
	);
}

/**
 * Prépare un fournisseur actif et capture le corps JSON de la requête HTTP.
 *
 * @return object{calls:int,payload:array<string,mixed>,body:string}
 */
function chatFixture( string $type, array $settings = array() ): object {
	limitSettings( array_merge( array( 'daily_token_limit' => 100000, 'max_tokens_conversation' => 100000, 'max_messages_user' => 100 ), $settings ) );
	$GLOBALS['wpdb']->rows = serviceRows( $type );
	$GLOBALS['wpia_options']['wpia_active_configuration'] = array(
		'provider_type' => $type,
		'provider_id'   => 1,
		'account_id'    => 1,
		'chatbot_id'    => 1,
	);
	$capture = new class() {
		public int $calls = 0;
		public array $payload = array();
		public string $body = '';
	};
	$GLOBALS['wpia_http_callback'] = static function ( string $url, array $args ) use ( $capture, $type ): array {
		++$capture->calls;
		$capture->body    = $args['body'];
		$capture->payload = json_decode( $args['body'], true );
		$text = array( 'type' => 'text', 'text' => 'ok' );
		$body = 'anthropic' === $type
			? array( 'content' => array( $text ), 'usage' => array( 'input_tokens' => 5, 'output_tokens' => 3 ) )
			: ( 'ollama' === $type
				? array( 'message' => array( 'content' => 'ok' ), 'prompt_eval_count' => 5, 'eval_count' => 3 )
				: array( 'choices' => array( array( 'message' => array( 'content' => 'ok' ) ) ), 'usage' => array( 'prompt_tokens' => 5, 'completion_tokens' => 3 ) ) );

		return response( 200, json_encode( $body ) );
	};

	return $capture;
}

/** Messages de la conversation, sans le message system, pour n'importe quel fournisseur. */
function sentMessages( array $payload ): array {
	return array_values( array_filter( $payload['messages'], static fn( array $message ): bool => 'system' !== $message['role'] ) );
}

function alternating( int $count ): array {
	$messages = array();
	for ( $i = 1; $i <= $count; ++$i ) {
		$messages[] = array( 'role' => 1 === $i % 2 ? 'user' : 'assistant', 'content' => 'm' . $i );
	}

	return $messages;
}

/**
 * @param array<int, array{0:int,1:string,2:string,3:string,4:string}> $defs document_id, désignation, rôle, titre, contenu
 */
function contextFixture( array $defs, int $padding = 0 ): array {
	$keywords = new WPIA\Service\Document\KeywordNormalizer( 'test-key' );
	$cipher   = new ContextCipher();
	$sections = new ContextSections( new wpdb() );
	foreach ( $defs as $i => $def ) {
		$sections->rows[] = array(
			'id'          => $i + 1,
			'document_id' => $def[0],
			'designation' => $def[1],
			'role'        => $def[2],
			'titre'       => $def[3],
			'contenu'     => 'wpia:v1:' . base64_encode( $def[4] ),
			'tokens'      => WPIA\Service\Document\MarkdownSectionizer::tokens( $def[4] ) + $padding,
			'mots_cles'   => $keywords->serialiser( $def[3] . "\n" . $def[4] ),
		);
	}

	return array( new WPIA\Service\Document\ContextBuilder( $sections, $cipher, $keywords ), $sections, $cipher );
}

function assemblerFor( array $defs, array $docs = array() ): WPIA\Service\Prompt\PromptAssembler {
	[ $builder ] = contextFixture( $defs );
	$ready       = new ReadyDocuments( new wpdb() );
	$ready->rows = $docs;

	return new WPIA\Service\Prompt\PromptAssembler( new WPIA\Service\Prompt\PromptBuilder(), $builder, $ready );
}
