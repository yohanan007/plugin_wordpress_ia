<?php

namespace WPIA\Infrastructure;

use WPIA\Admin\AdminController;
use WPIA\Admin\AdminSettings;
use WPIA\Admin\UninstallSettings;
use WPIA\Front\PublicChatController;
use WPIA\Service\Document\DocumentStorage;
use WPIA\Service\LogRetentionManager;
use WPIA\Service\Securite\KeyFingerprint;
use WPIA\Service\Usage\UsageLimiter;
use WPIA\Service\Usage\UsageRetentionManager;

/**
 * Nettoyage à la désinstallation du plugin et à la suppression d'un site du réseau.
 *
 * Les tâches cron sont toujours retirées. Les données (tables, options,
 * transients, documents chiffrés) ne sont supprimées que si l'admin du site a
 * activé « delete_data_on_uninstall » : le réglage est propre à chaque site.
 */
final class Uninstaller {
	/**
	 * Options créées par le plugin. Liste explicite plutôt qu'un motif `wpia_%`,
	 * qui effacerait aussi l'option d'un autre plugin utilisant le même préfixe.
	 * Toute nouvelle option doit être ajoutée ici : un test de tests/run.php le vérifie.
	 */
	public const OPTIONS = array(
		AdminSettings::OPTION_NAME,
		UninstallSettings::OPTION_NAME,
		AdminController::CONFIG_OPTION,
		'wpia_db_version',
		'wpia_api_test_result',
		'wpia_provider_type', // Ancienne option, encore lue en repli.
		UsageLimiter::ALERT_OPTION,
		KeyFingerprint::OPTION,
	);

	/** Tâches cron du plugin. */
	private const CRON_HOOKS = array(
		LogRetentionManager::HOOK,
		UsageRetentionManager::HOOK,
	);

	/**
	 * Point d'entrée de uninstall.php : chaque site du réseau, ou le site seul.
	 */
	public static function uninstall(): void {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			self::cleanSite();
			return;
		}

		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				self::cleanSite();
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Nettoie le site courant selon son propre réglage, lu avant toute suppression.
	 */
	public static function cleanSite(): void {
		$delete_data = UninstallSettings::deleteDataOnUninstall();

		foreach ( self::CRON_HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}

		if ( ! $delete_data ) {
			return;
		}

		global $wpdb;
		foreach ( self::tableNames( $wpdb->prefix ) as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . $table . '`' );
		}
		self::deletePrivateDirectory();
		// Les options en dernier : elles contiennent le réglage lu plus haut.
		self::deleteOptions();
	}

	/**
	 * Tables du plugin pour un préfixe donné, y compris les sauvegardes de
	 * migration (par exemple wpia_limite_utilisation_old_110).
	 *
	 * @return array<int, string>
	 */
	public static function tableNames( string $prefix ): array {
		global $wpdb;
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix . 'wpia_' ) . '%' ) );

		// Un nom de table ne peut pas être passé à prepare() : on n'accepte que
		// les caractères d'un identifiant simple.
		return array_values(
			array_filter(
				is_array( $tables ) ? $tables : array(),
				static fn( $table ): bool => is_string( $table ) && 1 === preg_match( '/^[A-Za-z0-9_$]+$/', $table )
			)
		);
	}

	/**
	 * Supprime le dossier des documents du site courant, sans jamais suivre un
	 * lien symbolique ni sortir du dossier d'uploads.
	 */
	public static function deletePrivateDirectory(): bool {
		$uploads = wp_upload_dir( null, false, true );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return false;
		}

		$directory = rtrim( (string) $uploads['basedir'], '/\\' ) . '/' . DocumentStorage::DIRECTORY;
		if ( is_link( $directory ) ) {
			error_log( 'WPIA: the private document directory is a symbolic link and was not deleted.' );
			return false;
		}
		if ( ! is_dir( $directory ) ) {
			return true;
		}

		$base = realpath( (string) $uploads['basedir'] );
		$real = realpath( $directory );
		if ( false === $base || false === $real || ! str_starts_with( $real, rtrim( $base, '/\\' ) . DIRECTORY_SEPARATOR ) ) {
			error_log( 'WPIA: the private document directory resolves outside the upload directory and was not deleted.' );
			return false;
		}

		return self::removeTree( $directory );
	}

	/**
	 * Filtre wpmu_drop_tables : ajoute les tables du plugin du site supprimé.
	 *
	 * @param array<int|string, string> $tables
	 * @return array<int|string, string>
	 */
	public static function filterDropTables( $tables, $site_id = 0 ): array {
		global $wpdb;
		$tables = is_array( $tables ) ? $tables : array();

		foreach ( self::tableNames( $wpdb->get_blog_prefix( (int) $site_id ) ) as $table ) {
			if ( ! in_array( $table, $tables, true ) ) {
				$tables[] = $table;
			}
		}

		return $tables;
	}

	/**
	 * Hook wp_uninitialize_site : supprime le dossier des documents du site
	 * retiré du réseau, quel que soit son réglage de désinstallation.
	 *
	 * @param \WP_Site|mixed $site
	 */
	public static function onUninitializeSite( $site ): void {
		if ( ! is_object( $site ) || empty( $site->blog_id ) ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );
		try {
			self::deletePrivateDirectory();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Options du plugin (liste OPTIONS) et transients d'anti-rafale, dont le nom
	 * est variable. delete_option() et delete_transient() vident aussi le cache
	 * objet ; avec un cache persistant, les transients absents de la table
	 * expirent d'eux-mêmes.
	 */
	private static function deleteOptions(): void {
		global $wpdb;
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . PublicChatController::BURST_PREFIX ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . PublicChatController::BURST_PREFIX ) . '%'
			)
		);

		foreach ( is_array( $names ) ? $names : array() as $name ) {
			$name = (string) $name;
			if ( str_starts_with( $name, '_transient_timeout_' ) ) {
				// Expiration orpheline, sans valeur associée.
				delete_option( $name );
			} else {
				delete_transient( substr( $name, strlen( '_transient_' ) ) );
			}
		}

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
	}

	private static function removeTree( string $path ): bool {
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			return unlink( $path );
		}

		$entries = scandir( $path );
		if ( false === $entries ) {
			return false;
		}

		$removed = true;
		foreach ( $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$removed = self::removeTree( $path . '/' . $entry ) && $removed;
			}
		}

		return $removed && rmdir( $path );
	}
}
