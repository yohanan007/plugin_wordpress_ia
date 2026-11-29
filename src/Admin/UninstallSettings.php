<?php

namespace WPIA\Admin;

/**
 * Réglages de désinstallation, propres à chaque site (issue 010).
 *
 * Option distincte de wpia_admin_settings, enregistrée dans le même groupe :
 * elle est saisie dans le même formulaire que les limites, et lue par
 * WPIA\Infrastructure\Uninstaller avant toute suppression.
 */
class UninstallSettings {
	public const OPTION_NAME = 'wpia_uninstall_settings';

	/**
	 * @return array<string, int>
	 */
	public static function defaults(): array {
		return array(
			// Désactivé par défaut : une suppression accidentelle est irréversible.
			'delete_data_on_uninstall' => 0,
		);
	}

	/**
	 * @return array<string, int>
	 */
	public static function get(): array {
		$saved = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return array_merge( self::defaults(), $saved );
	}

	public static function deleteDataOnUninstall(): bool {
		return ! empty( self::get()['delete_data_on_uninstall'] );
	}

	/**
	 * Une case décochée n'est pas envoyée : WordPress passe alors null, qui vaut
	 * « désactivé ». Le double passage du premier enregistrement est géré par
	 * AdminSettings::checkbox().
	 *
	 * @param mixed $input
	 * @return array<string, int>
	 */
	public static function sanitize( $input ): array {
		$current = self::get();
		$input   = is_array( $input ) ? $input : array();

		$delete_data = AdminSettings::checkbox( $input, 'delete_data_on_uninstall' );
		if ( null !== $delete_data ) {
			$current['delete_data_on_uninstall'] = $delete_data;
		} else {
			add_settings_error( self::OPTION_NAME, 'wpia_invalid_delete_data_on_uninstall', __( 'Le réglage de suppression des données est invalide.', 'plugin-wordpress-ia' ), 'error' );
		}

		return $current;
	}

	public function register(): void {
		register_setting(
			'wpia_admin_settings_group',
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);

		add_settings_section(
			'wpia_uninstall_settings',
			__( 'Désinstallation', 'plugin-wordpress-ia' ),
			'__return_false',
			'wpia_alert_settings'
		);

		add_settings_field(
			'wpia_delete_data_on_uninstall',
			__( 'Supprimer toutes les données à la désinstallation', 'plugin-wordpress-ia' ),
			array( $this, 'renderDeleteDataField' ),
			'wpia_alert_settings',
			'wpia_uninstall_settings'
		);
	}

	public function renderDeleteDataField(): void {
		$settings = self::get();
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[delete_data_on_uninstall]" value="1" <?php checked( 1, (int) $settings['delete_data_on_uninstall'] ); ?> />
			<?php esc_html_e( 'À la suppression du plugin, effacer définitivement ses tables, ses réglages et les documents importés de ce site. Action irréversible ; désactivé, les données sont conservées pour une réinstallation.', 'plugin-wordpress-ia' ); ?>
		</label>
		<?php
	}
}
