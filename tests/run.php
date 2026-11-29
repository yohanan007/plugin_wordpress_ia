<?php
/**
 * Lanceur des tests unitaires, sans WordPress ni PHPUnit.
 *
 *   php tests/run.php                                          tous les fichiers tests/Unit/**\/*Test.php
 *   php tests/run.php tests/Unit/Service/MarkdownRendererTest.php   un ou plusieurs fichiers
 *
 * Les fichiers sont chargés dans l'ordre alphabétique. Avant chacun, l'état
 * global est remis à zéro et un TestCipher neuf est fourni dans $cipher. Une
 * assertion qui échoue arrête le lanceur.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Nombre attendu sur une exécution complète : un test perdu au passage fait échouer le lanceur.
const EXPECTED_TESTS = 141;

$files = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( __DIR__ . '/Unit', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
	if ( str_ends_with( $file->getFilename(), 'Test.php' ) ) {
		$files[] = $file->getRealPath();
	}
}
sort( $files );

// Les arguments ne font que choisir parmi les fichiers trouvés : aucun chemin n'est construit à partir d'eux.
$requested = array_slice( $argv, 1 );
if ( $requested ) {
	$wanted = array_map( static fn( string $path ): string => (string) realpath( $path ), $requested );
	$files  = array_values( array_intersect( $files, $wanted ) );
	if ( count( $files ) !== count( $requested ) ) {
		fwrite( STDERR, "Unknown test file: expected files under tests/Unit ending in Test.php.\n" );
		exit( 1 );
	}
}

$tests = 0;
$run   = static function ( string $name, callable $test ) use ( &$tests ): void {
	$test();
	++$tests;
	echo "PASS {$name}\n";
};

foreach ( $files as $file ) {
	resetTestState();
	( static function ( string $test_file, callable $run, TestCipher $cipher ): void {
		require $test_file;
	} )( $file, $run, new TestCipher() );
}

if ( ! $requested ) {
	assertSameValue( EXPECTED_TESTS, $tests, 'total passing test count' );
}
echo "All {$tests} tests passed.\n";
