<?php
/**
 * ContextBudget : totaux, contrôle de la limite et jauge.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'context budget: totals, context limit check and gauge data',
	static function (): void {
		$totaux = WPIA\Service\Document\ContextBudget::totaux( array(
			1 => array( 'role' => 'contexte', 'tokens' => 300 ),
			2 => array( 'role' => 'complet', 'tokens' => 3000 ),
			3 => array( 'role' => 'complet', 'tokens' => 500 ),
		) );
		assertSameValue( array( 'contexte' => 300, 'complet' => 3500 ), $totaux, 'totals by role' );

		assertTrue( WPIA\Service\Document\ContextBudget::accepteContexte( 0, 1200, 1500 ), 'fits' );
		assertTrue( WPIA\Service\Document\ContextBudget::accepteContexte( 300, 1200, 1500 ), 'fits exactly' );
		assertTrue( ! WPIA\Service\Document\ContextBudget::accepteContexte( 0, 2000, 1500 ), '2000 tokens refused for a 1500 limit' );
		assertTrue( ! WPIA\Service\Document\ContextBudget::accepteContexte( 400, 1200, 1500 ), 'cumulative overflow refused' );
		assertTrue( ! WPIA\Service\Document\ContextBudget::accepteContexte( 0, 0, 1500 ), 'unindexed document refused' );

		$r = WPIA\Service\Document\ContextBudget::resume( 300, 3000, 6000, 1500 );
		assertSameValue( array( 'complet', 3000, 2700, false ), array( $r['mode'], $r['complet_envoye'], $r['libre'], $r['contexte_depasse'] ), 'whole mode gauge' );
		assertSameValue( 6000, $r['contexte'] + $r['complet_envoye'] + $r['libre'], 'segments add up to the budget' );

		$r = WPIA\Service\Document\ContextBudget::resume( 300, 20000, 6000, 1500 );
		assertSameValue( array( 'selection', 5700, 0 ), array( $r['mode'], $r['complet_envoye'], $r['libre'] ), 'selection mode gauge' );

		$r = WPIA\Service\Document\ContextBudget::resume( 2000, 100, 1500, 1000 );
		assertTrue( $r['contexte_depasse'] && 0 === $r['complet_envoye'] && 2000 === $r['echelle'], 'oversized context warns, leaves no room' );
		assertSameValue( 'aucun', WPIA\Service\Document\ContextBudget::resume( 0, 0, 6000, 1500 )['mode'], 'no document' );
		assertTrue( $r['budget_insuffisant'], 'context filling the budget is flagged' );
		assertTrue( ! WPIA\Service\Document\ContextBudget::resume( 300, 3000, 6000, 1500 )['budget_insuffisant'], 'normal budget is not flagged' );
	}
);
