<?php
/**
 * Désinstallation du plugin (appelé par WordPress à la suppression du plugin).
 *
 * Les tâches cron sont toujours retirées ; les données ne sont supprimées que sur
 * les sites où « Supprimer toutes les données à la désinstallation » est activé.
 * Voir WPIA\Infrastructure\Uninstaller.
 *
 * @package WPIA
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Sans vendor/ (installation incomplète), un chargeur minimal suffit : il ne
// résout que des classes du plugin, à partir de leur nom et jamais d'une entrée utilisateur.
if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
} else {
	spl_autoload_register(
		static function ( string $class ): void {
			$prefix = 'WPIA\\';
			if ( ! str_starts_with( $class, $prefix ) ) {
				return;
			}

			$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	);
}

WPIA\Infrastructure\Uninstaller::uninstall();
