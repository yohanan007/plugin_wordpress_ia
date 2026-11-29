<?php
/**
 * Indexation des documents : MarkdownSectionizer, KeywordNormalizer, DocumentIndexer (issue 006 lot A).
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

function indexerFixture( string|null $content ): array {
	$storage          = new IndexStorage();
	$storage->content = $content;
	$documents        = new IndexDocuments( new wpdb() );
	$sections         = new IndexSections( new wpdb() );
	$indexer          = new WPIA\Service\Document\DocumentIndexer(
		$storage,
		$documents,
		$sections,
		new IndexCipher(),
		new WPIA\Service\Document\KeywordNormalizer( 'test-key' )
	);

	return array( $indexer, $storage, $documents, $sections );
}

$run(
	'sectionizer: titles, introduction and code blocks',
	static function (): void {
		$md = "Préambule\n\n# CV\nTexte A\n\n## Expériences\nPHP 8\n```\n# pas un titre\n```\n### Détail\nFin\n#### Sous-niveau ignoré\nsuite";
		$s  = ( new WPIA\Service\Document\MarkdownSectionizer() )->decouper( $md );
		assertSameValue( array( 'Introduction', 'CV', 'CV › Expériences', 'CV › Expériences › Détail' ), array_column( $s, 'titre' ), 'titles' );
		assertTrue( str_contains( $s[2]['contenu'], '# pas un titre' ), 'hash in code block stays in the section' );
		assertTrue( str_contains( $s[3]['contenu'], '#### Sous-niveau ignoré' ), 'level 4 is not a split point' );
		assertSameValue( WPIA\Service\Prompt\TokenEstimator::estimer( $s[1]['contenu'] ), $s[1]['tokens'], 'tokens of the section' );
	}
);

$run(
	'sectionizer: no title, empty sections and oversized sections',
	static function (): void {
		$z = new WPIA\Service\Document\MarkdownSectionizer();
		$s = $z->decouper( "Juste du texte.\n\nEncore." );
		assertSameValue( array( 'Introduction' ), array_column( $s, 'titre' ), 'single introduction' );
		assertSameValue( array(), $z->decouper( "# Vide\n\n## Aussi vide\n" ), 'only empty sections' );

		$long = '# Gros' . "\n" . implode( "\n\n", array_fill( 0, 10, str_repeat( 'mot ', 50 ) ) );
		$s    = $z->decouper( $long, 100 );
		assertTrue( count( $s ) > 1, 'oversized section is split' );
		foreach ( $s as $section ) {
			assertTrue( $section['tokens'] <= 100, 'each part respects the cap' );
			assertSameValue( 'Gros', $section['titre'], 'parts keep the title' );
		}

		$s = $z->decouper( "# Un seul bloc\n" . str_repeat( 'x', 2000 ), 100 );
		foreach ( $s as $section ) {
			assertTrue( $section['tokens'] <= 100, 'a single huge line is cut by characters' );
		}
		$s = $z->decouper( "# Chevrons\n" . str_repeat( '<', 400 ), 100 );
		foreach ( $s as $section ) {
			assertTrue( $section['tokens'] <= 100, 'escaped size respects the cap' );
		}
	}
);

$run(
	'sectionizer: breadcrumb titles keep empty parents',
	static function (): void {
		$z = new WPIA\Service\Document\MarkdownSectionizer();
		$s = $z->decouper( "# Jean Dupont\n\n## Contact\nmail\n\n## Expériences\n### Société A\nPHP\n\n### Société B\nJS\n\n## Formation\nMaster\n\n# Autre\ntexte" );
		assertSameValue(
			array( 'Jean Dupont › Contact', 'Jean Dupont › Expériences › Société A', 'Jean Dupont › Expériences › Société B', 'Jean Dupont › Formation', 'Autre' ),
			array_column( $s, 'titre' ),
			'breadcrumbs, with the stack purged on level changes'
		);
		$s = $z->decouper( "## Expérience en C#\ntexte\n\n## Fermé ##\ntexte" );
		assertSameValue( array( 'Expérience en C#', 'Fermé' ), array_column( $s, 'titre' ), 'C# keeps its hash, closing sequence is removed' );
	}
);

$run(
	'sectionizer: tokens are measured on the escaped text',
	static function (): void {
		$s = ( new WPIA\Service\Document\MarkdownSectionizer() )->decouper( '</documents>' );
		assertSameValue( WPIA\Service\Prompt\TokenEstimator::estimer( '&lt;/documents&gt;' ), $s[0]['tokens'], 'escaped tokens' );
	}
);

$run(
	'keyword normalizer: accents, case, plural and suffixes',
	static function (): void {
		$n = new WPIA\Service\Document\KeywordNormalizer( 'k' );
		assertSameValue( $n->empreintes( 'Développement' ), $n->empreintes( 'développeurs' ), 'développement = développeurs' );
		assertSameValue( $n->empreintes( 'PHP' ), $n->empreintes( 'php' ), 'case' );
		assertSameValue( $n->empreintes( 'compétences' ), $n->empreintes( 'COMPETENCE' ), 'accents and plural' );
		assertTrue( $n->empreintes( 'C++' ) !== $n->empreintes( 'C#' ), 'c++ and c# differ' );
		assertSameValue( array( 'c++', 'c#' ), $n->termes( 'C++ et C#' ), 'c++ and c# are kept' );
		assertSameValue( array(), $n->termes( 'Le la les de the and ## **' ), 'stop words and markup are ignored' );
		assertSameValue( array( 'ai', 'it' ), $n->termes( 'AI IT' ), 'AI and IT are not stop words' );
	}
);

$run(
	'keyword normalizer: HMAC only, keyed, deterministic',
	static function (): void {
		$a = new WPIA\Service\Document\KeywordNormalizer( 'key-a' );
		$b = new WPIA\Service\Document\KeywordNormalizer( 'key-b' );
		assertSameValue( $a->serialiser( 'Symfony Laravel' ), $a->serialiser( 'Symfony Laravel' ), 'deterministic' );
		assertTrue( $a->serialiser( 'Symfony' ) !== $b->serialiser( 'Symfony' ), 'depends on the key' );
		assertTrue( ! str_contains( strtolower( $a->serialiser( 'Symfony Laravel' ) ), 'symfony' ), 'no clear term stored' );
		assertTrue( 1 === preg_match( '/^[0-9a-f]{16} [0-9a-f]{16}$/', $a->serialiser( 'Symfony Laravel' ) ), 'serialized format' );
		$threw = false;
		try {
			new WPIA\Service\Document\KeywordNormalizer( '' );
		} catch ( InvalidArgumentException $e ) {
			$threw = true;
		}
		assertTrue( $threw, 'empty key refused' );
	}
);

$run(
	'document indexer: sections encrypted, keywords hashed, status ready',
	static function (): void {
		list( $indexer, , $documents, $sections ) = indexerFixture( "# Compétences\nSymfony et PHP\n\n# Parcours\nÉtudes d'informatique" );
		$result = $indexer->indexer( 5, 800 );
		assertSameValue( 2, $result['sections'], 'two sections' );
		assertSameValue( 'ready', $documents->row['statut_indexation'], 'status ready' );
		assertSameValue( hash( 'sha256', "# Compétences\nSymfony et PHP\n\n# Parcours\nÉtudes d'informatique" ), $documents->row['hash'], 'hash updated' );
		foreach ( $sections->stored[5] as $section ) {
			assertTrue( str_starts_with( $section['contenu'], 'wpia:v1:' ), 'content encrypted' );
			assertTrue( ! str_contains( strtolower( $section['mots_cles'] ), 'symfony' ), 'no clear keyword' );
			assertTrue( '' !== $section['mots_cles'], 'keywords present' );
		}
	}
);

$run(
	'document indexer: unreadable file gives error status without content in the message',
	static function (): void {
		list( $indexer, , $documents, $sections ) = indexerFixture( null );
		$sections->stored[5] = array( array( 'contenu' => 'old' ) );
		$message = '';
		try {
			$indexer->indexer( 5 );
		} catch ( RuntimeException $e ) {
			$message = $e->getMessage();
		}
		assertTrue( '' !== $message, 'failure is reported' );
		assertSameValue( 'error', $documents->row['statut_indexation'], 'status error' );
		assertTrue( ! isset( $sections->stored[5] ), 'old sections removed' );

		list( $indexer, , $documents ) = indexerFixture( "   \n" );
		try {
			$indexer->indexer( 5 );
		} catch ( RuntimeException $e ) {
			$message = $e->getMessage();
		}
		assertSameValue( 'error', $documents->row['statut_indexation'], 'empty document gives error' );
	}
);

$run(
	'document indexer: reindexing replaces the sections',
	static function (): void {
		list( $indexer, $storage, , $sections ) = indexerFixture( "# A\ntexte un\n# B\ntexte deux" );
		$indexer->indexer( 5 );
		$storage->content = "# C\nseul";
		$indexer->indexer( 5 );
		assertSameValue( 1, count( $sections->stored[5] ), 'only the new sections remain' );
		assertSameValue( 'C', $sections->stored[5][0]['titre'], 'new title' );
	}
);
