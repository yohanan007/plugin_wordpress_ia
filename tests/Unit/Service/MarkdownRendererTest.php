<?php
/**
 * MarkdownRenderer : syntaxe prise en charge, entrées hostiles, liens.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'markdown renderer: supported syntax',
	static function (): void {
		$r = new WPIA\Service\MarkdownRenderer();
		assertSameValue( '<p>Un <strong>gras</strong> et un <em>italique</em> et <code>a*b*</code>.</p>', $r->render( 'Un **gras** et un *italique* et `a*b*`.' ), 'inline' );
		assertSameValue( '<ul><li>un</li><li>deux</li></ul>', $r->render( "- un\n* deux" ), 'bullet list' );
		assertSameValue( '<ol><li>a</li><li>b</li></ol>', $r->render( "1. a\n2) b" ), 'numbered list' );
		assertSameValue( "<p>l1<br>l2</p>\n<p>x</p>", $r->render( "l1\nl2\n\nx" ), 'paragraphs and line breaks' );
		assertSameValue( '<pre><code>&lt;b&gt;x&lt;/b&gt; **no**</code></pre>', $r->render( "```php\n<b>x</b> **no**\n```" ), 'code block is escaped, not interpreted' );
		assertSameValue( '<p><strong>Titre</strong></p>', $r->render( '## Titre' ), 'heading rendered as bold' );
		assertSameValue( '', $r->render( '' ), 'empty input' );
		assertSameValue( '<p>snake_case_name et 2*3*4</p>', $r->render( 'snake_case_name et 2*3*4' ), 'no false emphasis' );
	}
);

$run(
	'markdown renderer: hostile input is neutralised',
	static function (): void {
		$r    = new WPIA\Service\MarkdownRenderer();
		$html = $r->render( '<script>alert(1)</script> <img src=x onerror=alert(1)>' );
		assertTrue( ! str_contains( $html, '<script' ) && ! str_contains( $html, '<img' ), 'raw html escaped' );
		assertTrue( ! str_contains( $r->render( '[x](javascript:alert(1))' ), '<a' ), 'javascript: link dropped' );
		assertTrue( str_starts_with( $r->render( '[x](javascript:alert(1))' ), '<p>x' ), 'only the label remains' );
		assertTrue( ! str_contains( $r->render( '[x](JaVaScRiPt:alert(1))' ), '<a' ), 'mixed-case scheme dropped' );
		assertTrue( ! str_contains( $r->render( '[x](&#106;avascript:alert(1))' ), '<a' ), 'entity-encoded scheme dropped' );
		assertTrue( ! str_contains( $r->render( '[x](data:text/html;base64,AAA)' ), '<a' ), 'data: link dropped' );
		assertTrue( ! str_contains( $r->render( "[x](https://a.fr/\x01b)" ), '<a' ), 'control character in url dropped' );
		$link = $r->render( '[x](https://a.fr/?q="onmouseover="alert(1))' );
		assertTrue( ! str_contains( $link, 'onmouseover="' ), 'quotes cannot break out of href' );
		assertTrue( ! str_contains( $r->render( "a\0b\0 0\0" ), "\0" ), 'NUL bytes removed' );
		assertTrue( ! str_contains( $r->render( '`<i>`[`<b>`](https://a.fr)' ), '<i>' ), 'code in link label stays escaped' );
	}
);

$run(
	'markdown renderer: links',
	static function (): void {
		$r = new WPIA\Service\MarkdownRenderer();
		assertSameValue(
			'<p><a href="https://a.fr/?x=1&amp;y=2" rel="nofollow noopener" target="_blank">le <strong>site</strong></a></p>',
			$r->render( '[le **site**](https://a.fr/?x=1&y=2)' ),
			'https link with forced rel and target and escaped ampersand'
		);
		assertTrue( str_contains( $r->render( '[m](mailto:a@b.fr)' ), 'href="mailto:a@b.fr"' ), 'mailto allowed' );
		assertTrue( ! str_contains( $r->render( '[x](ftp://a.fr)' ), '<a' ), 'ftp dropped' );
	}
);
