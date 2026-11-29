# Plugin WordPress IA

Plugin WordPress permettant d'intégrer un chatbot IA.

## Prérequis

- PHP 8.0 ou supérieur
- WordPress 6.0 ou supérieur
- Composer

## Installation

À la racine du plugin, générer l'autoload Composer :

```sh
composer install
```

Activez ensuite le plugin depuis l'administration WordPress. Les tables métier
manquantes sont créées à l'activation et la version du schéma est enregistrée
dans l'option `wpia_db_version`. Les données ne sont pas supprimées à la
désactivation. À la suppression du plugin, elles sont conservées, sauf si le
réglage « Supprimer toutes les données à la désinstallation » est activé (voir
[Sécurité, confidentialité et désinstallation](#sécurité-confidentialité-et-désinstallation)).

## Administration

Le menu **IA Chatbot** donne accès au tableau de bord, aux documents Markdown,
à la configuration IA, à la sécurité, aux journaux et aux limites/alertes.
L'accès est réservé aux utilisateurs disposant de `manage_options`.

Les réglages globaux ont des valeurs prudentes par défaut et la sauvegarde ne
remplace pas les champs absents d'une configuration existante. Les clés API et
le contenu des documents sont chiffrés avec AES-256-GCM. La clé est dérivée de la
constante `WPIA_ENCRYPTION_KEY` si elle est définie dans `wp-config.php`, sinon
des sels WordPress (voir
[Sécurité, confidentialité et désinstallation](#sécurité-confidentialité-et-désinstallation)).

La configuration IA utilise l'API Settings de WordPress pour la validation et
la sauvegarde de la référence active ; les fournisseurs, comptes et chatbots
restent dans leurs tables métier. La clé API n'est jamais conservée dans cette
option WordPress.

La migration du schéma `1.5.0` ajoute à chaque chatbot les champs de cadrage
(sujet, ton, langue, messages d'accueil et hors sujet, questions suggérées) et un
marqueur témoin distinct, attribué aux chatbots existants. Ces champs se règlent dans « Configuration IA »
(section « Cadrage du chatbot », avec un aperçu du prompt) ; ils sont intégrés au
prompt système envoyé à l'IA. Une réponse qui contient le marqueur
témoin (fuite du prompt) ou le jeton interne `[[HORS_SUJET]]` est remplacée par la
réponse hors sujet du chatbot et journalisée sans contenu (catégorie `securite`).
Voir `documentation/cadrage.md` pour rédiger ces champs.

La migration du schéma `1.1.0` ajoute aux documents leur taille en octets, leur
date d'ajout et l'état de validation du texte, ainsi qu'une table applicative
de journaux. Les anciennes lignes de documents conservent une date inconnue
jusqu'à leur mise à jour.

Les documents sont stockés chiffrés sous `wp-content/uploads/wpia-private` et
des règles de protection Apache/IIS sont installées dans ce répertoire. La
protection HTTP peut dépendre de la configuration du serveur, notamment avec
Nginx ; le chiffrement au repos évite toutefois de révéler le Markdown par un
accès direct au fichier. La limite d'envoi est de 2 Mo.

Le bouton de test API appelle uniquement le point de terminaison de liste des
modèles. Il ne demande pas de génération IA. Les tailles en tokens des
documents sont des estimations. Le réglage « Afficher le chatbot » active le chat
public (voir [Chat public](#chat-public)). Le réglage « Template associé » est
enregistré mais n'est pas encore utilisé.

## Documents et contexte de l'IA

Chaque document Markdown importé est découpé **une seule fois**, à l'import et au
bouton « Réindexer », en sections chiffrées (sans vectorisation). Le statut
« Indexé » signifie que ce découpage a réussi. Après une mise à jour du plugin
qui change le schéma ou la normalisation des mots-clés, les documents repassent
en « En attente » : il faut alors les réindexer.

À chaque question, le prompt système est assemblé côté serveur en quatre blocs :
règles fixes du plugin, consignes de l'administrateur, **contexte**, **documents**.

- Un document associé au chatbot a un rôle, choisi sur la page « Documents » :
  **Contexte** (court, toujours envoyé en entier) ou **Complet** (la base de
  connaissances détaillée, par exemple un CV).
- Si les documents complets tiennent dans le budget (réglage « budget total
  envoyé à l'IA », 6 000 tokens par défaut), ils sont envoyés en entier. Sinon,
  seules les sections liées à la question sont envoyées.
- Le contexte est limité (1 500 tokens par défaut) : un dépassement provoqué par
  l'administrateur est refusé, il n'est jamais tronqué.
- Le contenu des documents est échappé et traité comme une donnée, jamais comme une
  instruction.

La page « Documents » affiche la répartition du budget et le mode prévu. Voir
`documentation/contexte.md`.

Les journaux sont purgés par WP-Cron après 7 ou 30 jours, selon le choix
hebdomadaire ou mensuel. Comme tout événement WP-Cron, l'exécution dépend de
l'activité du site ; la conservation « jamais » désactive la purge automatique.

## Génération IA et limites

Le service `AiGenerationService` envoie une question (`generate()`) ou une
conversation avec historique (`generateChat()`) au fournisseur configuré. Chaque
génération est soumise à des limites de consommation (budget journalier du site,
messages par visiteur, tokens par conversation) appliquées avant l'appel. Les
réglages de la section « Limites » permettent aussi de choisir si l'historique
est renvoyé au fournisseur, et sa taille. L'estimation des limites porte sur le
prompt complet, documents compris. Voir `documentation/generation-ia.md` et
`documentation/limites.md`.

## Chat public

Le shortcode `[wpia_chat]` affiche le chat sur une page, une fois « Afficher le
chatbot » coché dans les réglages. Le nonce est demandé à l'ouverture du chat, ce qui
rend l'interface compatible avec les caches de page. Voir
`documentation/chat-public.md`.

## Sécurité, confidentialité et désinstallation

- **Clé de chiffrement.** Définir la constante dans `wp-config.php` est recommandé.
  Une régénération des sels WordPress n'affecte alors plus les secrets du plugin :

  ```php
  define( 'WPIA_ENCRYPTION_KEY', 'une-valeur-aleatoire-d-au-moins-32-caracteres' );
  ```

  Une constante de moins de 32 caractères désactive le chiffrement, sans repli sur
  les sels, et une notice d'administration le signale.
- **Changement de clé.** Modifier les sels ou la constante, ou passer des sels à la
  constante, rend illisibles la clé API et les documents déjà chiffrés. Le plugin
  détecte ce changement et affiche une notice. La page « Sécurité » indique
  l'origine de la clé et la procédure de reprise : ressaisir la clé API, supprimer
  puis réimporter les documents, et confirmer. Une sauvegarde de la base ne sert à
  rien sans la même clé.
- **Politique de confidentialité.** Un texte est proposé dans « Réglages >
  Confidentialité > Guide de la politique ». Il reprend les durées de conservation
  configurées. Aucun message n'est stocké côté serveur. Les visiteurs anonymes sont
  comptés par un HMAC de leur adresse IP, jamais par l'adresse elle-même.
- **Désinstallation.** Le réglage « Supprimer toutes les données à la
  désinstallation », dans « Alerte token », est désactivé par défaut. Activé, la
  suppression du plugin efface ses tables, ses options, ses transients et le dossier
  `wpia-private`. Désactivé, seules les tâches cron sont retirées. En multisite,
  chaque site applique son propre réglage, et la suppression d'un site du réseau
  efface ses données.

Voir `documentation/securite.md`.

## Tests

```sh
php tests/run.php                                         # tous les tests
php tests/run.php tests/Unit/Service/MarkdownRendererTest.php   # un seul fichier
```

Les tests s'exécutent sans WordPress. `tests/Unit/` reprend l'arborescence de
`src/` (un fichier `*Test.php` par classe ou par sujet). L'environnement est dans
`tests/bootstrap.php` : fausses fonctions WordPress (`tests/Support/wordpress.php`),
assertions et aides partagées (`tests/Support/`), et doublures, une par fichier
(`tests/Doubles/`). L'état global est remis à zéro avant chaque fichier. En ajoutant
un test, mettez à jour `EXPECTED_TESTS` dans `tests/run.php`. Le jeu d'évaluation du cadrage, qui appelle
un vrai modèle, se lance à la main : voir `tests/evaluation/README.md`.

L'avancement des évolutions est suivi dans `documentation/issues/README.md`.
