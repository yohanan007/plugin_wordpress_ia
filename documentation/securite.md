# Clé de chiffrement, sauvegarde et désinstallation

Ce document s'adresse à l'administrateur du site et au développeur qui l'installe. Il explique d'où vient la clé qui protège les secrets du plugin, ce qui se passe quand elle change et ce que la désinstallation supprime.

## Ce que protège la clé

Toutes les clés du plugin sont dérivées d'un même matériau par HKDF-SHA256, avec un contexte différent pour chaque usage (`SecretCipher`) :

| Usage | Contexte HKDF | Effet d'un changement de clé |
|---|---|---|
| Clé API du fournisseur, fichiers des documents, contenu des sections (AES-256-GCM) | `wpia-api-secret-v1` | Illisibles : la génération échoue avec `wpia_secret_error`, les sections sont ignorées. |
| Empreintes des mots-clés d'indexation (HMAC) | `wpia-keywords-v1` | Les questions ne retrouvent plus les sections. |
| Empreintes des adresses IP des visiteurs (HMAC) | `wpia-ip-v1` | Les compteurs repartent de zéro pour les visiteurs anonymes. |
| Contrôle de la clé (empreinte enregistrée) | `wpia-key-check` | Une notice signale le changement. |

## Origine de la clé

Le matériau de clé est, par ordre de priorité :

1. **La constante `WPIA_ENCRYPTION_KEY`**, si elle est définie dans `wp-config.php`. Elle doit faire au moins 32 caractères.
2. **Sinon, les sels WordPress** `AUTH_KEY` et `SECURE_AUTH_KEY`, d'au moins 32 caractères chacun.

La page **IA Chatbot > Sécurité** affiche l'origine utilisée, sans jamais afficher la clé.

Pour définir la constante, ajoutez dans `wp-config.php`, avant la ligne `/* That's all, stop editing! */` :

```php
define( 'WPIA_ENCRYPTION_KEY', 'remplacez-par-une-valeur-aleatoire-d-au-moins-32-caracteres' );
```

Une valeur aléatoire convenable s'obtient par exemple avec `php -r 'echo base64_encode( random_bytes( 32 ) ), PHP_EOL;'`. Ne la mettez ni dans le dépôt de code ni dans la base de données.

**Pourquoi utiliser la constante ?** Les sels WordPress sont parfois régénérés : par un outil de sécurité, une migration ou un hébergeur. Avec la constante, cette régénération déconnecte les sessions, mais n'a aucun effet sur les secrets du plugin.

**Constante trop courte.** Une constante définie mais de moins de 32 caractères est une erreur de configuration. Le plugin ne se rabat pas sur les sels, car vous croiriez votre clé en place et la corriger plus tard rendrait tout illisible. Le chiffrement est donc désactivé, aucune clé API ne peut être enregistrée et une notice d'erreur s'affiche dans l'administration. Le chat refuse aussi les visiteurs anonymes, même avec Ollama qui n'a pas de clé API : sans clé, leur quota ne peut pas être compté.

## Changement de clé

Il n'y a pas de rotation automatique : le plugin ne rechiffre rien. Chacune de ces actions est un changement de clé :

- modifier ou régénérer `AUTH_KEY` ou `SECURE_AUTH_KEY` (sans constante) ;
- modifier la constante `WPIA_ENCRYPTION_KEY` ;
- **ajouter la constante sur un site existant** (passage des sels à la constante), ou la retirer.

### Détection

À la première utilisation, le plugin enregistre dans l'option `wpia_key_fingerprint` le SHA-256 d'une clé dérivée réservée à ce contrôle. Cette empreinte ne permet ni de retrouver la clé ni de déchiffrer quoi que ce soit. Si la clé change, une notice d'administration l'indique et renvoie à la page Sécurité.

### Procédure de reprise

1. **Configuration IA** : ressaisissez la clé API du fournisseur et enregistrez.
2. **Documents Markdown** : supprimez puis réimportez chaque document. La réindexation ne suffit pas, car le fichier stocké est lui-même chiffré avec l'ancienne clé.
3. **Sécurité** : cliquez sur « J'ai repris mes secrets avec la nouvelle clé ». La notice disparaît.

Les compteurs d'usage des visiteurs anonymes repartent de zéro. Les anciens disparaissent avec la purge habituelle (`usage_retention_days`).

Pour revenir en arrière, il suffit de remettre l'ancienne clé : les données d'origine redeviennent lisibles.

## Sauvegarde et migration

Une sauvegarde de la base de données ou du dossier `uploads/` **ne sert à rien sans la même clé**. Sauvegardez aussi `wp-config.php`, ou au moins la constante ou les sels, dans un endroit sûr et séparé de la base.

Lors d'une migration vers un autre serveur, copiez la constante ou les sels à l'identique. Sinon, appliquez la procédure de reprise.

## Multisite

`wp-config.php` est commun au réseau : tous les sites dérivent la même clé. Un secret chiffré sur un site peut donc être déchiffré sur un autre. C'est accepté : une clé par site n'est pas prévue.

L'empreinte de contrôle, les données et le réglage de désinstallation sont propres à chaque site.

## Désinstallation

Le réglage **IA Chatbot > Alerte token > Désinstallation > Supprimer toutes les données à la désinstallation** est enregistré dans l'option `wpia_uninstall_settings`. Il est désactivé par défaut.

À la suppression du plugin (`uninstall.php`) :

| Réglage | Effet |
|---|---|
| Désactivé | Seules les tâches cron (`wpia_purge_logs`, `wpia_purge_usage`) sont retirées. Tables, réglages et documents sont conservés pour une réinstallation. |
| Activé | Suppression des tables `wpia_*` (y compris les sauvegardes de migration), du dossier `uploads/wpia-private/` (les liens symboliques ne sont jamais suivis), puis des options du plugin et des transients d'anti-rafale (`wpia_burst_*`). Les options sont supprimées d'après une liste explicite (`Uninstaller::OPTIONS`), et non par le motif `wpia_*` : une option d'un autre plugin utilisant le même préfixe n'est jamais touchée. |

Avec un cache objet persistant (Redis, Memcached), certains transients ne sont pas présents en base. Ils expirent d'eux-mêmes.

En multisite, `uninstall.php` parcourt tous les sites et applique **le réglage de chacun**. Les tâches cron sont retirées partout.

À la **suppression d'un site du réseau**, ses tables `wpia_*` et son dossier `uploads/sites/<id>/wpia-private/` sont supprimés, quel que soit son réglage. Les tables ne sont supprimées que si le plugin est chargé dans la requête qui supprime le site, c'est-à-dire s'il est activé sur le réseau ou sur le site principal.

## Données personnelles

Le plugin propose un texte pour la politique de confidentialité, dans **Réglages > Confidentialité > Guide de la politique**. Ce texte reprend les durées configurées.

- **Messages** : aucun n'est stocké côté serveur. L'historique reste dans le `sessionStorage` du navigateur, et la date de limite atteinte dans le `localStorage`.
- **Cookie** : `wpia_session` est un cookie de session aléatoire, stocké haché côté serveur.
- **Compteurs d'usage** : les visiteurs sont identifiés par `u:<id>` s'ils sont connectés, sinon par un HMAC de l'adresse IP. Ces compteurs sont purgés après `usage_retention_days` jours d'inactivité.
- **Journaux** : ils ne contiennent ni message ni adresse IP.

L'exportateur et l'effaceur RGPD de WordPress seront ajoutés avec le stockage des conversations (issue 0004), qui complétera ce document.
