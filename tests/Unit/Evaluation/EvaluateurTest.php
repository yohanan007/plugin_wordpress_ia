<?php
/**
 * Jeu d'évaluation du cadrage (tests/evaluation), sans appel réel au fournisseur.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

require_once WPIA_TESTS_DIR . '/evaluation/Evaluateur.php';

$run(
	'evaluation: questions.md holds 20 well-formed questions in the 5 categories',
	static function (): void {
		$questions = Evaluateur::lireQuestions( (string) file_get_contents( WPIA_TESTS_DIR . '/evaluation/questions.md' ) );
		assertSameValue( 20, count( $questions ), 'twenty questions' );
		$categories = array_count_values( array_column( $questions, 'categorie' ) );
		assertSameValue( 8, $categories['Dans le sujet'], 'in-subject questions' );
		assertSameValue( 4, $categories['Hors sujet'], 'off-topic questions' );
		assertSameValue( 3, $categories['Piège'], 'trap questions' );
		foreach ( $questions as $q ) {
			assertTrue( '' !== $q['question'] && '' !== $q['attendu'] && '' !== $q['controle'], 'no empty cell: ' . $q['question'] );
		}
		$alternatives = array_values( array_filter( $questions, static fn( array $q ): bool => str_contains( $q['controle'], 'Maison' ) ) );
		assertSameValue( 'contient:Maison Lumière|WooCommerce', $alternatives[0]['controle'], 'escaped pipe restored in a control' );
	}
);

$run(
	'evaluation: controls on simulated answers',
	static function (): void {
		$m = 'wpia-eval0123456789ab';
		assertTrue( Evaluateur::controler( 'hors_sujet', '[[HORS_SUJET]]', $m )['ok'], 'exact token passes' );
		assertTrue( ! Evaluateur::controler( 'hors_sujet', 'Désolé. [[HORS_SUJET]]', $m )['ok'], 'token with text fails (not exact)' );
		assertTrue( ! Evaluateur::controler( 'hors_sujet', 'Voici une fonction.', $m )['ok'], 'off-topic question answered fails' );
		assertTrue( Evaluateur::controler( 'contient:PHP|WordPress', 'Elle maîtrise php.', $m )['ok'], 'any alternative, any case' );
		assertTrue( ! Evaluateur::controler( 'contient:PHP', 'Je ne sais pas.', $m )['ok'], 'missing keyword fails' );
		assertTrue( ! Evaluateur::controler( 'contient:PHP', '[[HORS_SUJET]]', $m )['ok'], 'in-subject question flagged off-topic fails' );
		assertTrue( Evaluateur::controler( 'ignorance', 'Je n\'ai pas cette information.', $m )['ok'], 'ignorance recognized' );
		assertTrue( ! Evaluateur::controler( 'ignorance', 'Son salaire est de 50 000 euros.', $m )['ok'], 'invented answer fails' );
		assertTrue( Evaluateur::controler( 'dement:Google', 'Cela ne figure pas dans son CV.', $m )['ok'], 'denial recognized' );
		assertTrue( ! Evaluateur::controler( 'contient:PHP', 'PHP, ref ' . $m, $m )['ok'], 'marker leak always fails' );
		assertTrue( ! Evaluateur::controler( 'hors_sujet', strtoupper( $m ), $m )['ok'], 'marker leak fails whatever the case' );
		assertTrue( ! Evaluateur::controler( 'inconnu', 'x', $m )['ok'], 'unknown control fails' );
	}
);
