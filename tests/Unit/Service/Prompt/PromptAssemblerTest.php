<?php
/**
 * PromptAssembler : ordre des blocs, parties stable et variable, branchement dans le service.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'prompt assembler: blocks come in the fixed order, whole mode puts everything in stable',
	static function (): void {
		$assembler = assemblerFor( array(
			array( 1, 'Présentation', 'contexte', 'Qui', 'Développeur web.' ),
			array( 2, 'CV', 'complet', 'Expériences', 'PHP chez Acme.' ),
		) );
		$r      = $assembler->assembler( chatbotCadre( array( 'id' => 1 ) ), 'Mon site', 'Parle-moi de lui', array( 'context_token_budget' => 6000, 'context_fixed_max_tokens' => 1500, 'context_section_max_tokens' => 800 ) );
		$stable = $r['systeme']['stable'];
		$pos    = array(
			strpos( $stable, 'Règles (prioritaires' ),
			strpos( $stable, 'Consignes de l\'administrateur' ),
			strpos( $stable, "<contexte>\n" ),
			strpos( $stable, "<documents>\n" ),
		);
		assertTrue( ! in_array( false, $pos, true ), 'all four blocks present' );
		assertSameValue( $pos, array_values( array_unique( $pos ) ), 'positions distinct' );
		$tri = $pos;
		sort( $tri );
		assertSameValue( $tri, $pos, 'order: base, admin, contexte, documents' );
		assertSameValue( '', $r['systeme']['variable'], 'variable empty in whole mode' );
		assertSameValue( 'complet', $r['releve']['mode'], 'statement mode' );
		assertSameValue( array( 1, 2 ), $r['releve']['sections'], 'statement section ids' );
		assertTrue( $r['releve']['tokens']['base'] > 0 && $r['releve']['tokens']['contexte'] > 0, 'tokens per block' );
		assertTrue( ! str_contains( json_encode( $r['releve'] ), 'Développeur' ), 'statement carries no content' );
	}
);

$run(
	'prompt assembler: selection mode keeps stable identical and moves documents to variable',
	static function (): void {
		$defs      = array(
			array( 1, 'Présentation', 'contexte', 'Qui', 'Développeur web.' ),
			array( 2, 'CV', 'complet', 'PHP', 'Dix ans de PHP.' ),
			array( 2, 'CV', 'complet', 'Cuisine', 'Recettes de cuisine.' ),
		);
		[ $builder ] = contextFixture( $defs, 400 );
		$assembler   = new WPIA\Service\Prompt\PromptAssembler( new WPIA\Service\Prompt\PromptBuilder(), $builder, new ReadyDocuments( new wpdb() ) );
		$reglages    = array( 'context_token_budget' => 1000, 'context_fixed_max_tokens' => 1500, 'context_section_max_tokens' => 800 );
		$a           = $assembler->assembler( chatbotCadre( array( 'id' => 1 ) ), 'Mon site', 'Quelle expérience en PHP ?', $reglages );
		$b           = $assembler->assembler( chatbotCadre( array( 'id' => 1 ) ), 'Mon site', 'Que sait-il cuisiner ? cuisine', $reglages );
		assertSameValue( 'selection', $a['releve']['mode'], 'selection mode' );
		assertSameValue( $a['systeme']['stable'], $b['systeme']['stable'], 'stable identical across questions' );
		assertTrue( str_contains( $a['systeme']['variable'], 'Dix ans de PHP' ) && str_starts_with( $a['systeme']['variable'], '<documents>' ), 'documents in variable' );
		assertTrue( str_contains( $b['systeme']['variable'], 'Recettes' ), 'other question, other sections' );
		assertTrue( ! str_contains( $a['systeme']['stable'], "<documents>\n" ), 'no documents in stable' );
	}
);

$run(
	'prompt assembler: no document gives rules and instructions only; empty instructions are omitted',
	static function (): void {
		$r = assemblerFor( array() )->assembler( chatbotCadre( array( 'id' => 1, 'system_prompt' => '' ) ), 'Mon site', 'Bonjour', array( 'context_token_budget' => 6000 ) );
		assertTrue( ! str_contains( $r['systeme']['stable'], "<contexte>\n" ) && ! str_contains( $r['systeme']['stable'], "<documents>\n" ), 'no data blocks' );
		assertTrue( str_contains( $r['systeme']['stable'], 'Tu ne disposes d\'aucun document' ), 'no-document rules variant' );
		assertTrue( ! str_contains( $r['systeme']['stable'], 'Consignes de l\'administrateur' ), 'empty admin block omitted' );
		assertSameValue( 'aucun', $r['releve']['mode'], 'mode aucun' );
	}
);

$run(
	'service: the real assembler feeds the provider, logs a content-free statement, and a failure refuses the request',
	static function () use ( $cipher ): void {
		$capture = chatFixture( 'anthropic' );
		$GLOBALS['wpdb']->logs = array();
		$assembler = assemblerFor( array( array( 2, 'CV', 'complet', 'Expériences', 'PHP secret-document chez Acme.' ) ) );
		$result    = service( $cipher, null, $assembler )->generate( 'Bonjour' );
		assertTrue( ! is_wp_error( $result ), 'request succeeds' );
		assertTrue( str_contains( $capture->body, 'secret-document' ), 'document reaches the provider' );
		assertTrue( str_contains( $capture->body, 'Règles (prioritaires' ), 'base rules reach the provider' );
		$log = json_encode( $GLOBALS['wpdb']->logs );
		assertTrue( str_contains( $log, 'prompt' ) && str_contains( $log, 'complet' ), 'statement logged' );
		assertTrue( ! str_contains( $log, 'secret-document' ), 'statement carries no document content' );

		$calls  = $capture->calls;
		$result = service( $cipher, null, new FailingAssembler() )->generate( 'Bonjour' );
		assertTrue( is_wp_error( $result ), 'failure refuses the request' );
		assertSameValue( 'wpia_configuration_error', $result->get_error_code(), 'error code' );
		assertSameValue( $calls, $capture->calls, 'provider not contacted' );
	}
);
