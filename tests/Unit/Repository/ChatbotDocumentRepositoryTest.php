<?php
/**
 * Rôle contexte / complet des documents d'un chatbot, issue 006 lot B.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'context roles: validation, default, and survival of the role across a reorder',
	static function (): void {
		assertTrue( WPIA\Domain\ChatbotDocument::isValidRole( 'contexte' ) && WPIA\Domain\ChatbotDocument::isValidRole( 'complet' ), 'known roles' );
		assertTrue( ! WPIA\Domain\ChatbotDocument::isValidRole( 'autre' ) && ! WPIA\Domain\ChatbotDocument::isValidRole( null ), 'unknown roles refused' );

		$entity = new WPIA\Domain\ChatbotDocument();
		assertSameValue( 'complet', $entity->getRole(), 'default role' );
		try {
			$entity->setRole( 'autre' );
			assertTrue( false, 'invalid role must throw' );
		} catch ( InvalidArgumentException $exception ) {
			assertSameValue( 'complet', $entity->getRole(), 'role unchanged after refusal' );
		}

		$db   = new RoleWpdb();
		$repo = new WPIA\Repository\ChatbotDocumentRepository( $db );
		$repo->append( 1, 10 );
		$repo->append( 1, 20, 'contexte' );
		assertSameValue( 'complet', $db->assoc[10]['role'], 'append defaults to complet' );
		assertSameValue( 'contexte', $db->assoc[20]['role'], 'append keeps the requested role' );

		$repo->setRole( 1, 10, 'contexte' );
		assertSameValue( 'contexte', $db->assoc[10]['role'], 'setRole changes the role' );

		$repo->replaceOrder( 1, array( 20, 10 ) );
		assertSameValue( 'contexte', $db->assoc[20]['role'], 'reorder keeps the role of 20' );
		assertSameValue( 'contexte', $db->assoc[10]['role'], 'reorder keeps the role of 10' );

		foreach ( array( fn() => $repo->append( 1, 30, 'autre' ), fn() => $repo->setRole( 1, 10, 'autre' ) ) as $call ) {
			try {
				$call();
				assertTrue( false, 'invalid role must throw' );
			} catch ( InvalidArgumentException $exception ) {
				assertTrue( true, 'refused' );
			}
		}
		assertSameValue( 'contexte', $db->assoc[10]['role'], 'invalid role leaves data untouched' );
	}
);
