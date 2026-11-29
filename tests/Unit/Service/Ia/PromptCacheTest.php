<?php
/**
 * Cache de prompt Anthropic et comptage des tokens en cache (issue 008 lot B).
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

/** Appelle directement le fournisseur Anthropic et renvoie le corps JSON envoyé. */
function anthropicSystem( string $stable, string $variable = '' ): array {
	$capture = array();
	$GLOBALS['wpia_http_callback'] = static function ( string $url, array $args ) use ( &$capture ): array {
		$capture = json_decode( $args['body'], true );
		return response( 200, '{}' );
	};
	( new WPIA\Service\Ia\Fournisseur\AnthropicProvider() )->generate(
		'https://api.anthropic.com/v1',
		'key',
		array(
			'model'       => 'm',
			'systeme'     => array( 'stable' => $stable, 'variable' => $variable ),
			'messages'    => array( array( 'role' => 'user', 'content' => 'q' ) ),
			'temperature' => 0.4,
			'max_tokens'  => 10,
			'timeout'     => 5,
		)
	);

	return $capture;
}

$run(
	'anthropic cache: stable prompt above the threshold becomes a cached block followed by the variable block',
	static function (): void {
		$stable = str_repeat( 'a', 4100 ); // 1 025 tokens estimés.
		$body   = anthropicSystem( $stable, 'variable' );
		assertSameValue(
			array(
				array( 'type' => 'text', 'text' => $stable, 'cache_control' => array( 'type' => 'ephemeral' ) ),
				array( 'type' => 'text', 'text' => 'variable' ),
			),
			$body['system'],
			'system blocks'
		);

		$body = anthropicSystem( $stable );
		assertSameValue( 1, count( $body['system'] ), 'no empty variable block' );
	}
);

$run(
	'anthropic cache: at or below the threshold the system prompt stays a plain string',
	static function (): void {
		$stable = str_repeat( 'a', 4096 ); // 1 024 tokens : pas au-dessus du seuil.
		assertSameValue( $stable . "\n\nvariable", anthropicSystem( $stable, 'variable' )['system'], 'system string' );
		assertSameValue( 'court', anthropicSystem( 'court' )['system'], 'short system string' );
	}
);

$run(
	'anthropic cache: through the service, a long chatbot prompt is cached and a short one is not',
	static function () use ( $cipher ): void {
		$capture = chatFixture( 'anthropic' );
		$GLOBALS['wpdb']->rows['chatbot'][1]['system_prompt'] = str_repeat( 'a', 4100 );
		service( $cipher )->generate( 'Bonjour' );
		assertSameValue( array( 'type' => 'ephemeral' ), $capture->payload['system'][0]['cache_control'], 'cache_control set' );
	}
);

$run(
	'usage: Anthropic input tokens include cache reads and writes',
	static function (): void {
		$normalizer = new WPIA\Service\Ia\ResponseNormalizer();
		$body       = json_encode( array(
			'content' => array( array( 'type' => 'text', 'text' => 'ok' ) ),
			'usage'   => array( 'input_tokens' => 20, 'output_tokens' => 3, 'cache_read_input_tokens' => 3000, 'cache_creation_input_tokens' => 100 ),
		) );
		$result = $normalizer->normalize( 'anthropic', response( 200, $body ), 'm' );
		assertSameValue( 3120, $result['usage']['input_tokens'], 'input includes cache' );
		assertSameValue( 3123, $result['usage']['total_tokens'], 'total includes cache' );
		assertSameValue( 3000, $result['usage']['cache_read_tokens'], 'cache_read_tokens' );

		$body   = json_encode( array( 'content' => array( array( 'type' => 'text', 'text' => 'ok' ) ), 'usage' => array( 'input_tokens' => 5, 'output_tokens' => 3 ) ) );
		$result = $normalizer->normalize( 'anthropic', response( 200, $body ), 'm' );
		assertSameValue( array( 'input_tokens' => 5, 'output_tokens' => 3, 'total_tokens' => 8 ), $result['usage'], 'no cache key without cache usage' );
	}
);

$run(
	'usage: OpenAI prompt tokens already include the cached tokens',
	static function (): void {
		$body = json_encode( array(
			'choices' => array( array( 'message' => array( 'content' => 'ok' ) ) ),
			'usage'   => array( 'prompt_tokens' => 3020, 'completion_tokens' => 3, 'prompt_tokens_details' => array( 'cached_tokens' => 3000 ) ),
		) );
		$result = ( new WPIA\Service\Ia\ResponseNormalizer() )->normalize( 'openai', response( 200, $body ), 'm' );
		assertSameValue( 3020, $result['usage']['input_tokens'], 'input not added twice' );
		assertSameValue( 3000, $result['usage']['cache_read_tokens'], 'cache_read_tokens' );
	}
);

$run(
	'usage: the total handed to the limiter includes cached tokens',
	static function () use ( $cipher ): void {
		chatFixture( 'anthropic' );
		$GLOBALS['wpia_http_callback'] = static fn( string $url, array $args ): array => response( 200, json_encode( array(
			'content' => array( array( 'type' => 'text', 'text' => 'ok' ) ),
			'usage'   => array( 'input_tokens' => 20, 'output_tokens' => 3, 'cache_read_input_tokens' => 3000 ),
		) ) );
		$result = service( $cipher )->generate( 'Bonjour' );
		assertSameValue( 3023, $result['usage']['total_tokens'], 'total confirmed to the limiter' );
	}
);
