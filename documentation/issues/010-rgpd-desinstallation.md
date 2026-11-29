# RGPD, désinstallation et clé de chiffrement

> Nouvelle issue créée lors de la revue du 2026-11-11. Elle regroupe des exigences de `claude.md` qu'aucune issue ne couvrait.
> Mise à jour le 2026-11-29 après confrontation avec le code, puis allégée : l'exportateur et l'effaceur RGPD, ainsi que l'écran « Sécurité » avec vérification complète des secrets, sont reportés à [0004](0004-prompt-initiale.md).
> **Correspondance GitHub :** à créer.

## Pourquoi cette issue

`claude.md` exige les points suivants, sans qu'aucune issue ne les porte :

- une constante de clé de chiffrement surchargeable dans `wp-config.php` ;
- la documentation de ce qui se passe quand les sels WordPress changent ;
- un texte pour la politique de confidentialité (`wp_add_privacy_policy_content`) ;
- un exportateur et un effaceur de données personnelles : **reportés à 0004** (voir « Hors périmètre »).

Par ailleurs, `uninstall.php`, prévu dans l'arborescence de #1, n'existe pas : désinstaller le plugin laisse 10 tables, des options et des fichiers chiffrés (`uploads/wpia-private/`). En multisite, ces résidus existent pour **chaque site** du réseau.

**Dépend de :** [005](005-appliquer_limite.md). Ne bloque pas le MVP (007), mais doit être livrée avant toute mise en ligne réelle.

## État du code au 2026-11-29

- **Trois dérivations de clé** à partir de `wp_salt('auth') . wp_salt('secure_auth')` :
  - `SecretCipher::getKey()` chiffre la clé API, les fichiers de documents et `document_section.contenu` ;
  - `SecretCipher::derive()` produit le HMAC des mots-clés d'indexation (`KeywordNormalizer`) ;
  - `VisitorIdentity::key()` produit le HMAC des IP et refait son propre `hash_hkdf`, sans passer par `SecretCipher`.
- `SecretCipher::isAvailable()` exige toujours `AUTH_KEY` et `SECURE_AUTH_KEY` d'au moins 32 caractères.
- **Aucun message n'est stocké côté serveur.** L'historique reste dans le `sessionStorage` du navigateur, et la date de limite atteinte dans le `localStorage` (`assets/js/chat.js`).
- **La purge des compteurs existe déjà.** `UsageRetentionManager` (cron `wpia_purge_usage`, quotidien) supprime les lignes `visiteur` et `session` inactives depuis `usage_retention_days` jours : 7 par défaut, entre 1 et 365.
- **Les documents** sont dans `uploads/wpia-private/` (en `0700`, avec un `.htaccess`). En multisite, c'est `uploads/sites/<id>/wpia-private/`.
- **Activation :** `PluginActivator::activate()` installe les tables du site courant uniquement. `MigrationManager` (sur `plugins_loaded`) les crée ensuite site par site, d'après `wpia_db_version`.

## Objectif

L'admin maîtrise la clé qui protège ses secrets et le sort de ses données à la désinstallation, y compris sur un réseau multisite. La politique de confidentialité du site décrit ce que fait le plugin.

## Décisions

| Sujet | Décision |
|---|---|
| Constante de clé | `WPIA_ENCRYPTION_KEY` dans `wp-config.php`. Si elle est définie, elle remplace les sels comme matériau HKDF pour **les trois dérivations** (chiffrement, HMAC des mots-clés, HMAC des IP), centralisées dans une seule méthode `SecretCipher::keyMaterial()`. Les contextes HKDF existants (`wpia-api-secret-v1`, etc.) ne changent pas : sans la constante, les installations actuelles restent lisibles. `claude.md` cite `MON_PLUGIN_ENCRYPTION_KEY` et `sodium secretbox` : le nom et l'algorithme (AES-256-GCM) sont à aligner (mise à jour à faire par Yohanan). |
| Constante invalide | Une constante définie mais de moins de 32 caractères est une **erreur de configuration**. `isAvailable()` renvoie `false` et une notice d'administration le signale. Pas de repli silencieux sur les sels : l'admin croirait sa clé en place, et la corriger plus tard rendrait tout illisible. |
| Disponibilité | Avec la constante valide, `isAvailable()` ne vérifie plus `AUTH_KEY` et `SECURE_AUTH_KEY`. |
| Changer de clé | Pas de rotation automatique. Une procédure documentée suffit : ressaisir la clé API, supprimer puis réimporter les documents (les réindexer ne suffit pas, car leur fichier est lui-même chiffré avec l'ancienne clé). Passer des sels à la constante sur un site existant **est** un changement de clé. |
| Détection d'un changement de clé | Une empreinte `hash('sha256', derive('wpia-key-check'))` est enregistrée dans l'option `wpia_key_fingerprint` à la première utilisation (`KeyFingerprint`). Si l'empreinte ne correspond plus, une notice d'administration indique que la clé a changé et renvoie à la procédure de reprise. L'empreinte n'est jamais écrasée automatiquement : l'admin confirme la reprise avec un bouton de la page Sécurité existante. Il n'y a pas de déchiffrement de tous les secrets. La page Sécurité affiche aussi une ligne « Origine de la clé : constante / sels », sans jamais afficher la clé. |
| Politique de confidentialité | Un texte proposé par `wp_add_privacy_policy_content`, sans exportateur ni effaceur pour l'instant. Les seules données reliées à un utilisateur (compteurs `u:<id>`) sont rares, car les visiteurs du chat sont en général anonymes, et elles sont purgées par la rétention existante. |
| Désinstallation | Option « Supprimer toutes les données à la désinstallation », **désactivée par défaut** pour éviter les pertes accidentelles. Elle est portée par la classe `UninstallSettings`, stockée dans sa propre option `wpia_uninstall_settings` (clé `delete_data_on_uninstall`, même formulaire que les limites) et lue **avant** toute suppression. Activée : `uninstall.php` supprime les tables `wpia_*` (trouvées par `SHOW TABLES LIKE`, ce qui inclut les sauvegardes de migration comme `wpia_limite_utilisation_old_110`), les options du plugin d'après une liste explicite (`Uninstaller::OPTIONS`, tenue à jour grâce à un test de garde) plutôt que par le motif `wpia_%`, qui toucherait aussi les options d'un autre plugin, les transients d'anti-rafale (`_transient_wpia_burst_%` et `_transient_timeout_wpia_burst_%`), les tâches cron du plugin et le dossier `wpia-private/` (suppression récursive sans suivre les liens symboliques). Désactivée : seules les tâches cron sont retirées. Avec un cache objet persistant, les transients ne sont pas énumérables : ils expirent d'eux-mêmes, ce qui est accepté. `uninstall.php` vérifie `WP_UNINSTALL_PLUGIN` et ne casse pas si `vendor/autoload.php` est absent. |
| Multisite | **Pris en charge pour le nettoyage.** L'option de désinstallation est **propre à chaque site**. `uninstall.php` parcourt tous les sites (`get_sites( array( 'fields' => 'ids', 'number' => 0 ) )`, `switch_to_blog()` / `restore_current_blog()`) et nettoie chacun selon son réglage, y compris ses crons. Le filtre `wpmu_drop_tables` ajoute les tables `wpia_*` d'un site supprimé du réseau, et `wp_uninitialize_site` supprime son dossier `wpia-private/` avec la même fonction que la désinstallation. La désactivation réseau ne parcourt pas les sites : les crons restants ne déclenchent aucun code et sont retirés à la désinstallation. |
| Multisite et clé | `wp-config.php` est partagé : tous les sites dérivent la même clé, et un secret chiffré sur un site se déchiffre sur un autre. Ce comportement est accepté et documenté. |

## Tâches

### Lot A : clé de chiffrement

1. `SecretCipher::keyMaterial()` : renvoie `WPIA_ENCRYPTION_KEY` si elle est définie, sinon les sels. `getKey()`, `derive()` et `VisitorIdentity` (qui passe désormais par `$cipher->derive()`) l'utilisent.
2. `isAvailable()` : chemin « constante » et chemin « sels » ; une constante trop courte rend le chiffrement indisponible ; notice d'administration.
3. Empreinte `wpia_key_fingerprint` et notice « clé modifiée » ; lignes « Origine de la clé » et « Contrôle de la clé », avec le bouton de confirmation, dans la page Sécurité.
4. Tests : chiffrement et déchiffrement par les deux chemins ; compatibilité des valeurs existantes sans la constante ; constante trop courte ; `VisitorIdentity` produit le même HMAC qu'avant sans la constante ; empreinte différente après un changement de constante.
5. Vérifier que `ContextBuilder` gère une section indéchiffrable sans planter et la journalise.

### Lot B : désinstallation

6. Réglage `delete_data_on_uninstall` dans `UninstallSettings` (désactivé par défaut, libellé explicite sur l'irréversibilité).
7. `uninstall.php` et `Uninstaller` : fonction de nettoyage d'un site, appelée pour chaque site en multisite.
8. Filtre `wpmu_drop_tables` et hook `wp_uninitialize_site`.

### Lot C : documentation et confidentialité

9. Texte de politique de confidentialité : compteurs d'usage, IP pseudonymisée par HMAC, historique gardé dans le `sessionStorage` du navigateur, date de limite gardée dans le `localStorage`, envoi des messages au fournisseur IA configuré, durées de conservation (`usage_retention_days`, rétention des journaux), portée par site en multisite.
10. `documentation/securite.md` : origine de la clé, effet d'un changement de sels ou de constante (y compris le passage des sels à la constante), procédure de reprise, sauvegarde (une sauvegarde de base est inutile sans la même clé), clé commune en multisite. 0004 complétera ce fichier pour les messages.

## Réalisation (2026-11-29)

- **Lot A :** `SecretCipher` (constante, `keySource()`, `hasInvalidConstant()`), `KeyFingerprint`, `VisitorIdentity` passant par `derive()`, notices et page Sécurité dans `AdminController`.
- **Lot B :** `UninstallSettings`, `Uninstaller`, `uninstall.php`, filtre `wpmu_drop_tables` et hook `wp_uninitialize_site` dans le fichier principal.
- **Lot C :** `PrivacyPolicy` (texte repris des durées configurées), [securite.md](../securite.md), mise à jour de [limites.md](../limites.md).
- **Revue de code :** quatre corrections.
  - La désinstallation ne supprime que les options du plugin (liste explicite) et ses transients d'anti-rafale.
  - La case de désinstallation résiste au double passage de `sanitize()` lors du premier `add_option()`.
  - Sans clé, un visiteur anonyme est refusé en 503 au lieu d'échapper au quota visiteur, ce qui touchait surtout Ollama.
  - La page Sécurité signale une source de clé inutilisable.
- **Défaut antérieur corrigé au passage :** au premier enregistrement de la page « Alerte token », les cases « Afficher le chatbot » et « Conserver l'historique » étaient enregistrées à 0 même cochées, à cause du même double passage de `sanitize()`. La validation commune est maintenant `AdminSettings::checkbox()`, utilisée aussi par `UninstallSettings`.
- **Tests :** 17 tests ajoutés à `tests/run.php` (141 au total). Les valeurs de compatibilité (clé API chiffrée, clé des mots-clés, HMAC d'IP) ont été calculées avec le code d'avant l'issue.
- **Limites connues :**
  - la suppression des tables d'un site du réseau suppose que le plugin est chargé dans la requête (activé sur le réseau ou sur le site principal).
- **Reste à faire :** les vérifications manuelles des critères d'acceptation (WordPress réel, multisite).

## Hors périmètre

- **Exportateur et effaceur RGPD** (`wp_privacy_personal_data_exporters` / `_erasers`) : reportés à [0004](0004-prompt-initiale.md). Ils n'ont de sens qu'avec des conversations stockées et reliées à un `user_id`. L'exigence de `claude.md` reste due et est portée par 0004.
- **Écran « Sécurité »** avec comptage des secrets indéchiffrables : reporté à 0004, à reconsidérer si le besoin se confirme. Pour l'instant, la notice d'empreinte suffit.
- Rotation de clé avec rechiffrement automatique, AAD, outil de rechiffrement en ligne de commande (WP-CLI), clé distincte par site en multisite.

## Critères d'acceptation

- Avec `WPIA_ENCRYPTION_KEY` définie, une clé API chiffrée se déchiffre. Après un changement de la constante, la notice « clé modifiée » s'affiche et la génération renvoie `wpia_secret_error` sans planter.
- Sans la constante, une installation existante déchiffre toujours sa clé API et ses documents, et la recherche par mots-clés donne les mêmes résultats qu'avant.
- Avec une constante de moins de 32 caractères, une notice s'affiche et aucune clé API n'est enregistrée en clair.
- Le texte proposé apparaît dans `Réglages > Confidentialité > Guide de la politique`.
- Désinstallation, option désactivée : les tables et les documents sont toujours là, aucun cron `wpia_*` ne subsiste.
- Désinstallation, option activée : `SHOW TABLES LIKE '%wpia\_%'` ne renvoie rien, aucune option `wpia_%`, dossier `uploads/wpia-private/` absent.
- Multisite (vérification manuelle, option activée sur le site 2 seulement) : après désinstallation, les tables `wp_2_wpia_*` et `uploads/sites/2/wpia-private/` ont disparu, les données du site 1 sont intactes, et aucun site ne garde de cron `wpia_*`. La suppression d'un site du réseau supprime ses tables `wpia_*`.
