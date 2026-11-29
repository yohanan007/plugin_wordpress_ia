<?php
/**
 * DocumentSectionRepository : troncature des titres et totaux de tokens.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'section repository: titles are truncated by characters',
	static function (): void {
		$m = new ReflectionMethod( WPIA\Repository\DocumentSectionRepository::class, 'tronquer' );
		$m->setAccessible( true );
		$r = $m->invoke( null, str_repeat( 'é', 250 ), 191 );
		assertSameValue( 191, WPIA\Service\Prompt\TokenEstimator::caracteres( $r ), '191 characters' );
		assertTrue( 1 === preg_match( '//u', $r ), 'valid UTF-8' );
	}
);

$run(
	'section repository: tokens per chatbot document and per document',
	static function (): void {
		$repo = new WPIA\Repository\DocumentSectionRepository( new TokensWpdb() );
		assertSameValue(
			array( 4 => array( 'role' => 'contexte', 'tokens' => 300 ), 5 => array( 'role' => 'complet', 'tokens' => 3000 ) ),
			$repo->tokensByChatbot( 1 ),
			'tokens by chatbot document'
		);
		assertSameValue( 1200, $repo->tokensForDocument( 4 ), 'tokens of one document' );
	}
);
