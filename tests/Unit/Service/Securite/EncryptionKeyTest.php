<?php
/**
 * Clé de chiffrement (SecretCipher, WPIA_ENCRYPTION_KEY), empreinte de clé et absence de clé, issue 010.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

use WPIA\Service\Usage\VisitorIdentity;

const TEST_CONSTANT_A = 'constante-de-test-a-0123456789abcdef';

const TEST_CONSTANT_B = 'constante-de-test-b-0123456789abcdef';

$run(
	'encryption key: round trip with the salts and with WPIA_ENCRYPTION_KEY',
	static function (): void {
		$salts = new KeyCipher();
		assertSameValue( 'salts', $salts->keySource(), 'salts source' );
		assertSameValue( 'secret', $salts->decrypt( $salts->encrypt( 'secret' ) ), 'salts round trip' );

		$constant = new KeyCipher( TEST_CONSTANT_A );
		assertTrue( $constant->isAvailable(), 'constant available' );
		assertSameValue( 'constant', $constant->keySource(), 'constant source' );
		$encrypted = $constant->encrypt( 'secret' );
		assertSameValue( 'secret', $constant->decrypt( $encrypted ), 'constant round trip' );

		foreach ( array( 'salts' => $salts, 'other constant' => new KeyCipher( TEST_CONSTANT_B ) ) as $name => $other ) {
			try {
				$other->decrypt( $encrypted );
				throw new LogicException( $name . ' must not decrypt a value encrypted with the constant' );
			} catch ( RuntimeException $exception ) {
				assertSameValue( 'The stored secret cannot be decrypted.', $exception->getMessage(), $name . ' error' );
			}
		}
	}
);

$run(
	'encryption key: without the constant, existing values and HMACs are unchanged',
	static function (): void {
		// Valeurs produites par le code d'avant 010, avec les sels factices des tests.
		$cipher = new KeyCipher();
		assertSameValue( 'cle-api-existante', $cipher->decrypt( 'wpia:v1:AQEBAQEBAQEBAQEBu9WsIy7PGIW40hrmhKtY9p6DpjnLXEqEGqTdV/ZZBN4w' ), 'legacy API key' );
		assertSameValue( '6e95c9f31fadae480158be8267220b1e2eed4613a350509137c075fdf8e1c010', bin2hex( $cipher->derive( WPIA\Service\Document\KeywordNormalizer::KEY_CONTEXT ) ), 'keyword HMAC key' );
		assertSameValue( 'ip:95fd9b05c8e871e59594fcd5825c221a9a2927c592fbc1b643b72ae77c270874', ( new VisitorIdentity( $cipher ) )->forIp( '203.0.113.7' ), 'IP HMAC' );
		assertTrue( ( new VisitorIdentity( new KeyCipher( TEST_CONSTANT_A ) ) )->forIp( '203.0.113.7' ) !== ( new VisitorIdentity( $cipher ) )->forIp( '203.0.113.7' ), 'the constant changes the IP HMAC' );
	}
);

$run(
	'encryption key: a constant shorter than 32 characters disables encryption, without falling back to the salts',
	static function (): void {
		foreach ( array( '', 'trop-courte' ) as $value ) {
			$cipher = new KeyCipher( $value );
			assertTrue( ! $cipher->isAvailable(), 'unavailable: ' . $value );
			assertTrue( $cipher->hasInvalidConstant(), 'invalid constant: ' . $value );
			assertSameValue( 'constant', $cipher->keySource(), 'still reported as the constant' );
			foreach ( array( 'encrypt', 'derive' ) as $method ) {
				try {
					$cipher->$method( 'secret' );
					throw new LogicException( $method . ' must refuse an invalid constant' );
				} catch ( RuntimeException $exception ) {
					assertSameValue( 'OpenSSL or the encryption key is unavailable.', $exception->getMessage(), $method . ' error' );
				}
			}
			assertSameValue( '', ( new VisitorIdentity( $cipher ) )->forIp( '203.0.113.7' ), 'no IP identifier without a key' );
		}
		assertTrue( ! ( new KeyCipher() )->hasInvalidConstant() && ! ( new KeyCipher( TEST_CONSTANT_A ) )->hasInvalidConstant(), 'valid configurations' );
	}
);

$run(
	'key fingerprint: recorded on first use, then reports a key change',
	static function (): void {
		unset( $GLOBALS['wpia_options'][ WPIA\Service\Securite\KeyFingerprint::OPTION ] );
		$a = new WPIA\Service\Securite\KeyFingerprint( new KeyCipher( TEST_CONSTANT_A ) );
		assertSameValue( 'new', $a->status(), 'nothing recorded yet' );
		assertSameValue( 'ok', $a->check(), 'first use records the fingerprint' );
		$stored = $GLOBALS['wpia_options'][ WPIA\Service\Securite\KeyFingerprint::OPTION ];
		assertTrue( 1 === preg_match( '/^[0-9a-f]{64}$/', $stored ), 'SHA-256 hex fingerprint' );
		assertTrue( ! str_contains( $stored, TEST_CONSTANT_A ) && $stored !== bin2hex( ( new KeyCipher( TEST_CONSTANT_A ) )->derive( 'wpia-api-secret-v1' ) ), 'neither the key nor the encryption key is stored' );
		assertSameValue( 'ok', $a->check(), 'same key' );

		$b = new WPIA\Service\Securite\KeyFingerprint( new KeyCipher( TEST_CONSTANT_B ) );
		assertSameValue( 'changed', $b->check(), 'other constant' );
		assertSameValue( 'changed', ( new WPIA\Service\Securite\KeyFingerprint( new KeyCipher() ) )->check(), 'switching back to the salts is a change too' );
		assertSameValue( 'changed', $b->check(), 'check() does not overwrite a recorded fingerprint' );
		assertTrue( $b->record(), 'acknowledged' );
		assertSameValue( 'ok', $b->check(), 'new reference' );

		$short = new WPIA\Service\Securite\KeyFingerprint( new KeyCipher( 'trop-courte' ) );
		assertSameValue( 'unavailable', $short->check(), 'invalid constant' );
		assertTrue( ! $short->record(), 'nothing recorded without a key' );
		unset( $GLOBALS['wpia_options'][ WPIA\Service\Securite\KeyFingerprint::OPTION ] );
	}
);

$run(
	'context builder: a section encrypted with a previous key is skipped and logged without its content',
	static function (): void {
		$keywords = new WPIA\Service\Document\KeywordNormalizer( 'test-key' );
		$new_key  = new KeyCipher( TEST_CONSTANT_B );
		$sections = new ContextSections( new wpdb() );
		$texts    = array(
			array( new KeyCipher( TEST_CONSTANT_A ), 'Ancien', 'Contenu chiffré avec l’ancienne clé.' ),
			array( $new_key, 'Nouveau', 'Contenu chiffré avec la nouvelle clé.' ),
		);
		foreach ( $texts as $i => list( $cipher, $title, $text ) ) {
			$sections->rows[] = array(
				'id'          => $i + 1,
				'document_id' => 1,
				'designation' => 'Doc',
				'role'        => 'complet',
				'titre'       => $title,
				'contenu'     => $cipher->encrypt( $text ),
				'tokens'      => WPIA\Service\Document\MarkdownSectionizer::tokens( $text ),
				'mots_cles'   => $keywords->serialiser( $title . "\n" . $text ),
			);
		}

		$log      = sys_get_temp_dir() . '/wpia-test-' . bin2hex( random_bytes( 6 ) ) . '.log';
		$previous = ini_set( 'error_log', $log );
		try {
			$r = ( new WPIA\Service\Document\ContextBuilder( $sections, $new_key, $keywords ) )->construire( 1, 'contenu', 6000 );
		} finally {
			ini_set( 'error_log', (string) $previous );
			$logged = (string) @file_get_contents( $log );
			@unlink( $log );
		}

		assertTrue( str_contains( $r['complet'], 'nouvelle clé' ), 'readable section kept' );
		assertTrue( ! str_contains( $r['complet'], 'ancienne clé' ), 'unreadable section skipped' );
		assertTrue( str_contains( $logged, 'WPIA: unable to read the section 1.' ), 'failure logged: ' . $logged );
		assertTrue( ! str_contains( $logged, 'ancienne' ), 'no content in the log' );
	}
);

$run(
	'usage: without an encryption key, an anonymous visitor is refused (503) instead of escaping the visitor quota',
	static function (): void {
		limitSettings();
		$GLOBALS['wpdb']->rows = serviceRows( 'ollama', '' );
		$GLOBALS['wpia_options']['wpia_active_configuration'] = array( 'provider_type' => 'ollama', 'provider_id' => 1, 'account_id' => 1, 'chatbot_id' => 1 );
		$calls = 0;
		$GLOBALS['wpia_http_callback'] = static function () use ( &$calls ): array {
			++$calls;
			return response( 200, '{"message":{"role":"assistant","content":"Bonjour."},"done":true,"done_reason":"stop"}' );
		};

		$result = service( new UnavailableCipher() )->generate( 'Bonjour', array( 'visiteur' => '' ) );
		assertSameValue( 'wpia_usage_unavailable', $result->get_error_code(), 'refused' );
		assertSameValue( 503, $result->get_error_data()['status'], 'service unavailable' );
		assertSameValue( 0, $calls, 'provider not called' );

		service( new UnavailableCipher() )->generate( 'Bonjour', array( 'visiteur' => 'u:1' ) );
		assertSameValue( 1, $calls, 'a logged-in user keeps a quota identity' );
		service( new TestCipher() )->generate( 'Bonjour', array( 'visiteur' => '' ) );
		assertSameValue( 2, $calls, 'no IP (CLI) with a valid key is unchanged' );
	}
);

$run(
	'security page: the key origin says when the configured source is unusable',
	static function (): void {
		$label = array( WPIA\Admin\AdminController::class, 'keyOriginLabel' );
		assertSameValue( 'Constante WPIA_ENCRYPTION_KEY (wp-config.php)', $label( new KeyCipher( TEST_CONSTANT_A ) ), 'valid constant' );
		assertTrue( str_contains( $label( new KeyCipher( 'trop-courte' ) ), 'inutilisable' ), 'short constant' );
		assertSameValue( 'Sels WordPress AUTH_KEY et SECURE_AUTH_KEY', $label( new KeyCipher() ), 'valid salts' );
		assertTrue( str_contains( $label( new SaltlessCipher() ), 'inutilisables' ), 'unusable salts' );
	}
);
