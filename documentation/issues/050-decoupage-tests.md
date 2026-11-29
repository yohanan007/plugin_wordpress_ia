# #50 – Découper `tests/run.php`

**Branche :** `50-refacto-test-et-revue` · **Dépend de :** aucune

## Contexte

`tests/run.php` fait 3 418 lignes et contient 141 tests. Le fichier mélange trois choses :

- l'environnement : constantes, autoload, `WP_Error`, faux `wpdb` et une quarantaine de fausses fonctions WordPress ;
- une vingtaine de doublures (`RecordingWpdb`, `TestCipher`, `IndexStorage`, `KeyCipher`, `UninstallWpdb`…) et des fonctions d'aide (`service()`, `limitedService()`, `chatFixture()`…) ;
- les tests, rangés dans l'ordre où les issues ont été livrées (005, 009, 006, 008, 007, 015, 010…), et non par classe testée.

Conséquences :

- Pour retrouver les tests d'une classe, il faut parcourir tout le fichier. Par exemple, les tests du normaliseur sont répartis en trois endroits.
- Des fausses fonctions WordPress sont déclarées au milieu du fichier, juste avant le premier test qui en a besoin (`wp_clear_scheduled_hook()`, `esc_html()`, `wp_get_theme()`…). On ne voit donc pas d'un coup d'œil ce que l'environnement fournit.
- Tous les tests partagent `$GLOBALS['wpdb']` et `$GLOBALS['wpia_options']`, qui sont modifiés au fil du fichier (par exemple `admin_email`, réglé une seule fois au niveau du fichier). Un test peut donc ne passer que grâce à ceux qui le précèdent.

## Objectif

Pour le développeur : trouver les tests d'une classe à l'emplacement correspondant dans `src/`, ajouter un test sans relire 3 000 lignes, et ne pas avoir de test qui dépend de l'ordre d'exécution d'un autre fichier.

## Décisions

| Sujet | Décision |
|---|---|
| Outil | On garde le lanceur maison (`php tests/run.php`), sans PHPUnit : `composer.json` n'a aucune dépendance de développement, et migrer en même temps que découper mélangerait deux chantiers. Le découpage rendra une migration ultérieure facile. |
| Commande | La commande ne change pas : `php tests/run.php`. Les liens de la documentation restent valables. |
| Environnement | `tests/bootstrap.php` contient les constantes et l'autoload, puis charge `Support/`. Toutes les fausses fonctions WordPress sont regroupées dans `tests/Support/wordpress.php`. |
| Doublures | Une classe par fichier dans `tests/Doubles/`, chargée par un autoload limité à ce dossier. `InMemoryUsageStore.php` reste où il est (déplacer un fichier suppose d'en supprimer un : c'est à Yohanan de le faire). |
| Aides | Les assertions vont dans `tests/Support/assertions.php`. Les fonctions d'aide utilisées par plusieurs fichiers de tests vont dans `tests/Support/fixtures.php`. Une aide utilisée par un seul fichier reste dans ce fichier. |
| Rangement | `tests/Unit/` reprend l'arborescence de `src/` : un fichier `*Test.php` par classe ou par sujet. |
| Ordre et isolation | `run.php` charge les fichiers `tests/Unit/**/*Test.php` dans l'ordre alphabétique. Avant chaque fichier, il remet l'état global à sa valeur de départ (`wpdb`, options, rappel HTTP, journaux, mails, filtres…) et fournit un `TestCipher` neuf. L'ordre des tests à l'intérieur d'un même fichier est conservé. |
| Garde-fou | Le contrôle du nombre total de tests (141) est conservé : il doit rester identique avant et après le découpage. |
| Contenu des tests | On déplace les tests sans les réécrire. La seule exception : un test qui ne passait que grâce à l'état laissé par un autre fichier, qui est corrigé pour préparer lui-même ce dont il a besoin. |
| Ancien fichier | `tests/run.php` est réécrit pour ne garder que le lanceur. Aucun fichier n'est supprimé. |

## Tâches

1. `tests/bootstrap.php` et `tests/Support/wordpress.php` : constantes, autoload `WPIA\` et `tests/Doubles/`, `WP_Error`, `wpdb`, toutes les fausses fonctions WordPress.
2. `tests/Support/assertions.php` et `tests/Support/fixtures.php`.
3. `tests/Doubles/*.php` : une doublure par fichier.
4. `tests/Unit/**/*Test.php` : répartition des 141 tests.
5. `tests/run.php` : lanceur (découverte des fichiers, remise à zéro de l'état, bilan, contrôle du nombre de tests).
6. Documentation : `README.md` (section Tests) et `documentation/issues/README.md` (ligne de cette issue). Les mentions de `tests/run.php` qui désignent un emplacement précis (empreinte du prompt dans `documentation/prompt-cadrage.md`, faux `wpdb` dans 0004, `tests/evaluation/README.md`) sont mises à jour. Celle de 005, issue livrée, reste telle quelle : elle décrit l'état de l'époque.

## Hors périmètre

- Passer à PHPUnit.
- Découper `src/Admin/AdminController.php` (1 922 lignes) : prévoir une issue séparée, à traiter une fois les tests découpés.
- `tests/evaluation/` : ce dossier a son propre lanceur et ses propres doublures.
- Remettre l'état global à zéro entre chaque test d'un même fichier.

## Critères d'acceptation

- `php tests/run.php` affiche `All 141 tests passed.`, et les noms des tests sont les mêmes qu'avant le découpage.
- Aucun fichier de `tests/` ne dépasse environ 500 lignes.
- `grep -rn "^function " tests/Unit` ne renvoie aucune fausse fonction WordPress : elles sont toutes dans `tests/Support/wordpress.php`.
- Lancer un seul fichier de tests avec `php tests/run.php tests/Unit/Service/MarkdownRendererTest.php` fonctionne, sans dépendre des autres fichiers.
- `git diff --stat` ne montre aucune modification dans `src/`.

## Tests

Le découpage ne change aucun comportement. On vérifie :

- que les mêmes noms de tests sont affichés, triés, avant et après le découpage ;
- que chaque fichier passe seul (`php tests/run.php <fichier>`).
