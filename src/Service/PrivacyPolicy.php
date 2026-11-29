<?php

namespace WPIA\Service;

use WPIA\Admin\AdminSettings;

/**
 * Texte proposé pour la politique de confidentialité du site (Réglages >
 * Confidentialité > Guide de la politique). Il décrit les données réellement
 * traitées par le plugin et reprend les durées configurées sur le site.
 *
 * Pas d'exportateur ni d'effaceur RGPD pour l'instant : aucun message n'est
 * stocké côté serveur, et les seules données reliées à un compte (compteurs
 * « u:<id> ») sont purgées par la rétention des compteurs (voir issue 0004).
 */
class PrivacyPolicy {
	public function register(): void {
		add_action( 'admin_init', array( $this, 'addPolicyContent' ) );
	}

	public function addPolicyContent(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content( __( 'IA Chatbot', 'plugin-wordpress-ia' ), wp_kses_post( $this->content() ) );
	}

	public function content(): string {
		$settings = AdminSettings::get();
		$usage    = (int) $settings['usage_retention_days'];
		$logs     = array(
			'weekly'  => __( 'une semaine', 'plugin-wordpress-ia' ),
			'monthly' => __( 'un mois', 'plugin-wordpress-ia' ),
			'never'   => __( 'sans limite de durée (aucune suppression automatique n’est configurée)', 'plugin-wordpress-ia' ),
		);
		$log_text = $logs[ (string) $settings['log_retention'] ] ?? $logs['weekly'];

		$paragraphs = array(
			'<p class="privacy-policy-tutorial">' . esc_html__( 'Ce texte décrit le chatbot du plugin IA Chatbot avec les réglages actuels de ce site. Indiquez le nom du fournisseur IA que vous utilisez et le lien vers sa politique de confidentialité, et mettez le texte à jour si vous modifiez les durées de conservation. Sur un réseau multisite, chaque site a ses propres réglages et données.', 'plugin-wordpress-ia' ) . '</p>',
			'<strong class="privacy-policy-tutorial">' . esc_html__( 'Texte suggéré :', 'plugin-wordpress-ia' ) . '</strong>',
			'<p>' . esc_html__( 'Les messages que vous écrivez dans le chatbot sont envoyés à notre fournisseur d’intelligence artificielle pour produire une réponse, avec, selon les réglages, les échanges précédents de la même conversation. Ce fournisseur les traite selon sa propre politique de confidentialité. N’y saisissez pas d’informations sensibles. Aucun identifiant (nom, adresse e-mail, adresse IP) n’accompagne ces messages.', 'plugin-wordpress-ia' ) . '</p>',
			'<p>' . esc_html__( 'Notre site ne conserve pas vos messages. L’historique de la conversation est gardé dans le stockage de session de votre navigateur et disparaît à la fermeture de l’onglet. Si vous atteignez la limite de messages du jour, la date est gardée dans le stockage local de votre navigateur pour afficher l’avertissement.', 'plugin-wordpress-ia' ) . '</p>',
			'<p>' . esc_html__( 'Le chatbot dépose un cookie de session, wpia_session, qui contient un identifiant aléatoire et expire à la fermeture du navigateur. Il sert uniquement à compter l’utilisation d’une conversation. Notre serveur n’en conserve qu’une empreinte.', 'plugin-wordpress-ia' ) . '</p>',
			'<p>' . esc_html(
				sprintf(
					/* translators: %d: nombre de jours de conservation des compteurs d'usage. */
					__( 'Pour limiter l’usage du chatbot, nous comptons les messages et la consommation de chaque visiteur. Si vous êtes connecté, le compteur est associé à votre identifiant de compte. Sinon, il est associé à une empreinte de votre adresse IP calculée avec une clé secrète : l’adresse elle-même n’est jamais enregistrée. Ces compteurs sont supprimés après %d jours sans utilisation.', 'plugin-wordpress-ia' ),
					$usage
				)
			) . '</p>',
			'<p>' . esc_html(
				sprintf(
					/* translators: %s: durée de conservation des journaux. */
					__( 'Le plugin tient des journaux techniques (erreurs, consommation, contrôles de sécurité) qui ne contiennent ni vos messages ni votre adresse IP. Ils sont conservés %s.', 'plugin-wordpress-ia' ),
					$log_text
				)
			) . '</p>',
		);

		return implode( "\n", $paragraphs );
	}
}
