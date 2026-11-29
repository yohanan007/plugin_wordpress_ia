<?php
/**
 * Texte proposé pour la politique de confidentialité, issue 010.
 *
 * Chargé par tests/run.php, qui fournit $run et un TestCipher neuf dans $cipher.
 */

declare(strict_types=1);

$run(
	'privacy policy: the suggested text describes the data and the configured retention',
	static function (): void {
		$saved = $GLOBALS['wpia_options']['wpia_admin_settings'] ?? null;
		try {
			$GLOBALS['wpia_options']['wpia_admin_settings'] = array( 'usage_retention_days' => 30, 'log_retention' => 'monthly' );
			$policy = new WPIA\Service\PrivacyPolicy();
			$policy->addPolicyContent();
			$text = $GLOBALS['wpia_privacy_content']['IA Chatbot'] ?? '';
			foreach ( array( 'fournisseur d’intelligence artificielle', 'stockage de session', 'stockage local', 'wpia_session', 'empreinte de votre adresse IP', 'après 30 jours', 'conservés un mois', 'multisite' ) as $expected ) {
				assertTrue( str_contains( $text, esc_html( $expected ) ), 'policy mentions: ' . $expected );
			}
			assertTrue( str_contains( $text, 'class="privacy-policy-tutorial"' ), 'tutorial note for the admin' );

			$GLOBALS['wpia_options']['wpia_admin_settings'] = array( 'log_retention' => 'never' );
			$text = $policy->content();
			assertTrue( str_contains( $text, 'après 7 jours' ), 'default usage retention' );
			assertTrue( str_contains( $text, 'sans limite de durée' ), 'logs never purged' );
		} finally {
			$GLOBALS['wpia_options']['wpia_admin_settings'] = $saved;
			unset( $GLOBALS['wpia_privacy_content'] );
		}
	}
);
