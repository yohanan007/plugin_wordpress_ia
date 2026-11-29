<?php
/**
 * Désinstallation (Uninstaller, UninstallSettings), issue 010.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

/** Dossier temporaire propre au test, supprimé par removeFixture(). */
function uploadFixture(): string {
	$dir = sys_get_temp_dir() . '/wpia-uninstall-' . bin2hex( random_bytes( 6 ) );
	mkdir( $dir, 0700, true );
	return $dir;
}

function privateFixture( string $basedir ): string {
	$dir = $basedir . '/wpia-private';
	mkdir( $dir . '/sous-dossier', 0700, true );
	file_put_contents( $dir . '/document.wpia', 'chiffré' );
	file_put_contents( $dir . '/.htaccess', 'Require all denied' );
	file_put_contents( $dir . '/sous-dossier/autre.wpia', 'chiffré' );
	return $dir;
}

function removeFixture( string $path ): void {
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );
		return;
	}
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $entry ) {
		removeFixture( $path . '/' . $entry );
	}
	rmdir( $path );
}

/**
 * Lance $test sur un faux WordPress (multisite si plusieurs sites), puis remet
 * l'environnement global en état et supprime les dossiers temporaires.
 *
 * @param array<int, array<string, mixed>> $sites options de chaque site
 */
function withUninstallFixture( array $sites, callable $test ): void {
	$saved = array( $GLOBALS['wpdb'], $GLOBALS['wpia_options'] );
	$wpdb  = new UninstallWpdb();
	$dirs  = array();
	$GLOBALS['wpdb']              = $wpdb;
	$GLOBALS['wpia_multisite']    = count( $sites ) > 1;
	$GLOBALS['wpia_sites']        = $sites;
	$GLOBALS['wpia_blog_id']      = 1;
	$GLOBALS['wpia_blog_stack']   = array();
	$GLOBALS['wpia_options']      = $sites[1];
	$GLOBALS['wpia_cleared_hooks'] = $GLOBALS['wpia_deleted_options'] = $GLOBALS['wpia_deleted_transients'] = array();
	foreach ( $sites as $id => $options ) {
		$dirs[ $id ]                              = uploadFixture();
		$GLOBALS['wpia_upload_basedir'][ $id ]    = $dirs[ $id ];
		$wpdb->optionNames[ $id ]                 = array_keys( $options );
	}
	try {
		$test( $wpdb, $dirs );
	} finally {
		array_map( 'removeFixture', $dirs );
		list( $GLOBALS['wpdb'], $GLOBALS['wpia_options'] ) = $saved;
		unset( $GLOBALS['wpia_multisite'], $GLOBALS['wpia_sites'], $GLOBALS['wpia_blog_id'], $GLOBALS['wpia_upload_basedir'] );
	}
}

function uninstallOptions( int $delete ): array {
	return array(
		'wpia_uninstall_settings'            => array( 'delete_data_on_uninstall' => $delete ),
		'wpia_db_version'                    => '1.5.0',
		'_transient_wpia_burst_abc'          => 1,
		'_transient_timeout_wpia_burst_abc'  => 123,
		'wpiax_autre_plugin'                 => 1,
		'autre_wpia_option'                  => 1,
		'wpia_option_d_un_autre_plugin'      => 1,
		'_transient_wpia_cache_d_un_autre'   => 1,
	);
}

$run(
	'uninstall: data deletion is off by default and saved from a checkbox',
	static function (): void {
		$settings = WPIA\Admin\UninstallSettings::class;
		assertTrue( ! array_key_exists( $settings::OPTION_NAME, $GLOBALS['wpia_options'] ), 'nothing saved yet' );
		assertTrue( ! $settings::deleteDataOnUninstall(), 'off by default' );
		assertTrue( ! array_key_exists( 'delete_data_on_uninstall', WPIA\Admin\AdminSettings::defaults() ), 'not part of the admin settings' );
		assertSameValue( 1, $settings::sanitize( array( 'delete_data_on_uninstall' => '1' ) )['delete_data_on_uninstall'], 'checked' );

		$GLOBALS['wpia_options'][ $settings::OPTION_NAME ] = array( 'delete_data_on_uninstall' => 1 );
		assertTrue( $settings::deleteDataOnUninstall(), 'saved value read' );
		// Case décochée : WordPress n'envoie rien et passe null au filtre.
		assertSameValue( 0, $settings::sanitize( null )['delete_data_on_uninstall'], 'unchecked' );
		$GLOBALS['wpia_settings_errors'] = array();
		assertSameValue( 1, $settings::sanitize( array( 'delete_data_on_uninstall' => 'oui' ) )['delete_data_on_uninstall'], 'invalid value keeps the current one' );
		assertSameValue( 'wpia_invalid_delete_data_on_uninstall', $GLOBALS['wpia_settings_errors'][0]['code'] ?? '', 'invalid value reported' );
		unset( $GLOBALS['wpia_options'][ $settings::OPTION_NAME ] );
	}
);

$run(
	'uninstall: option off, data is kept and only the cron jobs are removed',
	static function (): void {
		withUninstallFixture(
			array( 1 => uninstallOptions( 0 ) ),
			static function ( UninstallWpdb $wpdb, array $dirs ): void {
				$wpdb->tables = array( 'wp_wpia_chatbot', 'wp_wpia_log' );
				$private      = privateFixture( $dirs[1] );
				WPIA\Infrastructure\Uninstaller::uninstall();
				assertSameValue( array( '1:wpia_purge_logs', '1:wpia_purge_usage' ), $GLOBALS['wpia_cleared_hooks'], 'cron jobs removed' );
				assertSameValue( array( 'wp_wpia_chatbot', 'wp_wpia_log' ), $wpdb->tables, 'tables kept' );
				assertSameValue( array(), $GLOBALS['wpia_deleted_options'], 'options kept' );
				assertTrue( is_file( $private . '/document.wpia' ), 'documents kept' );
			}
		);
	}
);

$run(
	'uninstall: option on, plugin tables, options, transients and documents are deleted, nothing else',
	static function (): void {
		withUninstallFixture(
			array( 1 => uninstallOptions( 1 ) ),
			static function ( UninstallWpdb $wpdb, array $dirs ): void {
				$wpdb->tables = array( 'wp_wpia_chatbot', 'wp_wpia_limite_utilisation_old_110', 'wp_wpiax_autre', 'wp_2_wpia_chatbot', 'wp_posts' );
				privateFixture( $dirs[1] );
				file_put_contents( $dirs[1] . '/photo.jpg', 'media' );
				WPIA\Infrastructure\Uninstaller::uninstall();
				assertSameValue( array( 'wp_wpiax_autre', 'wp_2_wpia_chatbot', 'wp_posts' ), $wpdb->tables, 'only this site\'s wpia_ tables dropped' );
				assertSameValue( array( '1:wpia_burst_abc' ), $GLOBALS['wpia_deleted_transients'], 'burst transients deleted' );
				assertSameValue( array( 'wpiax_autre_plugin', 'autre_wpia_option', 'wpia_option_d_un_autre_plugin', '_transient_wpia_cache_d_un_autre' ), $wpdb->optionNames[1], 'only the plugin\'s own options deleted' );
				foreach ( WPIA\Infrastructure\Uninstaller::OPTIONS as $option ) {
					assertTrue( in_array( '1:' . $option, $GLOBALS['wpia_deleted_options'], true ), 'option deleted: ' . $option );
				}
				assertTrue( ! file_exists( $dirs[1] . '/wpia-private' ), 'private directory deleted' );
				assertTrue( is_file( $dirs[1] . '/photo.jpg' ), 'other uploads kept' );
				assertSameValue( 2, count( $GLOBALS['wpia_cleared_hooks'] ), 'cron jobs removed' );
			}
		);
	}
);

$run(
	'uninstall: the document directory is deleted without following symbolic links',
	static function (): void {
		withUninstallFixture(
			array( 1 => uninstallOptions( 1 ) ),
			static function ( UninstallWpdb $wpdb, array $dirs ): void {
				$outside = uploadFixture();
				try {
					file_put_contents( $outside . '/precieux.txt', 'à garder' );
					$private = privateFixture( $dirs[1] );
					symlink( $outside, $private . '/lien-dossier' );
					symlink( $outside . '/precieux.txt', $private . '/lien-fichier' );
					assertTrue( WPIA\Infrastructure\Uninstaller::deletePrivateDirectory(), 'deleted' );
					assertTrue( ! file_exists( $private ) && ! is_link( $private . '/lien-dossier' ), 'directory and links removed' );
					assertTrue( is_file( $outside . '/precieux.txt' ), 'link targets untouched' );

					symlink( $outside, $private );
					$log      = sys_get_temp_dir() . '/wpia-test-' . bin2hex( random_bytes( 6 ) ) . '.log';
					$previous = ini_set( 'error_log', $log );
					try {
						assertTrue( ! WPIA\Infrastructure\Uninstaller::deletePrivateDirectory(), 'a linked root directory is refused' );
					} finally {
						ini_set( 'error_log', (string) $previous );
						@unlink( $log );
					}
					assertTrue( is_link( $private ) && is_file( $outside . '/precieux.txt' ), 'linked root and its target untouched' );
				} finally {
					removeFixture( $outside );
				}
			}
		);
	}
);

$run(
	'uninstall: multisite cleans each site according to its own setting',
	static function (): void {
		withUninstallFixture(
			array( 1 => uninstallOptions( 0 ), 2 => uninstallOptions( 1 ) ),
			static function ( UninstallWpdb $wpdb, array $dirs ): void {
				$wpdb->tables = array( 'wp_wpia_chatbot', 'wp_2_wpia_chatbot', 'wp_2_wpia_log' );
				privateFixture( $dirs[1] );
				privateFixture( $dirs[2] );
				WPIA\Infrastructure\Uninstaller::uninstall();
				assertSameValue( array( 'wp_wpia_chatbot' ), $wpdb->tables, 'site 2 tables dropped, site 1 kept' );
				assertTrue( is_file( $dirs[1] . '/wpia-private/document.wpia' ), 'site 1 documents kept' );
				assertTrue( ! file_exists( $dirs[2] . '/wpia-private' ), 'site 2 documents deleted' );
				assertSameValue( array( '1:wpia_purge_logs', '1:wpia_purge_usage', '2:wpia_purge_logs', '2:wpia_purge_usage' ), $GLOBALS['wpia_cleared_hooks'], 'cron jobs removed on every site' );
				assertTrue( ! array_filter( $GLOBALS['wpia_deleted_options'], static fn( string $o ): bool => str_starts_with( $o, '1:' ) ), 'site 1 options kept' );
				assertSameValue( 1, get_current_blog_id(), 'current site restored' );
				assertSameValue( 'wp_', $wpdb->prefix, 'prefix restored' );
			}
		);
	}
);

$run(
	'uninstall: deleting a network site drops its plugin tables and documents',
	static function (): void {
		withUninstallFixture(
			array( 1 => uninstallOptions( 0 ), 2 => uninstallOptions( 0 ) ),
			static function ( UninstallWpdb $wpdb, array $dirs ): void {
				$wpdb->tables = array( 'wp_wpia_chatbot', 'wp_2_wpia_chatbot', 'wp_2_wpia_log', 'wp_2_posts' );
				privateFixture( $dirs[1] );
				privateFixture( $dirs[2] );
				assertSameValue(
					array( 'posts' => 'wp_2_posts', 0 => 'wp_2_wpia_chatbot', 1 => 'wp_2_wpia_log' ),
					WPIA\Infrastructure\Uninstaller::filterDropTables( array( 'posts' => 'wp_2_posts' ), 2 ),
					'site 2 tables added'
				);
				WPIA\Infrastructure\Uninstaller::onUninitializeSite( (object) array( 'blog_id' => '2' ) );
				assertTrue( ! file_exists( $dirs[2] . '/wpia-private' ), 'site 2 documents deleted' );
				assertTrue( is_file( $dirs[1] . '/wpia-private/document.wpia' ), 'site 1 documents kept' );
				assertSameValue( 1, get_current_blog_id(), 'current site restored' );
			}
		);
	}
);

/*
 * Corrections de revue (issue 010).
 */

$run(
	'uninstall setting: the second sanitize pass of add_option() keeps the checked value',
	static function (): void {
		$settings = WPIA\Admin\UninstallSettings::class;
		unset( $GLOBALS['wpia_options'][ $settings::OPTION_NAME ] );
		// Premier enregistrement : update_option() -> add_option() rappelle sanitize() sur la valeur nettoyée.
		assertSameValue( 1, $settings::sanitize( $settings::sanitize( array( 'delete_data_on_uninstall' => '1' ) ) )['delete_data_on_uninstall'], 'checked survives' );
		assertSameValue( 0, $settings::sanitize( $settings::sanitize( null ) )['delete_data_on_uninstall'], 'unchecked survives' );
	}
);

$run(
	'uninstall: every wpia_ option read or written in src/ is in the uninstall list',
	static function (): void {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( WPIA_TESTS_DIR ) . '/src', FilesystemIterator::SKIP_DOTS ) );
		$found = array();
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			preg_match_all( "/(?:get|update|add)_option\(\s*'(wpia_[a-z0-9_]+)'/", (string) file_get_contents( $file->getPathname() ), $m );
			preg_match_all( "/const\s+[A-Z_]*OPTION[A-Z_]*\s*=\s*'(wpia_[a-z0-9_]+)'/", (string) file_get_contents( $file->getPathname() ), $c );
			$found = array_merge( $found, $m[1], $c[1] );
		}
		$found = array_values( array_unique( $found ) );
		assertTrue( count( $found ) >= 8, 'scan finds the plugin options' );
		$missing = array_diff( $found, WPIA\Infrastructure\Uninstaller::OPTIONS );
		assertSameValue( array(), array_values( $missing ), 'options missing from Uninstaller::OPTIONS' );
	}
);
