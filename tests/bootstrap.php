<?php
/**
 * Environnement des tests, sans WordPress : constantes, autoload, fausses
 * fonctions WordPress, doublures et aides. Chargé par tests/run.php.
 */

declare(strict_types=1);

define( 'WPIA_TESTS_DIR', __DIR__ );

define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
// Sels factices (aucune valeur réelle) : SecretCipher exige 32 caractères minimum.
define( 'AUTH_KEY', 'test-auth-key-for-unit-tests-only-000' );
define( 'SECURE_AUTH_KEY', 'test-secure-auth-key-for-unit-tests-only' );

// Classes du plugin (WPIA\…) et doublures de tests/Doubles (une classe globale par fichier).
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'WPIA\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		} elseif ( preg_match( '/^\w+$/', $class ) ) {
			$file = __DIR__ . '/Doubles/' . $class . '.php';
		} else {
			return;
		}

		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

require __DIR__ . '/Support/wordpress.php';
require __DIR__ . '/Support/assertions.php';
require __DIR__ . '/Support/fixtures.php';
require __DIR__ . '/InMemoryUsageStore.php';

/**
 * Remet l'état global à sa valeur de départ. Appelé avant chaque fichier de
 * tests : un fichier ne dépend jamais de ce qu'un autre a laissé.
 */
function resetTestState(): void {
	foreach ( array_keys( $GLOBALS ) as $key ) {
		if ( str_starts_with( (string) $key, 'wpia_' ) ) {
			unset( $GLOBALS[ $key ] );
		}
	}

	$GLOBALS['wpdb']         = new wpdb();
	$GLOBALS['wpia_options'] = array(
		'wpia_admin_settings' => array(
			'max_tokens_request' => 64,
			'api_timeout'        => 17,
		),
	);
}
