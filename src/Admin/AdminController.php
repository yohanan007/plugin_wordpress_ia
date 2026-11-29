<?php

namespace WPIA\Admin;

use InvalidArgumentException;
use RuntimeException;
use WPIA\Repository\ChatbotDocumentRepository;
use WPIA\Repository\ChatbotRepository;
use WPIA\Repository\CompteApiRepository;
use WPIA\Repository\ConversationRepository;
use WPIA\Repository\DocumentRepository;
use WPIA\Repository\DocumentSectionRepository;
use WPIA\Repository\FournisseurIARepository;
use WPIA\Repository\LimiteUtilisationRepository;
use WPIA\Repository\LogRepository;
use WPIA\Service\Ia\AIProviderCatalog;
use WPIA\Domain\ChatbotDocument;
use WPIA\Service\Document\ContextBudget;
use WPIA\Service\Document\DocumentIndexer;
use WPIA\Service\Document\DocumentStorage;
use WPIA\Service\Securite\KeyFingerprint;
use WPIA\Service\Securite\SecretCipher;
use WPIA\Service\Prompt\CadrageValidator;
use WPIA\Service\Prompt\TokenEstimator;
use WPIA\Service\Usage\UsageLimiter;

/**
 * Back-office du plugin : menus, pages d'administration et actions des formulaires.
 *
 * Plan du fichier :
 * 1. Enregistrement des hooks : register(), renderKeyNotices(), registerSettings(), registerMenus(), enqueueAssets().
 * 2. Pages (affichage seul) : renderDashboard(), renderDocuments(), renderAIConfiguration(),
 *    renderSecurity(), renderLogs(), renderAlerts().
 * 3. Enregistrement de la configuration IA : sanitizeAIConfiguration(), appelée par
 *    l'API Settings de WordPress à la soumission du formulaire « Configuration IA ».
 * 4. Actions admin-post (formulaires POST) : testAIConnection(), uploadDocument(),
 *    deleteDocument(), reindexDocument(), moveDocument(), assignDocument(), deleteLog(),
 *    acknowledgeKeyChange().
 * 5. Utilitaires privés : droits, lecture de la configuration, journalisation,
 *    redirection, messages et petits formulaires réutilisés par les pages.
 *
 * Toutes les actions suivent le même schéma : authorize() (droits), puis
 * check_admin_referer() (nonce), puis le traitement, puis redirect() vers la page
 * avec un code `wpia_notice` que renderNotice() traduit en message. redirect()
 * se termine par `exit` : un appel à redirect() arrête toujours la méthode, d'où
 * l'absence de `else` après chacun d'eux.
 *
 * La configuration active (fournisseur, compte API, chatbot) est mémorisée dans
 * l'option CONFIG_OPTION sous forme d'identifiants uniquement ; les données
 * elles-mêmes sont dans les tables wpia_fournisseur_ia, wpia_compte_api et wpia_chatbot.
 */
class AdminController {
	/** Option qui stocke les identifiants de la configuration active (jamais de secret). */
	public const CONFIG_OPTION = 'wpia_active_configuration';

	// Slugs des pages d'administration (paramètre `page` de admin.php).
	private const PAGE_DASHBOARD = 'wpia-dashboard';
	private const PAGE_DOCUMENTS = 'wpia-documents';
	private const PAGE_AI = 'wpia-ai';
	private const PAGE_SECURITY = 'wpia-security';
	private const PAGE_LOGS = 'wpia-logs';
	private const PAGE_ALERTS = 'wpia-alerts';

	/* =====================================================================
	 * 1. Enregistrement des hooks
	 * ===================================================================== */

	/**
	 * Branche le contrôleur sur WordPress. Chaque action `admin_post_<nom>` répond
	 * à un formulaire dont le champ caché `action` vaut `<nom>`.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'registerSettings' ) );
		add_action( 'admin_menu', array( $this, 'registerMenus' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueueAssets' ) );
		add_action( 'check_admin_referer', array( $this, 'logFailedNonce' ), 10, 2 );
		add_action( 'admin_post_wpia_test_ai', array( $this, 'testAIConnection' ) );
		add_action( 'admin_post_wpia_upload_document', array( $this, 'uploadDocument' ) );
		add_action( 'admin_post_wpia_delete_document', array( $this, 'deleteDocument' ) );
		add_action( 'admin_post_wpia_reindex_document', array( $this, 'reindexDocument' ) );
		add_action( 'admin_post_wpia_move_document', array( $this, 'moveDocument' ) );
		add_action( 'admin_post_wpia_assign_document', array( $this, 'assignDocument' ) );
		add_action( 'admin_post_wpia_set_document_role', array( $this, 'setDocumentRole' ) );
		add_action( 'admin_post_wpia_delete_log', array( $this, 'deleteLog' ) );
		add_action( 'admin_post_wpia_acknowledge_key_change', array( $this, 'acknowledgeKeyChange' ) );
		add_action( 'admin_notices', array( $this, 'renderKeyNotices' ) );
	}

	/**
	 * Notices globales sur la clé de chiffrement : constante invalide, ou clé
	 * différente de celle dont l'empreinte a été enregistrée. Enregistre
	 * l'empreinte à la première utilisation.
	 */
	public function renderKeyNotices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$cipher = new SecretCipher();
		if ( $cipher->hasInvalidConstant() ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'IA Chatbot : la constante WPIA_ENCRYPTION_KEY de wp-config.php fait moins de 32 caractères. Le chiffrement est désactivé : aucune clé API ne peut être enregistrée ni utilisée tant qu’elle n’est pas corrigée.', 'plugin-wordpress-ia' )
			);
			return;
		}

		if ( KeyFingerprint::STATUS_CHANGED !== ( new KeyFingerprint( $cipher ) )->check() ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'IA Chatbot : la clé de chiffrement a changé (sels WordPress ou constante WPIA_ENCRYPTION_KEY). La clé API et les documents chiffrés avec l’ancienne clé sont illisibles.', 'plugin-wordpress-ia' ),
			esc_url( admin_url( 'admin.php?page=' . self::PAGE_SECURITY ) ),
			esc_html__( 'Voir la procédure de reprise', 'plugin-wordpress-ia' )
		);
	}

	/**
	 * Journalise les échecs de nonce sur les actions du plugin (préfixe `wpia_`).
	 * WordPress arrête lui-même la requête ; ce hook ne sert qu'à garder une trace.
	 *
	 * @param string|int $action Nonce action.
	 * @param bool       $result Nonce validation result.
	 */
	public function logFailedNonce( $action, $result ): void {
		if ( ! $result && is_string( $action ) && str_starts_with( $action, 'wpia_' ) ) {
			$this->log( 'warning', 'security', 'An administration request failed nonce verification.' );
		}
	}

	/**
	 * Déclare les deux groupes de réglages : les limites et alertes (AdminSettings,
	 * avec la désinstallation d'UninstallSettings dans le même formulaire) et la
	 * configuration IA, dont la validation et l'écriture en base sont faites par
	 * sanitizeAIConfiguration().
	 */
	public function registerSettings(): void {
		( new AdminSettings() )->register();
		( new UninstallSettings() )->register();
		register_setting(
			'wpia_ai_settings_group',
			self::CONFIG_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitizeAIConfiguration' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Crée le menu « IA Chatbot » et ses sous-pages. Toutes exigent `manage_options`.
	 * Le premier sous-menu reprend le slug du menu parent pour remplacer l'entrée
	 * automatique de WordPress par « Tableau de bord ».
	 */
	public function registerMenus(): void {
		add_menu_page(
			__( 'IA Chatbot', 'plugin-wordpress-ia' ),
			__( 'IA Chatbot', 'plugin-wordpress-ia' ),
			'manage_options',
			self::PAGE_DASHBOARD,
			array( $this, 'renderDashboard' ),
			'dashicons-format-chat'
		);
		add_submenu_page(
			self::PAGE_DASHBOARD,
			__( 'Tableau de bord', 'plugin-wordpress-ia' ),
			__( 'Tableau de bord', 'plugin-wordpress-ia' ),
			'manage_options',
			self::PAGE_DASHBOARD,
			array( $this, 'renderDashboard' )
		);
		add_submenu_page(
			self::PAGE_DASHBOARD,
			__( 'Documents Markdown', 'plugin-wordpress-ia' ),
			__( 'Documents Markdown', 'plugin-wordpress-ia' ),
			'manage_options',
			self::PAGE_DOCUMENTS,
			array( $this, 'renderDocuments' )
		);
		add_submenu_page(
			self::PAGE_DASHBOARD,
			__( 'Configuration IA', 'plugin-wordpress-ia' ),
			__( 'Configuration IA', 'plugin-wordpress-ia' ),
			'manage_options',
			self::PAGE_AI,
			array( $this, 'renderAIConfiguration' )
		);
		add_submenu_page(
			self::PAGE_DASHBOARD,
			__( 'Sécurité', 'plugin-wordpress-ia' ),
			__( 'Sécurité', 'plugin-wordpress-ia' ),
			'manage_options',
			self::PAGE_SECURITY,
			array( $this, 'renderSecurity' )
		);
		add_submenu_page(
			self::PAGE_DASHBOARD,
			__( 'Journalisation', 'plugin-wordpress-ia' ),
			__( 'Journalisation', 'plugin-wordpress-ia' ),
			'manage_options',
			self::PAGE_LOGS,
			array( $this, 'renderLogs' )
		);
		add_submenu_page(
			self::PAGE_DASHBOARD,
			__( 'Alerte token', 'plugin-wordpress-ia' ),
			__( 'Alerte token', 'plugin-wordpress-ia' ),
			'manage_options',
			self::PAGE_ALERTS,
			array( $this, 'renderAlerts' )
		);
	}

	/**
	 * Charge la feuille de style sur les pages du plugin uniquement, et le script
	 * « valeurs par défaut du fournisseur » sur la seule page Configuration IA.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueueAssets( string $hook_suffix ): void {
		$page = sanitize_key( $this->requestString( $_GET, 'page' ) );
		if ( ! in_array(
			$page,
			array(
				self::PAGE_DASHBOARD,
				self::PAGE_DOCUMENTS,
				self::PAGE_AI,
				self::PAGE_SECURITY,
				self::PAGE_LOGS,
				self::PAGE_ALERTS,
			),
			true
		) ) {
			return;
		}

		wp_enqueue_style(
			'wpia-admin',
			plugins_url( 'assets/css/admin.css', dirname( __DIR__, 2 ) . '/plugin-wordpress-ia.php' ),
			array(),
			WPIA_VERSION
		);

		if ( self::PAGE_AI !== $page ) {
			return;
		}

		wp_enqueue_script(
			'wpia-provider-defaults',
			plugins_url( 'assets/js/admin.js', dirname( __DIR__, 2 ) . '/plugin-wordpress-ia.php' ),
			array(),
			WPIA_VERSION,
			true
		);
	}

	/* =====================================================================
	 * 2. Pages d'administration (affichage seul, aucune écriture)
	 * ===================================================================== */

	/**
	 * Tableau de bord : statut, fournisseur, compteurs, consommation du jour et
	 * résultat du dernier test de connexion.
	 */
	public function renderDashboard(): void {
		$this->authorize();
		global $wpdb;
		$documents     = new DocumentRepository( $wpdb );
		$conversations = new ConversationRepository( $wpdb );
		$configuration = $this->getConfigurationRows();
		$settings      = AdminSettings::get();
		$usage         = $this->getSiteUsage();
		$tokens        = null === $usage ? null : $usage['tokens'];
		$test_result   = get_option( 'wpia_api_test_result', array() );
		if ( ! is_array( $test_result ) ) {
			$test_result = array();
		}
		?>
		<div class="wrap wpia-admin">
			<h1><?php esc_html_e( 'Tableau de bord IA Chatbot', 'plugin-wordpress-ia' ); ?></h1>
			<?php $this->renderNotice(); ?>
			<div class="notice notice-info inline"><p><?php esc_html_e( 'Les compteurs reflètent uniquement les données enregistrées par les fonctionnalités actuellement disponibles.', 'plugin-wordpress-ia' ); ?></p></div>
			<div class="wpia-stat-grid">
				<div class="wpia-stat-card">
					<span class="wpia-stat-label"><?php esc_html_e( 'Statut du plugin', 'plugin-wordpress-ia' ); ?></span>
					<strong class="wpia-stat-value"><?php esc_html_e( 'Actif', 'plugin-wordpress-ia' ); ?></strong>
				</div>
				<div class="wpia-stat-card">
					<span class="wpia-stat-label"><?php esc_html_e( 'Fournisseur IA', 'plugin-wordpress-ia' ); ?></span>
					<strong class="wpia-stat-value"><?php echo esc_html( $configuration['provider']['designation'] ?? __( 'Non configuré', 'plugin-wordpress-ia' ) ); ?></strong>
				</div>
				<div class="wpia-stat-card">
					<span class="wpia-stat-label"><?php esc_html_e( 'Documents enregistrés', 'plugin-wordpress-ia' ); ?></span>
					<strong class="wpia-stat-value"><?php echo esc_html( (string) $documents->countAll() ); ?></strong>
				</div>
				<div class="wpia-stat-card">
					<span class="wpia-stat-label"><?php esc_html_e( 'Conversations enregistrées', 'plugin-wordpress-ia' ); ?></span>
					<strong class="wpia-stat-value"><?php echo esc_html( (string) $conversations->countAll() ); ?></strong>
				</div>
				<div class="wpia-stat-card">
					<span class="wpia-stat-label"><?php esc_html_e( 'Tokens consommés aujourd’hui', 'plugin-wordpress-ia' ); ?></span>
					<strong class="wpia-stat-value"><?php echo null === $tokens ? esc_html__( 'Indisponible', 'plugin-wordpress-ia' ) : esc_html( number_format_i18n( $tokens ) . ' / ' . number_format_i18n( (int) $settings['daily_token_limit'] ) ); ?></strong>
				</div>
			</div>
			<section class="wpia-panel wpia-connection-panel">
				<div>
					<h2><?php esc_html_e( 'Connexion API', 'plugin-wordpress-ia' ); ?></h2>
					<p>
						<?php
						if ( ! empty( $test_result['success'] ) ) {
							esc_html_e( 'Test réussi', 'plugin-wordpress-ia' );
						} elseif ( isset( $test_result['success'] ) ) {
							esc_html_e( 'Dernier test échoué', 'plugin-wordpress-ia' );
						} elseif ( ! empty( $configuration['account']['api_key'] ) ) {
							esc_html_e( 'Configuration renseignée, non testée', 'plugin-wordpress-ia' );
						} else {
							esc_html_e( 'Non configurée', 'plugin-wordpress-ia' );
						}
						if ( ! empty( $test_result['date'] ) ) :
							?>
							<small><?php echo esc_html( (string) $test_result['date'] ); ?></small>
						<?php endif; ?>
					</p>
				</div>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_AI ) ); ?>"><?php esc_html_e( 'Configurer et tester', 'plugin-wordpress-ia' ); ?></a>
			</section>
			<?php $this->renderUsageWarning( $usage ); ?>
			<p><?php esc_html_e( 'Les limites sont appliquées avant chaque génération : au-delà du budget journalier du site ou du quota d’un visiteur, la demande est refusée sans appel au fournisseur.', 'plugin-wordpress-ia' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Liste paginée des documents, avec recherche, filtre par statut, formulaire
	 * de téléversement et gestion de l'ordre des documents du chatbot actif.
	 */
	public function renderDocuments(): void {
		$this->authorize();
		global $wpdb;
		$repository = new DocumentRepository( $wpdb );
		$search     = sanitize_text_field( $this->requestString( $_GET, 's' ) );
		$status     = sanitize_key( $this->requestString( $_GET, 'status' ) );
		$page       = max( 1, absint( $this->requestString( $_GET, 'paged' ) ) );
		$per_page   = 20;
		$total      = $repository->countSearch( $search, $status );
		// Ramène une page demandée hors limites sur la dernière page existante.
		$page       = min( $page, max( 1, (int) ceil( $total / $per_page ) ) );
		$rows       = $repository->search( $search, $status, $per_page, ( $page - 1 ) * $per_page );
		$active     = $this->getConfigurationRows();
		$bot_id     = isset( $active['chatbot']['id'] ) ? (int) $active['chatbot']['id'] : 0;
		$ordered    = array();
		if ( $bot_id > 0 ) {
			$ordered = ( new ChatbotDocumentRepository( $wpdb ) )->getOrderedDocuments( $bot_id );
		}
		$section_counts = array();
		try {
			$section_counts = ( new DocumentSectionRepository( $wpdb ) )->countByDocuments( array_map( 'intval', array_column( $rows, 'id' ) ) );
		} catch ( \RuntimeException $exception ) {
			$section_counts = array();
		}
		$pending = 0;
		try {
			$pending = $repository->countAll( array( 'statut_indexation' => 'pending' ) );
		} catch ( \RuntimeException $exception ) {
			$pending = 0;
		}
		// Tokens par document associé (sections prêtes) : jauge et rôles.
		$par_document = array();
		$budget_info  = ContextBudget::resume( 0, 0, 0, 0 );
		if ( $bot_id > 0 ) {
			try {
				$par_document = ( new DocumentSectionRepository( $wpdb ) )->tokensByChatbot( $bot_id );
			} catch ( \RuntimeException $exception ) {
				$par_document = array();
			}
			$totaux      = ContextBudget::totaux( $par_document );
			$reglages    = AdminSettings::get();
			$budget_info = ContextBudget::resume( $totaux['contexte'], $totaux['complet'], (int) $reglages['context_token_budget'], (int) $reglages['context_fixed_max_tokens'] );
		}
		$roles = array();
		foreach ( $ordered as $association ) {
			$roles[ (int) $association['document_id'] ] = ChatbotDocument::isValidRole( $association['role'] ?? null ) ? $association['role'] : ChatbotDocument::ROLE_COMPLET;
		}
		// document_id => position (à partir de 1) dans le chatbot actif. Un document
		// absent de cette table n'est pas associé au chatbot.
		$order_map = array();
		foreach ( $ordered as $position => $row ) {
			$order_map[ (int) $row['document_id'] ] = $position + 1;
		}
		?>
		<div class="wrap wpia-admin">
			<h1><?php esc_html_e( 'Documents Markdown', 'plugin-wordpress-ia' ); ?></h1>
			<?php $this->renderNotice(); ?>
			<?php if ( $pending > 0 ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of documents waiting for indexing. */
							_n( '%d document est en attente d’indexation : utilisez « Réindexer le texte » pour le découper en sections.', '%d documents sont en attente d’indexation : utilisez « Réindexer le texte » pour les découper en sections.', $pending, 'plugin-wordpress-ia' ),
							$pending
						)
					);
					?>
				</p></div>
			<?php endif; ?>
			<?php if ( $bot_id > 0 ) : ?>
				<?php $this->renderContextGauge( $budget_info, (int) AdminSettings::get()['context_fixed_max_tokens'] ); ?>
			<?php endif; ?>
			<p><?php esc_html_e( 'Les fichiers sont chiffrés sur le disque et ne sont pas servis comme des documents Markdown publics. Leur contenu est lu côté serveur uniquement.', 'plugin-wordpress-ia' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="wpia_upload_document" />
				<?php wp_nonce_field( 'wpia_upload_document' ); ?>
				<label for="wpia-markdown-file"><?php esc_html_e( 'Fichier Markdown (.md, 2 Mo maximum)', 'plugin-wordpress-ia' ); ?></label>
				<input id="wpia-markdown-file" type="file" name="wpia_markdown" accept=".md,text/markdown,text/plain" required />
				<?php submit_button( __( 'Téléverser', 'plugin-wordpress-ia' ), 'primary', 'submit', false ); ?>
			</form>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_DOCUMENTS ); ?>" />
				<label for="wpia-document-search"><?php esc_html_e( 'Rechercher', 'plugin-wordpress-ia' ); ?></label>
				<input id="wpia-document-search" type="search" name="s" value="<?php echo esc_attr( $search ); ?>" />
				<select name="status">
					<option value=""><?php esc_html_e( 'Tous les statuts', 'plugin-wordpress-ia' ); ?></option>
					<option value="pending" <?php selected( $status, 'pending' ); ?>><?php esc_html_e( 'En attente', 'plugin-wordpress-ia' ); ?></option>
					<option value="ready" <?php selected( $status, 'ready' ); ?>><?php esc_html_e( 'Indexé', 'plugin-wordpress-ia' ); ?></option>
					<option value="error" <?php selected( $status, 'error' ); ?>><?php esc_html_e( 'Erreur', 'plugin-wordpress-ia' ); ?></option>
				</select>
				<?php submit_button( __( 'Filtrer', 'plugin-wordpress-ia' ), 'secondary', '', false ); ?>
			</form>
			<?php if ( $bot_id > 0 ) : ?>
				<p><?php esc_html_e( 'Priorité du contexte pour le chatbot configuré : le document en première position est traité en premier. Les documents importés sont ajoutés en fin de liste.', 'plugin-wordpress-ia' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Configurez un chatbot avant de définir l’ordre des documents qui lui sont associés.', 'plugin-wordpress-ia' ); ?></p>
			<?php endif; ?>
			<table class="widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Nom', 'plugin-wordpress-ia' ); ?></th>
					<th><?php esc_html_e( 'Ajouté le', 'plugin-wordpress-ia' ); ?></th>
					<th><?php esc_html_e( 'Taille', 'plugin-wordpress-ia' ); ?></th>
					<th><?php esc_html_e( 'Indexation', 'plugin-wordpress-ia' ); ?></th>
					<th><?php esc_html_e( 'Sections', 'plugin-wordpress-ia' ); ?></th>
					<th><?php esc_html_e( 'Priorité', 'plugin-wordpress-ia' ); ?></th>
					<th><?php esc_html_e( 'Rôle', 'plugin-wordpress-ia' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'plugin-wordpress-ia' ); ?></th>
				</tr></thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?>
						<tr><td colspan="8"><?php esc_html_e( 'Aucun document trouvé.', 'plugin-wordpress-ia' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['designation'] ); ?></td>
							<td><?php echo empty( $row['date_ajout'] ) ? esc_html__( 'Inconnue', 'plugin-wordpress-ia' ) : esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (string) $row['date_ajout'] ) ); ?></td>
							<td><?php echo esc_html( size_format( (int) $row['taille_octets'] ) ); ?></td>
							<td><?php echo esc_html( $this->documentStatusLabel( (string) $row['statut_indexation'] ) ); ?></td>
							<td><?php echo esc_html( (string) ( $section_counts[ (int) $row['id'] ] ?? 0 ) ); ?></td>
							<td><?php echo isset( $order_map[ (int) $row['id'] ] ) ? esc_html( (string) $order_map[ (int) $row['id'] ] ) : esc_html__( 'Non associé', 'plugin-wordpress-ia' ); ?></td>
							<td>
								<?php if ( $bot_id > 0 && isset( $order_map[ (int) $row['id'] ] ) ) : ?>
									<?php $this->renderRoleForm( (int) $row['id'], $roles[ (int) $row['id'] ] ?? ChatbotDocument::ROLE_COMPLET ); ?>
								<?php else : ?>
									&mdash;
								<?php endif; ?>
							</td>
							<td>
								<?php // Document associé : boutons Monter / Descendre ; sinon : bouton Associer. ?>
								<?php if ( $bot_id > 0 && isset( $order_map[ (int) $row['id'] ] ) ) : ?>
									<?php $this->renderMoveForm( (int) $row['id'], 'up' ); ?>
									<?php $this->renderMoveForm( (int) $row['id'], 'down' ); ?>
								<?php elseif ( $bot_id > 0 ) : ?>
									<?php $this->renderAssignForm( (int) $row['id'] ); ?>
								<?php endif; ?>
								<?php $this->renderDocumentAction( 'wpia_reindex_document', (int) $row['id'], __( 'Réindexer le texte', 'plugin-wordpress-ia' ) ); ?>
								<?php $this->renderDocumentAction( 'wpia_delete_document', (int) $row['id'], __( 'Supprimer', 'plugin-wordpress-ia' ) ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php
			echo wp_kses_post(
				paginate_links(
					array(
						'base'      => add_query_arg( array( 'page' => self::PAGE_DOCUMENTS, 's' => $search, 'status' => $status, 'paged' => '%#%' ), admin_url( 'admin.php' ) ),
						'format'    => '',
						'current'   => $page,
						'total'     => max( 1, (int) ceil( $total / $per_page ) ),
						'prev_text' => __( 'Précédent', 'plugin-wordpress-ia' ),
						'next_text' => __( 'Suivant', 'plugin-wordpress-ia' ),
					)
				)
			);
			?>
			<p><?php esc_html_e( 'La taille en tokens est une estimation (environ 4 caractères par token). Le statut « Indexé » indique que le document a été découpé par titres en sections chiffrées. Seuls les documents indexés, actifs et associés au chatbot sont transmis à l’IA. Un document « Contexte » est toujours envoyé en entier ; un document « Complet » est envoyé en entier s’il tient dans le budget, sinon par sections choisies selon la question.', 'plugin-wordpress-ia' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Formulaire de configuration IA (fournisseur, URL, modèle, instructions,
	 * limites, clé API) et formulaire séparé du test de connexion.
	 *
	 * Le premier formulaire est envoyé à options.php : WordPress appelle alors
	 * sanitizeAIConfiguration(). La clé API n'est jamais réaffichée : un champ vide
	 * conserve la clé enregistrée.
	 */
	public function renderAIConfiguration(): void {
		$this->authorize();
		$configuration = $this->getConfigurationRows();
		$type          = $this->getProviderType();
		$catalog       = AIProviderCatalog::all();
		if ( ! isset( $catalog[ $type ] ) ) {
			$type = 'openai';
		}
		$provider = $configuration['provider'] ?? array();
		$chatbot  = $configuration['chatbot'] ?? array();
		$account  = $configuration['account'] ?? array();
		$url      = isset( $provider['url_api'] ) ? (string) $provider['url_api'] : $catalog[ $type ]['url'];
		$test     = get_option( 'wpia_api_test_result', array() );
		$max_consignes = (int) AdminSettings::get()['prompt_admin_max_tokens'];
		?>
		<div class="wrap wpia-admin">
			<h1><?php esc_html_e( 'Configuration IA', 'plugin-wordpress-ia' ); ?></h1>
			<?php $this->renderNotice(); ?>
			<p><?php esc_html_e( 'Les paramètres initiaux limitent la sortie à 1 024 tokens et utilisent une température basse. Ils ne remplacent jamais une configuration déjà enregistrée.', 'plugin-wordpress-ia' ); ?></p>
			<?php settings_errors( 'wpia_ai_settings' ); ?>
			<?php $this->renderCadrageWarnings( $chatbot, $max_consignes ); ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'wpia_ai_settings_group' ); ?>
				<table class="form-table"><tbody>
					<tr><th><label for="wpia-provider"><?php esc_html_e( 'Fournisseur', 'plugin-wordpress-ia' ); ?></label></th>
						<td><select id="wpia-provider" name="<?php echo esc_attr( self::CONFIG_OPTION ); ?>[provider_type]" required>
							<?php foreach ( $catalog as $key => $item ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" data-default-url="<?php echo esc_attr( $item['url'] ); ?>" data-default-model="<?php echo esc_attr( $item['model'] ); ?>" <?php selected( $type, $key ); ?>><?php echo esc_html( $item['label'] ); ?></option>
							<?php endforeach; ?>
						</select></td>
					</tr>
					<tr><th><label for="wpia-provider-url"><?php esc_html_e( 'URL de base de l’API', 'plugin-wordpress-ia' ); ?></label></th>
						<td><input id="wpia-provider-url" class="regular-text" type="url" name="<?php echo esc_attr( self::CONFIG_OPTION ); ?>[url_api]" value="<?php echo esc_attr( $url ); ?>" required /></td>
					</tr>
					<tr><th><label for="wpia-model"><?php esc_html_e( 'Modèle', 'plugin-wordpress-ia' ); ?></label></th>
						<td><input id="wpia-model" class="regular-text" type="text" name="<?php echo esc_attr( self::CONFIG_OPTION ); ?>[model]" value="<?php echo esc_attr( $chatbot['modele'] ?? $catalog[ $type ]['model'] ); ?>" required /></td>
					</tr>
					<?php $this->renderCadrageFields( $chatbot, $max_consignes ); ?>
					<tr><th><label for="wpia-max-tokens"><?php esc_html_e( 'Tokens maximum par réponse', 'plugin-wordpress-ia' ); ?></label></th>
						<td><input id="wpia-max-tokens" type="number" min="1" max="128000" name="<?php echo esc_attr( self::CONFIG_OPTION ); ?>[max_tokens]" value="<?php echo esc_attr( (string) ( $chatbot['max_tokens'] ?? 1024 ) ); ?>" /></td>
					</tr>
					<tr><th><label for="wpia-temperature"><?php esc_html_e( 'Température', 'plugin-wordpress-ia' ); ?></label></th>
						<td>
							<input id="wpia-temperature" type="number" min="0" max="2" step="0.01" aria-describedby="wpia-temperature-description" name="<?php echo esc_attr( self::CONFIG_OPTION ); ?>[temperature]" value="<?php echo esc_attr( (string) ( $chatbot['temperature'] ?? '0.3' ) ); ?>" />
							<p class="description" id="wpia-temperature-description"><?php esc_html_e( 'Ignorée pour OpenAI et Anthropic : leurs modèles récents refusent ce paramètre.', 'plugin-wordpress-ia' ); ?></p>
						</td>
					</tr>
					<tr><th><label for="wpia-api-key"><?php esc_html_e( 'Clé API', 'plugin-wordpress-ia' ); ?></label></th>
						<td>
							<input id="wpia-api-key" class="regular-text" type="password" name="<?php echo esc_attr( self::CONFIG_OPTION ); ?>[api_key]" value="" autocomplete="new-password" />
							<p class="description"><?php echo ! empty( $account['api_key'] ) ? esc_html__( 'Une clé est enregistrée et chiffrée. Laissez ce champ vide pour la conserver.', 'plugin-wordpress-ia' ) : esc_html__( 'Aucune clé enregistrée.', 'plugin-wordpress-ia' ); ?></p>
							<label><input type="checkbox" name="<?php echo esc_attr( self::CONFIG_OPTION ); ?>[clear_api_key]" value="1" /> <?php esc_html_e( 'Supprimer la clé enregistrée', 'plugin-wordpress-ia' ); ?></label>
						</td>
					</tr>
				</tbody></table>
				<button type="button" class="button" id="wpia-load-provider-defaults"><?php esc_html_e( 'Charger explicitement les valeurs par défaut du fournisseur', 'plugin-wordpress-ia' ); ?></button>
				<?php submit_button( __( 'Enregistrer la configuration', 'plugin-wordpress-ia' ) ); ?>
			</form>
			<?php $this->renderCadragePreview( $chatbot ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wpia_test_ai" />
				<?php wp_nonce_field( 'wpia_test_ai' ); ?>
				<?php submit_button( __( 'Tester la connexion (requête de modèles uniquement)', 'plugin-wordpress-ia' ), 'secondary' ); ?>
			</form>
			<?php if ( is_array( $test ) && isset( $test['message'] ) ) : ?>
				<p><?php echo esc_html( (string) $test['message'] ); ?></p>
			<?php endif; ?>
			<p><?php esc_html_e( 'Le test contacte le point de terminaison de liste des modèles du fournisseur ; il ne génère pas de réponse IA.', 'plugin-wordpress-ia' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Avertissements de cadrage : sujet vide (le prompt utilise alors un sujet
	 * générique) et consignes enregistrées plus longues que la limite actuelle.
	 *
	 * @param array<string, mixed> $chatbot Ligne enregistrée (vide si aucun chatbot).
	 */
	private function renderCadrageWarnings( array $chatbot, int $max_consignes ): void {
		if ( empty( $chatbot ) ) {
			return;
		}
		if ( '' === trim( (string) ( $chatbot['sujet'] ?? '' ) ) ) :
			?>
			<div class="notice notice-warning inline"><p><strong><?php esc_html_e( 'Cadrage incomplet', 'plugin-wordpress-ia' ); ?></strong> — <?php esc_html_e( 'aucun sujet n’est défini : le chatbot répond sur « le contenu présenté sur ce site », ce qui le cadre mal. Renseignez le sujet ci-dessous.', 'plugin-wordpress-ia' ); ?></p></div>
			<?php
		endif;
		if ( ( new CadrageValidator() )->consignesTropLongues( (string) ( $chatbot['system_prompt'] ?? '' ), $max_consignes ) ) :
			?>
			<div class="notice notice-warning inline"><p><?php
				/* translators: %d: maximum number of tokens. */
				echo esc_html( sprintf( __( 'Les consignes complémentaires enregistrées dépassent la limite de %d tokens. Elles sont toujours envoyées, mais toute nouvelle valeur trop longue sera refusée : raccourcissez-les.', 'plugin-wordpress-ia' ), $max_consignes ) );
			?></p></div>
			<?php
		endif;
	}

	/**
	 * Lignes du formulaire pour les champs de cadrage et les consignes.
	 *
	 * @param array<string, mixed> $chatbot Ligne enregistrée (vide si aucun chatbot).
	 */
	private function renderCadrageFields( array $chatbot, int $max_consignes ): void {
		$name      = esc_attr( self::CONFIG_OPTION );
		$hors_sujet = '' !== trim( (string) ( $chatbot['message_hors_sujet'] ?? '' ) )
			? (string) $chatbot['message_hors_sujet']
			: CadrageSanitizer::messageHorsSujetParDefaut();
		$questions = json_decode( (string) ( $chatbot['questions_suggerees'] ?? '' ), true );
		$questions = is_array( $questions ) ? array_values( array_map( 'strval', $questions ) ) : array();
		$ton       = (string) ( $chatbot['ton'] ?? CadrageValidator::TON_DEFAUT );
		$langue    = (string) ( $chatbot['langue'] ?? CadrageValidator::LANGUE_DEFAUT );
		$tons      = array(
			'formel'     => __( 'Formel', 'plugin-wordpress-ia' ),
			'neutre'     => __( 'Neutre', 'plugin-wordpress-ia' ),
			'chaleureux' => __( 'Chaleureux', 'plugin-wordpress-ia' ),
		);
		$langues   = array(
			'visiteur' => __( 'Celle du visiteur', 'plugin-wordpress-ia' ),
			'fr'       => __( 'Français', 'plugin-wordpress-ia' ),
			'en'       => __( 'Anglais', 'plugin-wordpress-ia' ),
		);
		?>
		<tr><th colspan="2"><h2 class="title"><?php esc_html_e( 'Cadrage du chatbot', 'plugin-wordpress-ia' ); ?></h2></th></tr>
		<tr><th><label for="wpia-sujet"><?php esc_html_e( 'Sujet', 'plugin-wordpress-ia' ); ?></label></th>
			<td><input id="wpia-sujet" class="large-text" type="text" maxlength="<?php echo esc_attr( (string) CadrageValidator::SUJET_MAX ); ?>" name="<?php echo $name; ?>[sujet]" value="<?php echo esc_attr( (string) ( $chatbot['sujet'] ?? '' ) ); ?>" />
				<p class="description"><?php esc_html_e( 'Obligatoire. Ce dont le chatbot a le droit de parler, par exemple « le parcours professionnel de Marie Dupont ».', 'plugin-wordpress-ia' ); ?></p></td>
		</tr>
		<tr><th><label for="wpia-ton"><?php esc_html_e( 'Ton', 'plugin-wordpress-ia' ); ?></label></th>
			<td><select id="wpia-ton" name="<?php echo $name; ?>[ton]">
				<?php foreach ( $tons as $valeur => $libelle ) : ?>
					<option value="<?php echo esc_attr( $valeur ); ?>" <?php selected( $ton, $valeur ); ?>><?php echo esc_html( $libelle ); ?></option>
				<?php endforeach; ?>
			</select></td>
		</tr>
		<tr><th><label for="wpia-langue"><?php esc_html_e( 'Langue des réponses', 'plugin-wordpress-ia' ); ?></label></th>
			<td><select id="wpia-langue" name="<?php echo $name; ?>[langue]">
				<?php foreach ( $langues as $valeur => $libelle ) : ?>
					<option value="<?php echo esc_attr( $valeur ); ?>" <?php selected( $langue, $valeur ); ?>><?php echo esc_html( $libelle ); ?></option>
				<?php endforeach; ?>
			</select></td>
		</tr>
		<tr><th><label for="wpia-message-accueil"><?php esc_html_e( 'Message d’accueil', 'plugin-wordpress-ia' ); ?></label></th>
			<td><input id="wpia-message-accueil" class="large-text" type="text" maxlength="<?php echo esc_attr( (string) CadrageValidator::MESSAGE_MAX ); ?>" name="<?php echo $name; ?>[message_accueil]" value="<?php echo esc_attr( (string) ( $chatbot['message_accueil'] ?? '' ) ); ?>" /></td>
		</tr>
		<tr><th><label for="wpia-message-hors-sujet"><?php esc_html_e( 'Réponse hors sujet', 'plugin-wordpress-ia' ); ?></label></th>
			<td><input id="wpia-message-hors-sujet" class="large-text" type="text" maxlength="<?php echo esc_attr( (string) CadrageValidator::MESSAGE_MAX ); ?>" name="<?php echo $name; ?>[message_hors_sujet]" value="<?php echo esc_attr( $hors_sujet ); ?>" />
				<p class="description"><?php esc_html_e( 'Obligatoire. Affichée telle quelle quand la question sort du sujet.', 'plugin-wordpress-ia' ); ?></p></td>
		</tr>
		<tr><th><?php
			/* translators: %d: maximum number of suggested questions. */
			echo esc_html( sprintf( __( 'Questions suggérées (%d maximum)', 'plugin-wordpress-ia' ), CadrageValidator::QUESTIONS_MAX ) );
		?></th>
			<td>
				<?php for ( $i = 0; $i < CadrageValidator::QUESTIONS_MAX; $i++ ) : ?>
					<input class="large-text" type="text" maxlength="<?php echo esc_attr( (string) CadrageValidator::QUESTION_MAX ); ?>" name="<?php echo $name; ?>[questions_suggerees][]" value="<?php echo esc_attr( $questions[ $i ] ?? '' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: question number. */ __( 'Question suggérée %d', 'plugin-wordpress-ia' ), $i + 1 ) ); ?>" />
				<?php endfor; ?>
			</td>
		</tr>
		<tr><th><label for="wpia-system-prompt"><?php esc_html_e( 'Consignes complémentaires', 'plugin-wordpress-ia' ); ?></label></th>
			<td><textarea id="wpia-system-prompt" class="large-text" rows="5" data-max-tokens="<?php echo esc_attr( (string) $max_consignes ); ?>" name="<?php echo $name; ?>[system_prompt]"><?php echo esc_textarea( (string) ( $chatbot['system_prompt'] ?? '' ) ); ?></textarea>
				<p class="description" id="wpia-system-prompt-counter" aria-live="polite"><?php
					/* translators: %d: maximum number of tokens. */
					echo esc_html( sprintf( __( 'Limite : %d tokens (estimation).', 'plugin-wordpress-ia' ), $max_consignes ) );
				?></p>
				<p class="description"><?php esc_html_e( 'Elles complètent les règles du plugin sans pouvoir les lever.', 'plugin-wordpress-ia' ); ?></p></td>
		</tr>
		<?php
	}

	/**
	 * Aperçu en lecture seule des blocs [1] et [2] du prompt, d'après les valeurs
	 * ENREGISTRÉES (pas celles en cours de saisie). Jamais le marqueur témoin.
	 *
	 * @param array<string, mixed> $chatbot Ligne enregistrée (vide si aucun chatbot).
	 */
	private function renderCadragePreview( array $chatbot ): void {
		global $wpdb;
		if ( empty( $chatbot['id'] ) ) {
			return;
		}

		try {
			$documents = ( new ChatbotDocumentRepository( $wpdb ) )->getReadyDocuments( (int) $chatbot['id'] );
		} catch ( \Throwable $exception ) {
			$this->log( 'error', 'application', $exception->getMessage() );
			return;
		}
		$apercu = CadrageApercu::construire( $chatbot, (string) get_bloginfo( 'name' ), ! empty( $documents ) );
		?>
		<h2><?php esc_html_e( 'Aperçu du prompt (lecture seule)', 'plugin-wordpress-ia' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Reflète la configuration enregistrée. Les blocs « contexte » et « documents » s’ajoutent ensuite, et une référence interne invisible est ajoutée à l’envoi.', 'plugin-wordpress-ia' ); ?></p>
		<h3><?php
			/* translators: %d: estimated token count. */
			echo esc_html( sprintf( __( '1. Règles du plugin (≈ %d tokens)', 'plugin-wordpress-ia' ), $apercu['tokens']['base'] ) );
		?></h3>
		<pre class="wpia-prompt-preview"><?php echo esc_html( $apercu['base'] ); ?></pre>
		<h3><?php
			/* translators: %d: estimated token count. */
			echo esc_html( sprintf( __( '2. Consignes complémentaires (≈ %d tokens)', 'plugin-wordpress-ia' ), $apercu['tokens']['admin'] ) );
		?></h3>
		<pre class="wpia-prompt-preview"><?php echo '' === $apercu['admin'] ? esc_html__( '(aucune consigne)', 'plugin-wordpress-ia' ) : esc_html( $apercu['admin'] ); ?></pre>
		<?php
	}

	/**
	 * État du chiffrement : disponibilité d'OpenSSL et des salts, et présence d'une
	 * ancienne clé API stockée en clair (migrée au prochain enregistrement).
	 */
	public function renderSecurity(): void {
		$this->authorize();
		$cipher        = new SecretCipher();
		$configuration = $this->getConfigurationRows();
		$stored_key    = isset( $configuration['account']['api_key'] ) && '' !== $configuration['account']['api_key'];
		$encrypted     = $stored_key && $cipher->isEncrypted( (string) $configuration['account']['api_key'] );
		$key_status    = ( new KeyFingerprint( $cipher ) )->check();
		if ( $cipher->isAvailable() ) {
			$availability = __( 'Disponible (AES-256-GCM)', 'plugin-wordpress-ia' );
		} elseif ( $cipher->hasInvalidConstant() ) {
			$availability = __( 'Indisponible : la constante WPIA_ENCRYPTION_KEY fait moins de 32 caractères', 'plugin-wordpress-ia' );
		} else {
			$availability = __( 'Indisponible : OpenSSL ou clé WordPress absente', 'plugin-wordpress-ia' );
		}
		?>
		<div class="wrap wpia-admin">
			<h1><?php esc_html_e( 'Sécurité', 'plugin-wordpress-ia' ); ?></h1>
			<?php $this->renderNotice(); ?>
			<table class="widefat striped"><tbody>
				<tr><th><?php esc_html_e( 'Chiffrement des clés API', 'plugin-wordpress-ia' ); ?></th><td><?php echo esc_html( $availability ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Origine de la clé', 'plugin-wordpress-ia' ); ?></th><td><?php echo esc_html( self::keyOriginLabel( $cipher ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Contrôle de la clé', 'plugin-wordpress-ia' ); ?></th><td>
					<?php if ( KeyFingerprint::STATUS_CHANGED === $key_status ) : ?>
						<p><?php esc_html_e( 'La clé a changé depuis son dernier contrôle. Pour reprendre : ressaisissez la clé API dans « Configuration IA », supprimez et réimportez les documents (leurs fichiers chiffrés sont illisibles), puis confirmez ci-dessous.', 'plugin-wordpress-ia' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="wpia_acknowledge_key_change" />
							<?php wp_nonce_field( 'wpia_acknowledge_key_change' ); ?>
							<button class="button" type="submit"><?php esc_html_e( 'J’ai repris mes secrets avec la nouvelle clé', 'plugin-wordpress-ia' ); ?></button>
						</form>
					<?php elseif ( KeyFingerprint::STATUS_OK === $key_status ) : ?>
						<?php esc_html_e( 'Inchangée depuis son premier contrôle', 'plugin-wordpress-ia' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'Impossible : le chiffrement est indisponible', 'plugin-wordpress-ia' ); ?>
					<?php endif; ?>
				</td></tr>
				<tr><th><?php esc_html_e( 'Clé enregistrée', 'plugin-wordpress-ia' ); ?></th><td><?php echo ! $stored_key ? esc_html__( 'Aucune', 'plugin-wordpress-ia' ) : ( $encrypted ? esc_html__( 'Chiffrée', 'plugin-wordpress-ia' ) : esc_html__( 'Ancienne valeur non chiffrée — enregistrez la configuration pour la migrer', 'plugin-wordpress-ia' ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Documents', 'plugin-wordpress-ia' ); ?></th><td><?php esc_html_e( 'Chiffrés sur disque et servis uniquement après lecture côté serveur.', 'plugin-wordpress-ia' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Accès aux réglages', 'plugin-wordpress-ia' ); ?></th><td><?php esc_html_e( 'Restreint aux utilisateurs disposant de la capacité manage_options.', 'plugin-wordpress-ia' ); ?></td></tr>
			</tbody></table>
			<p><?php esc_html_e( 'La clé de chiffrement est dérivée de la constante WPIA_ENCRYPTION_KEY si elle est définie dans wp-config.php (32 caractères minimum), sinon des sels AUTH_KEY et SECURE_AUTH_KEY. Changer l’une ou l’autre, y compris passer des sels à la constante, rend la clé API et les documents déjà chiffrés illisibles. Une sauvegarde de la base ne sert à rien sans la même clé : sauvegardez aussi wp-config.php.', 'plugin-wordpress-ia' ); ?></p>
			<p><?php esc_html_e( 'Le chiffrement ne peut pas être désactivé depuis cette interface afin d’éviter le stockage accidentel de clés en clair.', 'plugin-wordpress-ia' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Libellé « Origine de la clé » de la page Sécurité : précise quand la source
	 * en place est inutilisable, pour ne pas laisser croire que la clé est valide.
	 */
	public static function keyOriginLabel( SecretCipher $cipher ): string {
		if ( SecretCipher::SOURCE_CONSTANT === $cipher->keySource() ) {
			return $cipher->hasInvalidConstant()
				? __( 'Constante WPIA_ENCRYPTION_KEY (wp-config.php), inutilisable : moins de 32 caractères', 'plugin-wordpress-ia' )
				: __( 'Constante WPIA_ENCRYPTION_KEY (wp-config.php)', 'plugin-wordpress-ia' );
		}

		return $cipher->isAvailable()
			? __( 'Sels WordPress AUTH_KEY et SECURE_AUTH_KEY', 'plugin-wordpress-ia' )
			: __( 'Sels WordPress AUTH_KEY et SECURE_AUTH_KEY, inutilisables : absents, trop courts ou laissés à leur valeur par défaut', 'plugin-wordpress-ia' );
	}

	/**
	 * Journaux paginés (50 par page), filtrables par catégorie.
	 */
	public function renderLogs(): void {
		$this->authorize();
		global $wpdb;
		$repository = new LogRepository( $wpdb );
		$category   = sanitize_key( $this->requestString( $_GET, 'category' ) );
		// Liste fermée : toute autre valeur revient à « Toutes ».
		if ( ! in_array( $category, array( '', 'api', 'security', 'document', 'application' ), true ) ) {
			$category = '';
		}
		$page     = max( 1, absint( $this->requestString( $_GET, 'paged' ) ) );
		$per_page = 50;
		$total    = $repository->count( $category );
		$page     = min( $page, max( 1, (int) ceil( $total / $per_page ) ) );
		$rows     = $repository->findAll( $per_page, ( $page - 1 ) * $per_page, $category );
		?>
		<div class="wrap wpia-admin">
			<h1><?php esc_html_e( 'Journalisation', 'plugin-wordpress-ia' ); ?></h1>
			<?php $this->renderNotice(); ?>
			<p><?php esc_html_e( 'Les journaux ne contiennent pas les clés API. La conservation configurée s’applique à la purge automatique.', 'plugin-wordpress-ia' ); ?></p>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_LOGS ); ?>" />
				<label for="wpia-log-category"><?php esc_html_e( 'Catégorie', 'plugin-wordpress-ia' ); ?></label>
				<select id="wpia-log-category" name="category">
					<option value=""><?php esc_html_e( 'Toutes', 'plugin-wordpress-ia' ); ?></option>
					<option value="api" <?php selected( $category, 'api' ); ?>>API</option>
					<option value="security" <?php selected( $category, 'security' ); ?>><?php esc_html_e( 'Sécurité', 'plugin-wordpress-ia' ); ?></option>
					<option value="document" <?php selected( $category, 'document' ); ?>><?php esc_html_e( 'Documents', 'plugin-wordpress-ia' ); ?></option>
					<option value="application" <?php selected( $category, 'application' ); ?>><?php esc_html_e( 'Application', 'plugin-wordpress-ia' ); ?></option>
				</select>
				<?php submit_button( __( 'Filtrer', 'plugin-wordpress-ia' ), 'secondary', '', false ); ?>
			</form>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Date UTC', 'plugin-wordpress-ia' ); ?></th><th><?php esc_html_e( 'Niveau', 'plugin-wordpress-ia' ); ?></th><th><?php esc_html_e( 'Catégorie', 'plugin-wordpress-ia' ); ?></th><th><?php esc_html_e( 'Message', 'plugin-wordpress-ia' ); ?></th><th><?php esc_html_e( 'Action', 'plugin-wordpress-ia' ); ?></th></tr></thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?><tr><td colspan="5"><?php esc_html_e( 'Aucun journal.', 'plugin-wordpress-ia' ); ?></td></tr><?php endif; ?>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $row['date_creation'] ); ?></td>
							<td><?php echo esc_html( (string) $row['niveau'] ); ?></td>
							<td><?php echo esc_html( (string) $row['categorie'] ); ?></td>
							<td><?php echo esc_html( (string) $row['message'] ); ?></td>
							<td><?php $this->renderLogDeleteForm( (int) $row['id'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( array( 'page' => self::PAGE_LOGS, 'category' => $category, 'paged' => '%#%' ), admin_url( 'admin.php' ) ),
						'format'  => '',
						'current' => $page,
						'total'   => max( 1, (int) ceil( $total / $per_page ) ),
					)
				)
			);
			?>
		</div>
		<?php
	}

	/**
	 * @return array{jour:string,tokens:int,messages:int,limite:int,seuil:int,alerte_envoyee:bool}|null
	 */
	private function getSiteUsage(): ?array {
		global $wpdb;
		try {
			return ( new UsageLimiter( new LimiteUtilisationRepository( $wpdb ) ) )->consommationSite();
		} catch ( \RuntimeException $exception ) {
			return null;
		}
	}

	/**
	 * @param array{tokens:int,limite:int,seuil:int}|null $usage
	 */
	private function renderUsageWarning( ?array $usage ): void {
		if ( null === $usage || $usage['tokens'] < $usage['seuil'] ) {
			return;
		}
		$reached = $usage['tokens'] >= $usage['limite'];
		?>
		<div class="notice <?php echo $reached ? 'notice-error' : 'notice-warning'; ?> inline"><p>
			<?php
			printf(
				$reached
					/* translators: 1: number of tokens used, 2: daily site budget. */
					? esc_html__( 'Budget atteint : %1$s tokens consommés aujourd’hui sur %2$s. Les nouvelles demandes sont refusées jusqu’à demain.', 'plugin-wordpress-ia' )
					/* translators: 1: number of tokens used, 2: daily site budget. */
					: esc_html__( 'Avertissement : %1$s tokens consommés aujourd’hui sur un budget de %2$s.', 'plugin-wordpress-ia' ),
				esc_html( number_format_i18n( $usage['tokens'] ) ),
				esc_html( number_format_i18n( $usage['limite'] ) )
			);
			?>
		</p></div>
		<?php
	}

	public function renderAlerts(): void {
		$this->authorize();
		?>
		<div class="wrap wpia-admin">
			<h1><?php esc_html_e( 'Limites et alerte token', 'plugin-wordpress-ia' ); ?></h1>
			<?php $this->renderNotice(); ?>
			<?php settings_errors( AdminSettings::OPTION_NAME ); ?>
			<?php settings_errors( UninstallSettings::OPTION_NAME ); ?>
			<?php
			$usage      = $this->getSiteUsage();
			$last_alert = get_option( UsageLimiter::ALERT_OPTION, '' );
			?>
			<section class="wpia-panel">
				<h2><?php esc_html_e( 'Consommation du jour', 'plugin-wordpress-ia' ); ?></h2>
				<?php if ( null === $usage ) : ?>
					<p><?php esc_html_e( 'Indisponible', 'plugin-wordpress-ia' ); ?></p>
				<?php else : ?>
					<p>
						<?php
						printf(
							/* translators: 1: tokens used today, 2: daily site budget, 3: alert threshold in tokens, 4: number of messages today. */
							esc_html__( '%1$s tokens consommés sur un budget de %2$s (alerte à %3$s) — %4$s messages.', 'plugin-wordpress-ia' ),
							esc_html( number_format_i18n( $usage['tokens'] ) ),
							esc_html( number_format_i18n( $usage['limite'] ) ),
							esc_html( number_format_i18n( $usage['seuil'] ) ),
							esc_html( number_format_i18n( $usage['messages'] ) )
						);
						?>
					</p>
				<?php endif; ?>
				<p>
					<?php
					echo is_string( $last_alert ) && '' !== $last_alert
						/* translators: %s: date of the last alert e-mail. */
						? esc_html( sprintf( __( 'Dernière alerte envoyée : %s', 'plugin-wordpress-ia' ), $last_alert ) )
						: esc_html__( 'Aucune alerte envoyée.', 'plugin-wordpress-ia' );
					?>
				</p>
			</section>
			<?php $this->renderUsageWarning( $usage ); ?>
			<p><?php esc_html_e( 'Le budget journalier du site s’applique à l’ensemble des visiteurs ; un e-mail est envoyé à l’administrateur une fois par jour au franchissement du seuil d’alerte. Les compteurs des visiteurs sont pseudonymisés (aucune IP en clair) et supprimés automatiquement après la durée de conservation choisie.', 'plugin-wordpress-ia' ); ?></p>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'wpia_admin_settings_group' );
				do_settings_sections( 'wpia_alert_settings' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	/* =====================================================================
	 * 3. Enregistrement de la configuration IA
	 * ===================================================================== */

	/**
	 * Callback de l'API Settings pour CONFIG_OPTION. Elle ne se contente pas de
	 * nettoyer : elle valide le formulaire, chiffre la clé API et écrit le
	 * fournisseur, le compte API et le chatbot dans leurs tables.
	 *
	 * La valeur renvoyée est ce que WordPress enregistre dans l'option, c'est-à-dire
	 * uniquement le type de fournisseur et les trois identifiants. En cas d'erreur,
	 * on renvoie l'option actuelle inchangée (via configurationOption()) et le
	 * message est affiché par settings_errors( 'wpia_ai_settings' ).
	 *
	 * Étapes :
	 * 1. contrôle des droits et du fournisseur ;
	 * 2. lecture des champs, avec repli sur les valeurs enregistrées ;
	 * 3. validation des longueurs, de l'URL, des tokens et de la température ;
	 * 4. préparation de la clé API (chiffrement, conservation ou suppression) ;
	 * 5. écriture des trois lignes dans une seule transaction.
	 *
	 * @param mixed $input
	 * @return array<string, int|string>
	 */
	public function sanitizeAIConfiguration( $input ): array {
		// 1. Droits et fournisseur.
		$current = get_option( self::CONFIG_OPTION, array() );
		if ( ! is_array( $current ) ) {
			$current = array();
		}
		if ( ! current_user_can( 'manage_options' ) || ! is_array( $input ) ) {
			add_settings_error( 'wpia_ai_settings', 'wpia_invalid_submission', __( 'La configuration reçue est invalide.', 'plugin-wordpress-ia' ), 'error' );
			return $this->configurationOption( $current );
		}

		$catalog = AIProviderCatalog::all();
		$type    = sanitize_key( $this->arrayString( $input, 'provider_type' ) );
		if ( '' === $type ) {
			$type = $this->getProviderType();
		}
		if ( ! isset( $catalog[ $type ] ) ) {
			add_settings_error( 'wpia_ai_settings', 'wpia_invalid_provider', __( 'Le fournisseur sélectionné est invalide.', 'plugin-wordpress-ia' ), 'error' );
			return $this->configurationOption( $current );
		}

		// 2. Lecture des champs. Un champ vide reprend la valeur enregistrée, mais
		// seulement si le fournisseur n'a pas changé : l'URL ou le modèle d'OpenAI
		// n'ont pas de sens pour Anthropic. Sinon, on prend la valeur du catalogue.
		$current_rows = $this->getConfigurationRows();
		$same_provider = $type === $this->getProviderType();
		$url_input    = $this->arrayString( $input, 'url_api' );
		$url          = '' !== trim( $url_input )
			? esc_url_raw( $url_input )
			: ( $same_provider && ! empty( $current_rows['provider']['url_api'] ) ? (string) $current_rows['provider']['url_api'] : $catalog[ $type ]['url'] );
		$model        = sanitize_text_field( $this->arrayString( $input, 'model' ) );
		if ( '' === $model ) {
			$model = $same_provider && ! empty( $current_rows['chatbot']['modele'] )
				? (string) $current_rows['chatbot']['modele']
				: $catalog[ $type ]['model'];
		}
		// Cadrage et consignes : validés champ par champ (refus ciblé), donc hors du
		// refus global de l'étape 3. Les champs absents gardent leur valeur actuelle.
		$chatbot_actuel = is_array( $current_rows['chatbot'] ) ? $current_rows['chatbot'] : array();
		$cadrage        = ( new CadrageSanitizer() )->traiter(
			array_intersect_key( wp_unslash( $input ), array_flip( CadrageSanitizer::CHAMPS ) ),
			$chatbot_actuel,
			(int) AdminSettings::get()['prompt_admin_max_tokens']
		);
		$max_input  = $this->arrayString( $input, 'max_tokens' );
		$temp_input = $this->arrayString( $input, 'temperature' );
		$max        = '' !== $max_input ? filter_var( $max_input, FILTER_VALIDATE_INT ) : ( $same_provider && ! empty( $current_rows['chatbot']['max_tokens'] ) ? (int) $current_rows['chatbot']['max_tokens'] : 1024 );
		$temp       = '' !== $temp_input ? filter_var( $temp_input, FILTER_VALIDATE_FLOAT ) : ( $same_provider && isset( $current_rows['chatbot']['temperature'] ) ? (float) $current_rows['chatbot']['temperature'] : 0.3 );
		// Clé API : un champ vide signifie « conserver la clé actuelle », pas « l'effacer ».
		// L'effacement passe par la case à cocher clear_api_key.
		$new_key    = trim( $this->arrayString( $input, 'api_key' ) );
		$clear_key  = '1' === $this->arrayString( $input, 'clear_api_key' );

		// 3. Validation. filter_var() renvoie false pour une saisie non numérique.
		// Les longueurs maximales bornent ce qui est stocké en base et envoyé au fournisseur.
		if ( strlen( $url ) > 2048 || strlen( $model ) > 191 || strlen( $new_key ) > 4096 || ! $this->validProviderUrl( $type, $url ) || '' === $model || false === $max || $max < 1 || $max > 128000 || false === $temp || $temp < 0 || $temp > 2 ) {
			add_settings_error( 'wpia_ai_settings', 'wpia_invalid_ai_settings', __( 'Vérifiez l’URL, le modèle, les limites et la température. Le modèle doit respecter la longueur maximale.', 'plugin-wordpress-ia' ), 'error' );
			return $this->configurationOption( $current );
		}

		global $wpdb;
		$providers   = new FournisseurIARepository( $wpdb );
		$accounts    = new CompteApiRepository( $wpdb );
		$chatbots    = new ChatbotRepository( $wpdb );
		$ids         = $this->getConfigurationIds();
		$old_account = ! empty( $ids['account_id'] ) ? $accounts->getById( (int) $ids['account_id'] ) : null;
		$cipher      = new SecretCipher();

		// 4. Clé API. On refuse d'aller plus loin si le chiffrement est indisponible
		// alors qu'il faudrait chiffrer : une nouvelle clé, ou une ancienne clé
		// stockée en clair à migrer. Une clé ne doit jamais être écrite en clair.
		if ( ( '' !== $new_key || ( ! $clear_key && is_array( $old_account ) && ! empty( $old_account['api_key'] ) && ! $cipher->isEncrypted( (string) $old_account['api_key'] ) ) ) && ! $cipher->isAvailable() ) {
			add_settings_error( 'wpia_ai_settings', 'wpia_encryption_unavailable', __( 'Le chiffrement n’est pas disponible ; la clé API n’a pas été enregistrée.', 'plugin-wordpress-ia' ), 'error' );
			return $this->configurationOption( $current );
		}

		try {
			// Valeur finale de la clé :
			// - case « supprimer » cochée : chaîne vide ;
			// - nouvelle clé saisie : elle est chiffrée ;
			// - sinon, même fournisseur : l'ancienne clé est conservée, et rechiffrée
			//   si elle date d'avant le chiffrement (decrypt() rend telle quelle une
			//   valeur en clair) ;
			// - changement de fournisseur sans nouvelle clé : chaîne vide, car la clé
			//   d'un autre fournisseur ne servirait à rien.
			$stored_key = '';
			if ( ! $clear_key ) {
				if ( '' !== $new_key ) {
					$stored_key = $cipher->encrypt( $new_key );
				} elseif ( $type === $this->getProviderType() && is_array( $old_account ) && ! empty( $old_account['api_key'] ) ) {
					$existing  = (string) $old_account['api_key'];
					$stored_key = $cipher->isEncrypted( $existing ) ? $existing : $cipher->encrypt( $cipher->decrypt( $existing ) );
				}
			}

			// 5. Écriture. Les trois lignes dépendent les unes des autres (chatbot →
			// compte API → fournisseur) : soit tout est enregistré, soit rien.
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				throw new RuntimeException( 'Unable to start the AI configuration transaction.' );
			}

			try {
				$provider_data = array(
					'designation' => $catalog[ $type ]['label'],
					'url_api'     => $url,
					'actif'       => 1,
				);
				$provider_id = $this->saveEntity( $providers, (int) ( $ids['provider_id'] ?? 0 ), $provider_data );

				$account_data = array(
					'fournisseur_id' => $provider_id,
					'api_key'        => $stored_key,
					'commentaire'    => '',
					'actif'          => 1,
				);
				$account_id = $this->saveEntity( $accounts, (int) ( $ids['account_id'] ?? 0 ), $account_data );

				$chatbot_data = array(
					'designation'   => __( 'Chatbot principal', 'plugin-wordpress-ia' ),
					'description'   => '',
					'compte_api_id' => $account_id,
					'modele'        => $model,
					'max_tokens'    => (int) $max,
					'temperature'   => (float) $temp,
					'actif'         => 1,
				) + $cadrage['valeurs'];
				// Le marqueur témoin est posé une fois, jamais remplacé.
				if ( '' === trim( (string) ( $chatbot_actuel['marqueur_temoin'] ?? '' ) ) ) {
					$chatbot_data['marqueur_temoin'] = CadrageSanitizer::nouveauMarqueur();
				}
				$chatbot_id = $this->saveEntity( $chatbots, (int) ( $ids['chatbot_id'] ?? 0 ), $chatbot_data );

				if ( false === $wpdb->query( 'COMMIT' ) ) {
					throw new RuntimeException( 'Unable to commit the AI configuration.' );
				}
			} catch ( RuntimeException $exception ) {
				$wpdb->query( 'ROLLBACK' );
				throw $exception;
			}
		} catch ( RuntimeException $exception ) {
			$this->log( 'error', 'application', $exception->getMessage() );
			add_settings_error( 'wpia_ai_settings', 'wpia_save_failed', __( 'La configuration n’a pas pu être enregistrée. Consultez les journaux.', 'plugin-wordpress-ia' ), 'error' );
			return $this->configurationOption( $current );
		}

		// Le dernier test de connexion ne vaut plus pour la nouvelle configuration.
		delete_option( 'wpia_api_test_result' );
		foreach ( $cadrage['messages'] as $champ => $message ) {
			add_settings_error( 'wpia_ai_settings', 'wpia_cadrage_' . $champ, $message, 'error' );
		}
		add_settings_error(
			'wpia_ai_settings',
			'wpia_settings_saved',
			empty( $cadrage['messages'] )
				? __( 'Configuration enregistrée.', 'plugin-wordpress-ia' )
				: __( 'Configuration enregistrée, sauf les champs refusés ci-dessus.', 'plugin-wordpress-ia' ),
			empty( $cadrage['messages'] ) ? 'success' : 'warning'
		);

		return array(
			'provider_type' => $type,
			'provider_id'   => $provider_id,
			'account_id'    => $account_id,
			'chatbot_id'    => $chatbot_id,
		);
	}

	/* =====================================================================
	 * 4. Actions admin-post (formulaires POST, terminées par redirect())
	 * ===================================================================== */

	/**
	 * Teste la connexion au fournisseur en listant ses modèles. Aucune génération
	 * n'est demandée, donc aucun token n'est consommé. Le résultat est mémorisé
	 * (saveTestResult()) pour être affiché sur le tableau de bord.
	 */
	public function testAIConnection(): void {
		$this->authorize();
		check_admin_referer( 'wpia_test_ai' );
		$rows = $this->getConfigurationRows();

		// Ollama tourne en local et ne demande pas de clé API.
		if ( empty( $rows['provider']['url_api'] ) || empty( $rows['chatbot']['modele'] ) || ! is_array( $rows['account'] ) || ( 'ollama' !== $this->getProviderType() && empty( $rows['account']['api_key'] ) ) ) {
			$this->saveTestResult( false, __( 'Configuration incomplète : fournisseur, modèle et clé API sont requis.', 'plugin-wordpress-ia' ) );
			$this->redirect( self::PAGE_AI, 'test_failed' );
		}

		$type = $this->getProviderType();
		try {
			// La clé n'est déchiffrée qu'ici, au moment de l'appel, et n'est jamais journalisée.
			$key      = ( new SecretCipher() )->decrypt( (string) $rows['account']['api_key'] );
			$settings = AdminSettings::get();
			$result   = $this->performConnectionTest( $type, (string) $rows['provider']['url_api'], $key, (int) $settings['api_timeout'] );
			if ( is_wp_error( $result ) ) {
				// Erreur réseau (DNS, délai, URL refusée…). Seul le code d'erreur est
				// journalisé : le message de WordPress pourrait contenir l'URL complète.
				$message = __( 'Le fournisseur n’a pas répondu au test. Vérifiez l’URL, la clé et les journaux.', 'plugin-wordpress-ia' );
				$this->saveTestResult( false, $message );
				$this->log( 'error', 'api', $message . ' Error code: ' . sanitize_key( $result->get_error_code() ) );
				$this->redirect( self::PAGE_AI, 'test_failed' );
			}

			$status = (int) wp_remote_retrieve_response_code( $result );
			if ( $status < 200 || $status >= 300 ) {
				$message = sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Le test de connexion a échoué (HTTP %d).', 'plugin-wordpress-ia' ),
					$status
				);
				$this->saveTestResult( false, $message );
				$this->log( 'error', 'api', $message );
				$this->redirect( self::PAGE_AI, 'test_failed' );
			}

			$this->saveTestResult( true, __( 'Connexion testée avec succès.', 'plugin-wordpress-ia' ) );
			$this->log( 'info', 'api', __( 'Connection test succeeded.', 'plugin-wordpress-ia' ) );
			$this->redirect( self::PAGE_AI, 'test_succeeded' );
		} catch ( RuntimeException $exception ) {
			$this->saveTestResult( false, __( 'Impossible de déchiffrer la clé ou d’exécuter le test. Vérifiez les salts WordPress.', 'plugin-wordpress-ia' ) );
			$this->log( 'error', 'security', $exception->getMessage() );
			$this->redirect( self::PAGE_AI, 'test_failed' );
		}
	}

	/**
	 * Téléverse un document Markdown : DocumentStorage le valide et l'écrit chiffré
	 * sur le disque, puis la ligne wpia_document est créée et le document est ajouté
	 * en fin de liste du chatbot actif.
	 *
	 * Le fichier est écrit avant la transaction : si l'enregistrement en base échoue,
	 * il est supprimé pour ne pas laisser de fichier orphelin.
	 */
	public function uploadDocument(): void {
		$this->authorize();
		check_admin_referer( 'wpia_upload_document' );

		try {
			$file = isset( $_FILES['wpia_markdown'] ) && is_array( $_FILES['wpia_markdown'] ) ? $_FILES['wpia_markdown'] : array();
			// Vérifie la forme du tableau $_FILES. Le contenu (extension, taille,
			// encodage) est contrôlé par DocumentStorage::storeUpload().
			if ( ! isset( $file['name'], $file['tmp_name'], $file['size'], $file['error'] ) || ! is_string( $file['name'] ) || ! is_string( $file['tmp_name'] ) || ! is_numeric( $file['size'] ) || ! is_numeric( $file['error'] ) ) {
				throw new RuntimeException( 'The uploaded document is invalid.' );
			}
			$store = new DocumentStorage( new SecretCipher() );
			$data  = $store->storeUpload( $file );
			global $wpdb;
			$repository = new DocumentRepository( $wpdb );
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				$store->delete( $data['path'] );
				throw new RuntimeException( 'Unable to start the document registration transaction.' );
			}
			try {
				$designation = sanitize_text_field( pathinfo( sanitize_file_name( (string) $file['name'] ), PATHINFO_FILENAME ) );
				if ( '' === $designation ) {
					$designation = __( 'Document Markdown', 'plugin-wordpress-ia' );
				}
				// Le document est enregistré en « pending » : DocumentIndexer le passe
				// à « ready » une fois les sections créées (après le COMMIT ci-dessous).
				$id = $repository->create(
					array(
						'designation'       => $designation,
						'description'       => '',
						'fichier'           => $data['path'],
						'hash'              => $data['hash'],
						'taille_tokens'     => TokenEstimator::estimer( $data['content'] ),
						'taille_octets'     => $data['size'],
						'date_ajout'        => current_time( 'mysql', true ),
						'statut_indexation' => 'pending',
						'actif'             => 1,
					)
				);

				$ids = $this->getConfigurationIds();
				if ( ! empty( $ids['chatbot_id'] ) ) {
					( new ChatbotDocumentRepository( $wpdb ) )->append( (int) $ids['chatbot_id'], $id );
				}

				if ( false === $wpdb->query( 'COMMIT' ) ) {
					throw new RuntimeException( 'Unable to commit the document registration.' );
				}
			} catch ( RuntimeException $exception ) {
				$wpdb->query( 'ROLLBACK' );
				$store->delete( $data['path'] );
				throw $exception;
			}

			$this->log( 'info', 'document', 'Markdown document uploaded and stored encrypted.' );

			// L'indexation a lieu hors transaction : DocumentSectionRepository ouvre
			// la sienne. En cas d'échec, le document est conservé en statut « error ».
			try {
				DocumentIndexer::create( $wpdb )->indexer( $id, $this->sectionMaxTokens() );
			} catch ( RuntimeException $exception ) {
				$this->log( 'error', 'document', $exception->getMessage() );
				$this->redirect( self::PAGE_DOCUMENTS, 'document_index_failed' );
			}

			$this->redirect( self::PAGE_DOCUMENTS, 'document_uploaded' );
		} catch ( RuntimeException $exception ) {
			$this->log( 'error', 'document', $exception->getMessage() );
			$this->redirect( self::PAGE_DOCUMENTS, 'document_failed' );
		}
	}

	/**
	 * Supprime un document : le fichier chiffré, ses liens avec les chatbots, puis
	 * sa ligne wpia_document.
	 *
	 * Attention : ces étapes ne sont pas dans une transaction et le fichier est
	 * supprimé en premier. Si l'une des suppressions en base échoue, la ligne reste
	 * en base mais son fichier n'existe plus.
	 */
	public function deleteDocument(): void {
		$this->authorize();
		$id = absint( $this->requestString( $_POST, 'document_id' ) );
		// Le nonce inclut l'identifiant : un nonce valable pour un document ne permet
		// pas d'en supprimer un autre. Même principe pour les actions suivantes.
		check_admin_referer( 'wpia_delete_document_' . $id );
		if ( $id < 1 ) {
			$this->redirect( self::PAGE_DOCUMENTS, 'document_not_found' );
		}
		global $wpdb;

		try {
			$repository = new DocumentRepository( $wpdb );
			$row        = $repository->getById( $id );
			if ( ! is_array( $row ) ) {
				$this->redirect( self::PAGE_DOCUMENTS, 'document_not_found' );
			}
			( new DocumentStorage( new SecretCipher() ) )->delete( (string) $row['fichier'] );
			if ( false === $wpdb->delete( $wpdb->prefix . 'wpia_chatbot_document', array( 'document_id' => $id ), array( '%d' ) ) ) {
				throw new RuntimeException( 'Unable to remove document priority links.' );
			}
			( new DocumentSectionRepository( $wpdb ) )->deleteByDocument( $id );
			$repository->delete( $id );
			$this->log( 'info', 'document', 'Markdown document deleted.' );
			$this->redirect( self::PAGE_DOCUMENTS, 'document_deleted' );
		} catch ( RuntimeException $exception ) {
			$this->log( 'error', 'document', $exception->getMessage() );
			$this->redirect( self::PAGE_DOCUMENTS, 'document_failed' );
		}
	}

	/**
	 * « Réindexer » : relit et déchiffre le fichier, le redécoupe en sections et
	 * remplace les anciennes (DocumentIndexer). Un échec passe le document en
	 * statut « error ».
	 */
	public function reindexDocument(): void {
		$this->authorize();
		$id = absint( $this->requestString( $_POST, 'document_id' ) );
		check_admin_referer( 'wpia_reindex_document_' . $id );
		if ( $id < 1 ) {
			$this->redirect( self::PAGE_DOCUMENTS, 'document_not_found' );
		}
		global $wpdb;

		try {
			if ( ! is_array( ( new DocumentRepository( $wpdb ) )->getById( $id ) ) ) {
				$this->redirect( self::PAGE_DOCUMENTS, 'document_not_found' );
			}
			DocumentIndexer::create( $wpdb )->indexer( $id, $this->sectionMaxTokens() );
			$this->log( 'info', 'document', 'Markdown document indexed.' );
			$this->redirect( self::PAGE_DOCUMENTS, 'document_reindexed' );
		} catch ( RuntimeException | InvalidArgumentException $exception ) {
			$this->log( 'error', 'document', $exception->getMessage() );
			$this->redirect( self::PAGE_DOCUMENTS, 'document_failed' );
		}
	}

	/**
	 * Monte ou descend un document d'une position dans l'ordre du chatbot actif.
	 * L'ordre décide de la priorité des documents dans le contexte envoyé à l'IA.
	 */
	public function moveDocument(): void {
		$this->authorize();
		$id        = absint( $this->requestString( $_POST, 'document_id' ) );
		$direction = sanitize_key( $this->requestString( $_POST, 'direction' ) );
		check_admin_referer( 'wpia_move_document_' . $id );
		if ( ! in_array( $direction, array( 'up', 'down' ), true ) || $id < 1 ) {
			$this->redirect( self::PAGE_DOCUMENTS, 'document_failed' );
		}

		$ids = $this->getConfigurationIds();
		if ( empty( $ids['chatbot_id'] ) ) {
			$this->redirect( self::PAGE_DOCUMENTS, 'no_chatbot' );
		}

		try {
			global $wpdb;
			( new ChatbotDocumentRepository( $wpdb ) )->move( (int) $ids['chatbot_id'], $id, $direction );
			$this->redirect( self::PAGE_DOCUMENTS, 'priority_saved' );
		} catch ( RuntimeException | InvalidArgumentException $exception ) {
			$this->log( 'error', 'document', $exception->getMessage() );
			$this->redirect( self::PAGE_DOCUMENTS, 'document_failed' );
		}
	}

	/**
	 * Associe un document actif, pas encore lié, au chatbot actif, en fin de liste.
	 */
	public function assignDocument(): void {
		$this->authorize();
		$id = absint( $this->requestString( $_POST, 'document_id' ) );
		check_admin_referer( 'wpia_assign_document_' . $id );
		$ids = $this->getConfigurationIds();
		if ( $id < 1 || empty( $ids['chatbot_id'] ) ) {
			$this->redirect( self::PAGE_DOCUMENTS, 'no_chatbot' );
		}

		try {
			global $wpdb;
			$document = ( new DocumentRepository( $wpdb ) )->getById( $id );
			if ( ! is_array( $document ) || 1 !== (int) $document['actif'] ) {
				$this->redirect( self::PAGE_DOCUMENTS, 'document_not_found' );
			}

			$role = sanitize_key( $this->requestString( $_POST, 'role' ) );
			if ( '' === $role ) {
				$role = ChatbotDocument::ROLE_COMPLET;
			}
			if ( ! ChatbotDocument::isValidRole( $role ) ) {
				$this->redirect( self::PAGE_DOCUMENTS, 'document_failed' );
			}
			if ( ChatbotDocument::ROLE_CONTEXTE === $role ) {
				$this->assertContextAccepts( (int) $ids['chatbot_id'], $id );
			}

			( new ChatbotDocumentRepository( $wpdb ) )->append( (int) $ids['chatbot_id'], $id, $role );
			$this->redirect( self::PAGE_DOCUMENTS, 'document_assigned' );
		} catch ( RuntimeException | InvalidArgumentException $exception ) {
			$this->log( 'error', 'document', $exception->getMessage() );
			$this->redirect( self::PAGE_DOCUMENTS, 'document_failed' );
		}
	}

	/**
	 * Change le rôle (Contexte / Complet) d'un document associé au chatbot actif.
	 * Passer en « Contexte » est refusé si le contexte dépasserait sa limite : il
	 * n'est jamais tronqué, donc le refus se fait ici, à l'action de l'admin.
	 */
	public function setDocumentRole(): void {
		$this->authorize();
		$id = absint( $this->requestString( $_POST, 'document_id' ) );
		check_admin_referer( 'wpia_set_document_role_' . $id );
		$role = sanitize_key( $this->requestString( $_POST, 'role' ) );
		$ids  = $this->getConfigurationIds();
		if ( $id < 1 || empty( $ids['chatbot_id'] ) ) {
			$this->redirect( self::PAGE_DOCUMENTS, 'no_chatbot' );
		}
		if ( ! ChatbotDocument::isValidRole( $role ) ) {
			$this->redirect( self::PAGE_DOCUMENTS, 'document_failed' );
		}

		try {
			global $wpdb;
			$associations = new ChatbotDocumentRepository( $wpdb );
			if ( ! $associations->hasDocument( (int) $ids['chatbot_id'], $id ) ) {
				$this->redirect( self::PAGE_DOCUMENTS, 'document_not_found' );
			}
			if ( ChatbotDocument::ROLE_CONTEXTE === $role ) {
				$this->assertContextAccepts( (int) $ids['chatbot_id'], $id );
			}
			$associations->setRole( (int) $ids['chatbot_id'], $id, $role );
			$this->redirect( self::PAGE_DOCUMENTS, 'role_saved' );
		} catch ( RuntimeException | InvalidArgumentException $exception ) {
			$this->log( 'error', 'document', $exception->getMessage() );
			$this->redirect( self::PAGE_DOCUMENTS, 'document_failed' );
		}
	}

	/**
	 * Redirige avec un message si le document ne peut pas rejoindre le contexte :
	 * pas encore indexé (taille inconnue) ou contexte au-delà de sa limite.
	 */
	private function assertContextAccepts( int $chatbot_id, int $document_id ): void {
		global $wpdb;
		$sections = new DocumentSectionRepository( $wpdb );
		$tokens   = $sections->tokensForDocument( $document_id );
		if ( $tokens < 1 ) {
			$this->redirect( self::PAGE_DOCUMENTS, 'context_not_indexed' );
		}

		$autres = $sections->tokensByChatbot( $chatbot_id );
		unset( $autres[ $document_id ] );
		$actuel = ContextBudget::totaux( $autres )['contexte'];
		if ( ! ContextBudget::accepteContexte( $actuel, $tokens, (int) AdminSettings::get()['context_fixed_max_tokens'] ) ) {
			$this->redirect( self::PAGE_DOCUMENTS, 'context_too_long' );
		}
	}

	/**
	 * Supprime une entrée de journal. Un identifiant inconnu (0 ligne supprimée)
	 * est signalé comme « introuvable ».
	 */
	public function deleteLog(): void {
		$this->authorize();
		$id = absint( $this->requestString( $_POST, 'log_id' ) );
		check_admin_referer( 'wpia_delete_log_' . $id );
		if ( $id < 1 ) {
			$this->redirect( self::PAGE_LOGS, 'log_not_found' );
		}

		global $wpdb;
		try {
			if ( 0 === ( new LogRepository( $wpdb ) )->delete( $id ) ) {
				$this->redirect( self::PAGE_LOGS, 'log_not_found' );
			}
		} catch ( RuntimeException $exception ) {
			$this->log( 'error', 'application', $exception->getMessage() );
			$this->redirect( self::PAGE_LOGS, 'log_delete_failed' );
		}
		$this->redirect( self::PAGE_LOGS, 'log_deleted' );
	}

	/**
	 * L'admin confirme avoir repris ses secrets après un changement de clé :
	 * l'empreinte de la clé courante remplace l'ancienne.
	 */
	public function acknowledgeKeyChange(): void {
		$this->authorize();
		check_admin_referer( 'wpia_acknowledge_key_change' );

		if ( ! ( new KeyFingerprint() )->record() ) {
			$this->redirect( self::PAGE_SECURITY, 'encryption_unavailable' );
		}
		$this->log( 'info', 'security', 'The administrator acknowledged an encryption key change.' );
		$this->redirect( self::PAGE_SECURITY, 'key_acknowledged' );
	}

	/* =====================================================================
	 * 5. Utilitaires privés
	 * ===================================================================== */

	/**
	 * Arrête la requête si l'utilisateur n'a pas `manage_options`. À appeler en
	 * premier dans chaque page et chaque action : un nonce ne vérifie pas les droits.
	 */
	private function authorize(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			$this->log( 'warning', 'security', 'An administration request was denied because the user lacks the required capability.' );
			wp_die( esc_html__( 'Vous n’avez pas les droits nécessaires pour accéder à cette page.', 'plugin-wordpress-ia' ) );
		}
	}

	/**
	 * Identifiants de la configuration active, lus dans CONFIG_OPTION. Une valeur
	 * absente vaut 0, ce qui signifie « pas encore configuré ».
	 *
	 * @return array<string, int>
	 */
	private function getConfigurationIds(): array {
		$ids = get_option( self::CONFIG_OPTION, array() );
		if ( ! is_array( $ids ) ) {
			return array();
		}

		return array(
			'provider_id' => isset( $ids['provider_id'] ) ? absint( $ids['provider_id'] ) : 0,
			'account_id'  => isset( $ids['account_id'] ) ? absint( $ids['account_id'] ) : 0,
			'chatbot_id'  => isset( $ids['chatbot_id'] ) ? absint( $ids['chatbot_id'] ) : 0,
		);
	}

	/**
	 * Type du fournisseur actif (clé de AIProviderCatalog). Si CONFIG_OPTION ne le
	 * contient pas, on lit l'ancienne option `wpia_provider_type`, conservée pour
	 * les installations antérieures. Un type inconnu retombe sur `openai`.
	 */
	private function getProviderType(): string {
		$configuration = get_option( self::CONFIG_OPTION, array() );
		$type          = is_array( $configuration ) && isset( $configuration['provider_type'] ) && is_string( $configuration['provider_type'] )
			? sanitize_key( $configuration['provider_type'] )
			: sanitize_key( (string) get_option( 'wpia_provider_type', 'openai' ) );

		return isset( AIProviderCatalog::all()[ $type ] ) ? $type : 'openai';
	}

	/**
	 * Lit une valeur texte du formulaire de configuration, sans slashes ajoutés par
	 * WordPress. Une clé absente ou non textuelle (tableau injecté…) donne ''.
	 * Le nettoyage (sanitize_*) reste à faire par l'appelant.
	 *
	 * @param array<string, mixed> $input
	 */
	private function arrayString( array $input, string $key ): string {
		if ( ! isset( $input[ $key ] ) || ! is_string( $input[ $key ] ) ) {
			return '';
		}

		return wp_unslash( $input[ $key ] );
	}

	/**
	 * Valeur à renvoyer à l'API Settings quand l'enregistrement est refusé :
	 * l'option actuelle, ramenée à sa forme attendue. L'option reste ainsi inchangée.
	 *
	 * @param array<string, mixed> $current
	 * @return array<string, int|string>
	 */
	private function configurationOption( array $current ): array {
		return array(
			'provider_type' => $this->getProviderType(),
			'provider_id'   => isset( $current['provider_id'] ) ? absint( $current['provider_id'] ) : 0,
			'account_id'    => isset( $current['account_id'] ) ? absint( $current['account_id'] ) : 0,
			'chatbot_id'    => isset( $current['chatbot_id'] ) ? absint( $current['chatbot_id'] ) : 0,
		);
	}

	/**
	 * Lignes complètes de la configuration active : clés `provider`, `account` et
	 * `chatbot`, chacune à null si elle n'existe pas. La clé API de `account` est
	 * celle stockée, donc chiffrée.
	 *
	 * @return array<string, array<string, mixed>|null>
	 */
	private function getConfigurationRows(): array {
		global $wpdb;
		$ids       = $this->getConfigurationIds();
		$providers = new FournisseurIARepository( $wpdb );
		$accounts  = new CompteApiRepository( $wpdb );
		$chatbots  = new ChatbotRepository( $wpdb );

		return array(
			'provider' => ! empty( $ids['provider_id'] ) ? $providers->getById( $ids['provider_id'] ) : null,
			'account'  => ! empty( $ids['account_id'] ) ? $accounts->getById( $ids['account_id'] ) : null,
			'chatbot'  => ! empty( $ids['chatbot_id'] ) ? $chatbots->getById( $ids['chatbot_id'] ) : null,
		);
	}

	/**
	 * Met à jour la ligne $id si elle existe encore, sinon en crée une. Renvoie
	 * l'identifiant final. Couvre le cas où une ligne a été supprimée alors que
	 * CONFIG_OPTION pointe toujours vers elle.
	 *
	 * @param array<string, scalar> $data
	 */
	private function saveEntity( object $repository, int $id, array $data ): int {
		if ( $id > 0 && null !== $repository->getById( $id ) ) {
			$repository->update( $id, $data );
			return $id;
		}

		return $repository->create( $data );
	}

	/**
	 * Règles d'URL du fournisseur :
	 * - jamais d'identifiants, de paramètres ni d'ancre dans l'URL ;
	 * - Ollama : `http` autorisé, mais uniquement vers la machine locale ;
	 * - autres fournisseurs : `https` obligatoire, pour ne jamais envoyer la clé en clair.
	 */
	private function validProviderUrl( string $type, string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}

		if ( 'ollama' === $type ) {
			return 'http' === strtolower( $parts['scheme'] )
				&& in_array( strtolower( $parts['host'] ), array( 'localhost', '127.0.0.1', '[::1]', '::1' ), true );
		}

		return 'https' === strtolower( $parts['scheme'] );
	}

	/**
	 * Appelle le point de terminaison qui liste les modèles (`/api/tags` pour Ollama,
	 * `/models` pour les autres), avec l'en-tête d'authentification propre au fournisseur.
	 *
	 * Ollama passe par wp_remote_get() parce que wp_safe_remote_get() refuse
	 * `localhost`. Les autres passent par wp_safe_remote_get(), qui bloque les
	 * adresses internes (protection SSRF). Les redirections sont désactivées, et la
	 * réponse est limitée à 64 Ko et le délai à 120 s.
	 *
	 * @return array|\WP_Error
	 */
	private function performConnectionTest( string $type, string $base_url, string $api_key, int $timeout ) {
		$endpoint = 'ollama' === $type ? '/api/tags' : '/models';
		$url      = untrailingslashit( $base_url ) . $endpoint;
		$headers  = array( 'Accept' => 'application/json' );

		if ( 'anthropic' === $type ) {
			$headers['x-api-key']         = $api_key;
			$headers['anthropic-version'] = '2023-06-01';
		} elseif ( 'ollama' !== $type ) {
			$headers['Authorization'] = 'Bearer ' . $api_key;
		}

		$args = array(
			'timeout'             => max( 1, min( 120, $timeout ) ),
			'redirection'         => 0,
			'headers'             => $headers,
			'limit_response_size' => 65536,
		);

		return 'ollama' === $type
			? wp_remote_get( $url, $args )
			: wp_safe_remote_get( $url, $args );
	}

	/**
	 * Mémorise le résultat du dernier test de connexion, affiché sur le tableau de
	 * bord et la page Configuration IA. Option non chargée automatiquement (`false`).
	 */
	private function saveTestResult( bool $success, string $message ): void {
		update_option(
			'wpia_api_test_result',
			array(
				'success' => $success,
				'message' => sanitize_text_field( $message ),
				'date'    => current_time( 'mysql' ),
			),
			false
		);
	}

	/**
	 * Ajoute une entrée à wpia_log. Ne jamais y passer de clé API ni le contenu
	 * d'un document.
	 */
	private function log( string $level, string $category, string $message ): void {
		global $wpdb;
		( new LogRepository( $wpdb ) )->create( $level, $category, $message );
	}

	/**
	 * Redirige vers une page du plugin avec un code de message (voir renderNotice()),
	 * puis arrête le script. Le code qui suit un appel n'est jamais exécuté.
	 */
	private function redirect( string $page, string $notice ): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => $page,
					'wpia_notice' => $notice,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Affiche le message correspondant au paramètre `wpia_notice` de l'URL. Seuls
	 * les codes de cette liste fermée produisent un message, avec un texte fixe :
	 * l'URL ne permet donc pas d'injecter de contenu.
	 */
	private function renderNotice(): void {
		$notice = sanitize_key( $this->requestString( $_GET, 'wpia_notice' ) );
		$messages = array(
			'saved'                    => array( 'success', __( 'Configuration enregistrée.', 'plugin-wordpress-ia' ) ),
			'test_succeeded'           => array( 'success', __( 'Connexion testée avec succès.', 'plugin-wordpress-ia' ) ),
			'test_failed'              => array( 'error', __( 'Le test de connexion a échoué. Consultez le message de statut et les journaux.', 'plugin-wordpress-ia' ) ),
			'invalid_provider'         => array( 'error', __( 'Le fournisseur sélectionné est invalide.', 'plugin-wordpress-ia' ) ),
			'invalid_ai_settings'      => array( 'error', __( 'Vérifiez l’URL HTTPS, le modèle, le nombre de tokens et la température.', 'plugin-wordpress-ia' ) ),
			'encryption_unavailable'   => array( 'error', __( 'La configuration de chiffrement n’est pas disponible ; la clé n’a pas été enregistrée.', 'plugin-wordpress-ia' ) ),
			'save_failed'              => array( 'error', __( 'La configuration n’a pas pu être enregistrée. Consultez les journaux.', 'plugin-wordpress-ia' ) ),
			'document_uploaded'        => array( 'success', __( 'Document téléversé et protégé.', 'plugin-wordpress-ia' ) ),
			'document_deleted'         => array( 'success', __( 'Document supprimé.', 'plugin-wordpress-ia' ) ),
			'document_reindexed'       => array( 'success', __( 'Le document a été relu et découpé en sections.', 'plugin-wordpress-ia' ) ),
			'document_index_failed'    => array( 'error', __( 'Le document a été enregistré, mais son indexation a échoué. Consultez les journaux, puis réindexez-le.', 'plugin-wordpress-ia' ) ),
			'document_failed'          => array( 'error', __( 'L’opération documentaire a échoué. Consultez les journaux.', 'plugin-wordpress-ia' ) ),
			'document_not_found'       => array( 'error', __( 'Document introuvable.', 'plugin-wordpress-ia' ) ),
			'priority_saved'           => array( 'success', __( 'Priorité documentaire mise à jour.', 'plugin-wordpress-ia' ) ),
			'document_assigned'        => array( 'success', __( 'Document associé au chatbot.', 'plugin-wordpress-ia' ) ),
			'role_saved'               => array( 'success', __( 'Rôle du document mis à jour.', 'plugin-wordpress-ia' ) ),
			'context_too_long'         => array( 'error', __( 'Le contexte doit rester court ; placez le détail dans un document complet.', 'plugin-wordpress-ia' ) ),
			'context_not_indexed'      => array( 'error', __( 'Indexez le document avant d’en faire un contexte : sa taille est inconnue.', 'plugin-wordpress-ia' ) ),
			'no_chatbot'               => array( 'error', __( 'Configurez un chatbot avant de modifier les priorités.', 'plugin-wordpress-ia' ) ),
			'log_deleted'              => array( 'success', __( 'Journal supprimé.', 'plugin-wordpress-ia' ) ),
			'log_not_found'            => array( 'error', __( 'Journal introuvable.', 'plugin-wordpress-ia' ) ),
			'log_delete_failed'        => array( 'error', __( 'Le journal n’a pas pu être supprimé.', 'plugin-wordpress-ia' ) ),
			'key_acknowledged'         => array( 'success', __( 'La nouvelle clé de chiffrement est enregistrée comme référence.', 'plugin-wordpress-ia' ) ),
		);
		if ( isset( $messages[ $notice ] ) ) {
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $messages[ $notice ][0] ),
				esc_html( $messages[ $notice ][1] )
			);
		}
	}

	/*
	 * Petits formulaires POST d'une ligne de tableau. Chacun porte son nonce lié à
	 * l'identifiant, vérifié par l'action correspondante.
	 */

	/**
	 * Bouton d'action générique sur un document (réindexer, supprimer).
	 */
	private function renderDocumentAction( string $action, int $id, string $label ): void {
		?>
		<form class="wpia-inline-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>" />
			<input type="hidden" name="document_id" value="<?php echo esc_attr( (string) $id ); ?>" />
			<?php wp_nonce_field( $action . '_' . $id ); ?>
			<button class="button button-small" type="submit">
				<?php echo esc_html( $label ); ?>
			</button>
		</form>
		<?php
	}

	/**
	 * Bouton « Monter » (`up`) ou « Descendre » (`down`).
	 */
	private function renderMoveForm( int $id, string $direction ): void {
		$label = 'up' === $direction ? __( 'Monter', 'plugin-wordpress-ia' ) : __( 'Descendre', 'plugin-wordpress-ia' );
		?>
		<form class="wpia-inline-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wpia_move_document" />
			<input type="hidden" name="document_id" value="<?php echo esc_attr( (string) $id ); ?>" />
			<input type="hidden" name="direction" value="<?php echo esc_attr( $direction ); ?>" />
			<?php wp_nonce_field( 'wpia_move_document_' . $id ); ?>
			<button class="button button-small" type="submit"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Bouton « Associer au chatbot ».
	 */
	private function renderAssignForm( int $id ): void {
		?>
		<form class="wpia-inline-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wpia_assign_document" />
			<input type="hidden" name="document_id" value="<?php echo esc_attr( (string) $id ); ?>" />
			<?php wp_nonce_field( 'wpia_assign_document_' . $id ); ?>
			<label class="screen-reader-text" for="wpia-assign-role-<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'Rôle', 'plugin-wordpress-ia' ); ?></label>
			<select id="wpia-assign-role-<?php echo esc_attr( (string) $id ); ?>" name="role">
				<option value="complet"><?php esc_html_e( 'Complet', 'plugin-wordpress-ia' ); ?></option>
				<option value="contexte"><?php esc_html_e( 'Contexte', 'plugin-wordpress-ia' ); ?></option>
			</select>
			<button class="button button-small" type="submit"><?php esc_html_e( 'Associer au chatbot', 'plugin-wordpress-ia' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Sélecteur de rôle d'un document associé.
	 */
	private function renderRoleForm( int $id, string $role ): void {
		?>
		<form class="wpia-inline-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wpia_set_document_role" />
			<input type="hidden" name="document_id" value="<?php echo esc_attr( (string) $id ); ?>" />
			<?php wp_nonce_field( 'wpia_set_document_role_' . $id ); ?>
			<label class="screen-reader-text" for="wpia-role-<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'Rôle', 'plugin-wordpress-ia' ); ?></label>
			<select id="wpia-role-<?php echo esc_attr( (string) $id ); ?>" name="role">
				<option value="complet" <?php selected( $role, 'complet' ); ?>><?php esc_html_e( 'Complet', 'plugin-wordpress-ia' ); ?></option>
				<option value="contexte" <?php selected( $role, 'contexte' ); ?>><?php esc_html_e( 'Contexte', 'plugin-wordpress-ia' ); ?></option>
			</select>
			<button class="button button-small" type="submit"><?php esc_html_e( 'Appliquer', 'plugin-wordpress-ia' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Jauge en trois segments (contexte, documents complets, place restante), mode
	 * prévu, et avertissement non bloquant si le contexte dépasse sa limite
	 * (réindexation ou réglage abaissé : il est quand même envoyé en entier).
	 *
	 * @param array<string, mixed> $r Résultat de ContextBudget::resume().
	 */
	private function renderContextGauge( array $r, int $contexte_max ): void {
		$pct    = static function ( int $valeur ) use ( $r ): string {
			return number_format( 100 * $valeur / (int) $r['echelle'], 2, '.', '' );
		};
		$modes  = array(
			'aucun'     => __( 'Aucun document ne sera transmis.', 'plugin-wordpress-ia' ),
			'complet'   => __( 'Mode complet : tous les documents sont transmis en entier.', 'plugin-wordpress-ia' ),
			'selection' => __( 'Mode sélection : les documents complets dépassent le budget, seules les sections liées à la question sont transmises.', 'plugin-wordpress-ia' ),
		);
		?>
		<div class="wpia-gauge-block">
			<?php if ( $r['contexte_depasse'] ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: context tokens, 2: limit. */
							__( 'Le contexte fait %1$d tokens pour une limite de %2$d. Il est tout de même envoyé en entier, mais il réduit la place des documents complets : raccourcissez-le ou déplacez le détail dans un document complet.', 'plugin-wordpress-ia' ),
							(int) $r['contexte'],
							$contexte_max
						)
					);
					?>
				</p></div>
			<?php endif; ?>
			<?php if ( $r['budget_insuffisant'] ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php esc_html_e( 'Le contexte occupe tout le budget : aucun document complet n’est transmis. Augmentez le budget total dans les réglages ou raccourcissez le contexte.', 'plugin-wordpress-ia' ); ?>
				</p></div>
			<?php endif; ?>
			<div class="wpia-gauge" role="img" aria-label="<?php esc_attr_e( 'Répartition du budget de tokens des documents', 'plugin-wordpress-ia' ); ?>">
				<span class="wpia-gauge-contexte" style="width:<?php echo esc_attr( $pct( (int) $r['contexte'] ) ); ?>%"></span>
				<span class="wpia-gauge-complet" style="width:<?php echo esc_attr( $pct( (int) $r['complet_envoye'] ) ); ?>%"></span>
				<span class="wpia-gauge-libre" style="width:<?php echo esc_attr( $pct( (int) $r['libre'] ) ); ?>%"></span>
			</div>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: context tokens, 2: sent full documents tokens, 3: total full documents tokens, 4: free tokens, 5: budget. */
						__( 'Contexte : %1$d · Documents complets transmis : %2$d sur %3$d · Libre : %4$d · Budget : %5$d tokens.', 'plugin-wordpress-ia' ),
						(int) $r['contexte'],
						(int) $r['complet_envoye'],
						(int) $r['complet'],
						(int) $r['libre'],
						(int) $r['budget']
					)
				);
				?>
				<?php echo esc_html( $modes[ $r['mode'] ] ?? '' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Bouton « Supprimer » d'une entrée de journal.
	 */
	private function renderLogDeleteForm( int $id ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wpia_delete_log" />
			<input type="hidden" name="log_id" value="<?php echo esc_attr( (string) $id ); ?>" />
			<?php wp_nonce_field( 'wpia_delete_log_' . $id ); ?>
			<button class="button button-small" type="submit"><?php esc_html_e( 'Supprimer', 'plugin-wordpress-ia' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Libellé traduit d'un statut d'indexation (`pending`, `ready`, `error`).
	 */
	private function sectionMaxTokens(): int {
		return max( 1, (int) AdminSettings::get()['context_section_max_tokens'] );
	}

	private function documentStatusLabel( string $status ): string {
		$labels = array(
			'pending' => __( 'En attente', 'plugin-wordpress-ia' ),
			'ready'   => __( 'Indexé', 'plugin-wordpress-ia' ),
			'error'   => __( 'Erreur', 'plugin-wordpress-ia' ),
		);

		return $labels[ $status ] ?? __( 'Inconnu', 'plugin-wordpress-ia' );
	}

	/**
	 * Lit une valeur texte de $_GET ou $_POST, sans slashes. Même rôle que
	 * arrayString() : le nettoyage reste à faire par l'appelant.
	 *
	 * @param array<string, mixed> $source
	 */
	private function requestString( array $source, string $key ): string {
		if ( ! isset( $source[ $key ] ) || ! is_string( $source[ $key ] ) ) {
			return '';
		}

		return wp_unslash( $source[ $key ] );
	}
}
