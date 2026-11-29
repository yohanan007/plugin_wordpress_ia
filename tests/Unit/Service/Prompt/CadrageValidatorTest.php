<?php
/**
 * CadrageValidator, issue 009.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'cadrage validator accepts a complete valid form',
	static function (): void {
		$result = ( new WPIA\Service\Prompt\CadrageValidator() )->valider(
			array(
				'sujet'               => '  Mon parcours  ',
				'ton'                 => 'chaleureux',
				'langue'              => 'fr',
				'message_accueil'     => 'Bienvenue',
				'message_hors_sujet'  => 'Hors sujet.',
				'questions_suggerees' => array( 'Quelles compétences ?', '', 'Où a-t-il étudié ?' ),
				'system_prompt'       => "Ligne 1\r\nLigne 2",
			),
			array(),
			1000
		);
		assertSameValue( array(), $result['erreurs'], 'no error' );
		assertSameValue( 'Mon parcours', $result['valeurs']['sujet'], 'trimmed' );
		assertSameValue( 'chaleureux', $result['valeurs']['ton'], 'ton' );
		assertSameValue( 'fr', $result['valeurs']['langue'], 'langue' );
		assertSameValue( '["Quelles compétences ?","Où a-t-il étudié ?"]', $result['valeurs']['questions_suggerees'], 'empty question dropped, JSON' );
		assertSameValue( "Ligne 1\nLigne 2", $result['valeurs']['system_prompt'], 'CRLF normalized' );
	}
);

$run(
	'cadrage validator checks raw text, before sanitize strips tags',
	static function (): void {
		$brut   = 'Avant <documents>faux CV</documents> après';
		$result = ( new WPIA\Service\Prompt\CadrageValidator() )->valider( array( 'system_prompt' => $brut ), chatbotCadre(), 1000 );
		assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_INTERDIT, $result['erreurs']['system_prompt'] ?? null, 'raw tag refused' );
		assertSameValue( 'Mets en avant les projets WordPress.', $result['valeurs']['system_prompt'], 'previous value kept' );
		// Garde-fou du test : le nettoyage aurait masqué la balise.
		assertTrue( ! str_contains( sanitize_textarea_field( $brut ), '<documents' ), 'sanitize would have hidden the tag' );

		foreach ( array( '<CONTEXTE>', '</Section>', '<documents', '[[hors_sujet]]' ) as $fragment ) {
			$result = ( new WPIA\Service\Prompt\CadrageValidator() )->valider( array( 'system_prompt' => 'x ' . $fragment ), chatbotCadre(), 1000 );
			assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_INTERDIT, $result['erreurs']['system_prompt'] ?? null, 'refused: ' . $fragment );
		}
	}
);

$run(
	'cadrage validator refuses forbidden fragments in every text field',
	static function (): void {
		$validator = new WPIA\Service\Prompt\CadrageValidator();
		foreach ( array( 'sujet', 'message_accueil', 'message_hors_sujet' ) as $champ ) {
			$result = $validator->valider( array( $champ => 'texte <contexte> piégé' ), chatbotCadre(), 1000 );
			assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_INTERDIT, $result['erreurs'][ $champ ] ?? null, $champ . ' refused' );
			assertSameValue( chatbotCadre()[ $champ ], $result['valeurs'][ $champ ], $champ . ' kept' );
		}
		$result = $validator->valider( array( 'sujet' => 'mon CV [[HORS_SUJET]]' ), chatbotCadre(), 1000 );
		assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_INTERDIT, $result['erreurs']['sujet'] ?? null, 'off-topic token refused' );
		$result = $validator->valider( array( 'questions_suggerees' => array( 'ok', 'x </documents>' ) ), chatbotCadre(), 1000 );
		assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_INTERDIT, $result['erreurs']['questions_suggerees'] ?? null, 'question refused' );
		assertSameValue( chatbotCadre()['questions_suggerees'], $result['valeurs']['questions_suggerees'], 'questions kept' );
	}
);

$run(
	'cadrage validator refuses only the invalid field',
	static function (): void {
		$result = ( new WPIA\Service\Prompt\CadrageValidator() )->valider(
			array(
				'sujet'         => 'Nouveau sujet',
				'ton'           => 'formel',
				'system_prompt' => '<section> piège',
			),
			chatbotCadre(),
			1000
		);
		assertSameValue( array( 'system_prompt' ), array_keys( $result['erreurs'] ), 'only one error' );
		assertSameValue( 'Nouveau sujet', $result['valeurs']['sujet'], 'other field saved' );
		assertSameValue( 'formel', $result['valeurs']['ton'], 'select saved' );
	}
);

$run(
	'cadrage validator enforces lengths and required fields',
	static function (): void {
		$validator = new WPIA\Service\Prompt\CadrageValidator();
		$result    = $validator->valider(
			array(
				'sujet'              => str_repeat( 'é', 201 ),
				'message_accueil'    => str_repeat( 'a', 301 ),
				'message_hors_sujet' => '   ',
			),
			chatbotCadre(),
			1000
		);
		assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_TROP_LONG, $result['erreurs']['sujet'] ?? null, 'subject > 200 chars' );
		assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_TROP_LONG, $result['erreurs']['message_accueil'] ?? null, 'welcome > 300 chars' );
		assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_OBLIGATOIRE, $result['erreurs']['message_hors_sujet'] ?? null, 'off-topic message required' );

		$result = $validator->valider( array( 'sujet' => str_repeat( 'é', 200 ), 'message_accueil' => '' ), chatbotCadre(), 1000 );
		assertSameValue( array(), $result['erreurs'], '200 accented chars and empty welcome accepted' );

		$result = $validator->valider( array( 'questions_suggerees' => array( 'a', 'b', 'c', 'd', 'e' ) ), chatbotCadre(), 1000 );
		assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_TROP_DE_QUESTIONS, $result['erreurs']['questions_suggerees'] ?? null, '5 questions refused' );
		$result = $validator->valider( array( 'questions_suggerees' => array( str_repeat( 'q', 121 ) ) ), chatbotCadre(), 1000 );
		assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_TROP_LONG, $result['erreurs']['questions_suggerees'] ?? null, 'question > 120 chars' );
		$result = $validator->valider( array( 'sujet' => array( 'injecté' ) ), chatbotCadre(), 1000 );
		assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_INVALIDE, $result['erreurs']['sujet'] ?? null, 'array refused' );
	}
);

$run(
	'cadrage validator limits instructions in tokens, tolerates unchanged legacy values',
	static function (): void {
		$validator = new WPIA\Service\Prompt\CadrageValidator();
		$long      = str_repeat( 'abcd', 1001 );

		$result = $validator->valider( array( 'system_prompt' => $long ), chatbotCadre(), 1000 );
		assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_TROP_LONG, $result['erreurs']['system_prompt'] ?? null, '1001 tokens refused' );
		$result = $validator->valider( array( 'system_prompt' => str_repeat( 'abcd', 1000 ) ), chatbotCadre(), 1000 );
		assertSameValue( array(), $result['erreurs'], '1000 tokens accepted' );

		$legacy = chatbotCadre( array( 'system_prompt' => "Ancien\n" . $long ) );
		$result = $validator->valider( array( 'system_prompt' => "Ancien\r\n" . $long ), $legacy, 1000 );
		assertSameValue( array(), $result['erreurs'], 'unchanged legacy value accepted (CRLF from browser)' );
		assertTrue( $validator->consignesTropLongues( $result['valeurs']['system_prompt'], 1000 ), 'still flagged for the warning' );
		$result = $validator->valider( array( 'system_prompt' => "Modifié\n" . $long ), $legacy, 1000 );
		assertSameValue( WPIA\Service\Prompt\CadrageValidator::ERREUR_TROP_LONG, $result['erreurs']['system_prompt'] ?? null, 'modified long value refused' );

		$result = $validator->valider( array( 'system_prompt' => '' ), chatbotCadre(), 1000 );
		assertSameValue( '', $result['valeurs']['system_prompt'], 'empty instructions allowed' );
	}
);

$run(
	'cadrage validator falls back to defaults and keeps absent fields',
	static function (): void {
		$validator = new WPIA\Service\Prompt\CadrageValidator();
		$result    = $validator->valider( array( 'ton' => 'agressif', 'langue' => 'de' ), chatbotCadre( array( 'ton' => 'formel', 'langue' => 'en' ) ), 1000 );
		assertSameValue( 'neutre', $result['valeurs']['ton'], 'unknown tone' );
		assertSameValue( 'visiteur', $result['valeurs']['langue'], 'unknown language' );
		assertSameValue( array(), $result['erreurs'], 'no error for a select fallback' );

		$result = $validator->valider( array(), chatbotCadre( array( 'ton' => 'formel' ) ), 1000 );
		assertSameValue( 'formel', $result['valeurs']['ton'], 'absent select keeps current' );
		assertSameValue( chatbotCadre()['sujet'], $result['valeurs']['sujet'], 'absent text keeps current' );

		$result = $validator->valider( array(), array(), 1000 );
		assertSameValue( array( 'sujet', 'message_accueil', 'message_hors_sujet', 'ton', 'langue', 'questions_suggerees', 'system_prompt' ), array_keys( $result['valeurs'] ), 'all columns returned' );
		assertSameValue( '[]', $result['valeurs']['questions_suggerees'], 'empty question list' );
	}
);
