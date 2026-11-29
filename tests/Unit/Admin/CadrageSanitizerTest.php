<?php
/**
 * Enregistrement du cadrage (CadrageSanitizer) et aperçu (CadrageApercu), issue 009.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'cadrage sanitizer: refused field keeps its value and the others are saved',
	static function (): void {
		$r = ( new WPIA\Admin\CadrageSanitizer() )->traiter(
			array( 'sujet' => 'Nouveau sujet', 'system_prompt' => 'Fais <section> piégé', 'ton' => 'formel' ),
			chatbotCadre(),
			1000
		);
		assertSameValue( 'Nouveau sujet', $r['valeurs']['sujet'], 'valid subject saved' );
		assertSameValue( 'formel', $r['valeurs']['ton'], 'valid tone saved' );
		assertSameValue( 'Mets en avant les projets WordPress.', $r['valeurs']['system_prompt'], 'refused instructions keep previous value' );
		assertSameValue( array( 'system_prompt' ), array_keys( $r['messages'] ), 'one message, for the refused field only' );
		assertTrue( str_contains( $r['messages']['system_prompt'], 'consignes' ), 'message names the field' );
	}
);

$run(
	'cadrage sanitizer: too long new instructions refused, existing long ones accepted',
	static function (): void {
		$long = str_repeat( 'a', 4400 );
		$r    = ( new WPIA\Admin\CadrageSanitizer() )->traiter( array( 'system_prompt' => $long ), chatbotCadre(), 1000 );
		assertTrue( isset( $r['messages']['system_prompt'] ), 'new long value refused' );
		assertTrue( str_contains( $r['messages']['system_prompt'], '1000' ), 'message shows the limit' );

		$r = ( new WPIA\Admin\CadrageSanitizer() )->traiter( array( 'system_prompt' => $long ), chatbotCadre( array( 'system_prompt' => $long ) ), 1000 );
		assertSameValue( array(), $r['messages'], 'unchanged long value accepted' );
		assertSameValue( $long, $r['valeurs']['system_prompt'], 'and kept' );
	}
);

$run(
	'cadrage sanitizer: default off-topic answer on creation, absent fields untouched',
	static function (): void {
		$r = ( new WPIA\Admin\CadrageSanitizer() )->traiter( array(), array(), 1000 );
		assertSameValue( WPIA\Admin\CadrageSanitizer::messageHorsSujetParDefaut(), $r['valeurs']['message_hors_sujet'], 'default pre-filled' );
		assertSameValue( array(), $r['messages'], 'no error for absent fields' );

		$r = ( new WPIA\Admin\CadrageSanitizer() )->traiter( array( 'sujet' => '' ), chatbotCadre(), 1000 );
		assertTrue( isset( $r['messages']['sujet'] ), 'empty subject refused' );
		assertSameValue( 'le parcours de Yohanan, développeur PHP', $r['valeurs']['sujet'], 'previous subject kept' );
		assertSameValue( 'Je ne parle que du parcours de Yohanan.', $r['valeurs']['message_hors_sujet'], 'existing off-topic answer not overwritten' );
	}
);

$run(
	'cadrage sanitizer: tags-only subject is refused after cleaning; questions are cleaned',
	static function (): void {
		$r = ( new WPIA\Admin\CadrageSanitizer() )->traiter( array( 'sujet' => '<b></b>', 'questions_suggerees' => array( 'Qui ?', '', '<i>Quoi ?</i>' ) ), chatbotCadre(), 1000 );
		assertTrue( isset( $r['messages']['sujet'] ), 'empty after cleaning refused' );
		assertSameValue( '["Qui ?","Quoi ?"]', $r['valeurs']['questions_suggerees'], 'questions cleaned, empty ones dropped' );
	}
);

$run(
	'cadrage preview never shows the marker and estimates tokens',
	static function (): void {
		$a = WPIA\Admin\CadrageApercu::construire( chatbotCadre(), 'Mon site', true );
		assertTrue( ! str_contains( $a['base'], 'wpia-0123456789abcdef' ), 'marker absent from the base block' );
		assertTrue( ! str_contains( $a['admin'], 'wpia-0123456789abcdef' ), 'marker absent from the instructions block' );
		assertTrue( str_contains( $a['base'], 'le parcours de Yohanan' ), 'subject shown' );
		assertTrue( str_contains( $a['admin'], 'Mets en avant les projets WordPress.' ), 'instructions shown' );
		assertSameValue( WPIA\Service\Prompt\TokenEstimator::estimer( $a['base'] ), $a['tokens']['base'], 'base tokens' );

		$vide = WPIA\Admin\CadrageApercu::construire( chatbotCadre( array( 'system_prompt' => '', 'sujet' => '' ) ), '', false );
		assertSameValue( '', $vide['admin'], 'no instructions, empty block' );
		assertTrue( str_contains( $vide['base'], WPIA\Service\Prompt\PromptBuilder::SUJET_GENERIQUE ), 'generic subject without subject' );
	}
);
