<?php
/**
 * ContextVersion : ce qui change la version du contexte.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'context version: every trigger changes it, an unrelated field does not',
	static function (): void {
		$bot  = chatbotCadre( array( 'id' => 1 ) );
		$docs = array( array( 'hash' => 'aaa', 'role' => 'contexte' ), array( 'hash' => 'bbb', 'role' => 'complet' ) );
		$set  = array( 'context_token_budget' => 6000, 'context_fixed_max_tokens' => 1500, 'context_section_max_tokens' => 800 );
		$base = WPIA\Service\Prompt\ContextVersion::calculer( $bot, $docs, $set );
		assertSameValue( $base, WPIA\Service\Prompt\ContextVersion::calculer( $bot, $docs, $set ), 'deterministic' );

		$variantes = array(
			'system_prompt' => WPIA\Service\Prompt\ContextVersion::calculer( array_merge( $bot, array( 'system_prompt' => 'Autre' ) ), $docs, $set ),
			'sujet'         => WPIA\Service\Prompt\ContextVersion::calculer( array_merge( $bot, array( 'sujet' => 'Autre sujet' ) ), $docs, $set ),
			'ton'           => WPIA\Service\Prompt\ContextVersion::calculer( array_merge( $bot, array( 'ton' => 'formel' === $bot['ton'] ? 'neutre' : 'formel' ) ), $docs, $set ),
			'role'          => WPIA\Service\Prompt\ContextVersion::calculer( $bot, array( $docs[0], array( 'hash' => 'bbb', 'role' => 'contexte' ) ), $set ),
			'hash'          => WPIA\Service\Prompt\ContextVersion::calculer( $bot, array( $docs[0], array( 'hash' => 'ccc', 'role' => 'complet' ) ), $set ),
			'ordre'         => WPIA\Service\Prompt\ContextVersion::calculer( $bot, array( $docs[1], $docs[0] ), $set ),
			'suppression'   => WPIA\Service\Prompt\ContextVersion::calculer( $bot, array( $docs[0] ), $set ),
			'budget'        => WPIA\Service\Prompt\ContextVersion::calculer( $bot, $docs, array_merge( $set, array( 'context_token_budget' => 5000 ) ) ),
			'contexte max'  => WPIA\Service\Prompt\ContextVersion::calculer( $bot, $docs, array_merge( $set, array( 'context_fixed_max_tokens' => 1000 ) ) ),
			'section max'   => WPIA\Service\Prompt\ContextVersion::calculer( $bot, $docs, array_merge( $set, array( 'context_section_max_tokens' => 500 ) ) ),
			'site'          => WPIA\Service\Prompt\ContextVersion::calculer( $bot, $docs, $set, 'Autre site' ),
			'designation'   => WPIA\Service\Prompt\ContextVersion::calculer( $bot, array( $docs[0], array_merge( $docs[1], array( 'designation' => 'Renommé' ) ) ), $set ),
		);
		foreach ( $variantes as $nom => $version ) {
			assertTrue( $version !== $base, 'version changes with ' . $nom );
		}
		assertSameValue( count( $variantes ), count( array_unique( $variantes ) ), 'variants differ from each other' );
		assertSameValue( $base, WPIA\Service\Prompt\ContextVersion::calculer( array_merge( $bot, array( 'modele' => 'autre', 'nom' => 'x' ) ), $docs, $set ), 'unrelated field ignored' );
	}
);
