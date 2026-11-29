<?php
/**
 * Migration des marqueurs témoins du cadrage (schéma 1.5.0).
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'migration gives each chatbot without marker a distinct one',
	static function (): void {
		$wpdb      = new MarkerWpdb();
		$wpdb->ids = array( '3', '7' );
		( new WPIA\Database\DatabaseInstaller() )->migrateChatbotMarkers( $wpdb );

		assertSameValue( 3, count( $wpdb->queries ), 'one SELECT and two UPDATE' );
		assertTrue( str_contains( $wpdb->queries[0], "marqueur_temoin = ''" ), 'only chatbots without marker are read' );
		assertTrue( 1 === preg_match( "/marqueur_temoin = 'wpia-([0-9a-f]{16})' WHERE id = 3 AND marqueur_temoin = ''/", $wpdb->queries[1], $a ), 'first update is guarded and well-formed' );
		assertTrue( 1 === preg_match( "/marqueur_temoin = 'wpia-([0-9a-f]{16})' WHERE id = 7 AND marqueur_temoin = ''/", $wpdb->queries[2], $b ), 'second update is guarded and well-formed' );
		assertTrue( $a[1] !== $b[1], 'markers are distinct' );
	}
);

$run(
	'migration can be rerun without touching existing markers',
	static function (): void {
		$wpdb = new MarkerWpdb();
		( new WPIA\Database\DatabaseInstaller() )->migrateChatbotMarkers( $wpdb );
		assertSameValue( 1, count( $wpdb->queries ), 'nothing to update when every chatbot has a marker' );
	}
);
