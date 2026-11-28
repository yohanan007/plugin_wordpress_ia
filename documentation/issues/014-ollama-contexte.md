# 014 – Ollama : taille de contexte et maintien du modèle en mémoire

**Branche :** `40-ollama-taille-de-contexte-et-maintien-du-modèle-en-mémoire` · **Dépend de :** 0003, 006 · **Priorité :** moyenne

> Issue issue de la comparaison entre `documentation/api/*.md` et les classes `src/Service/Ia/Fournisseur/` (2026-11-27).

## Contexte

[OllamaProvider.php](../../src/Service/Ia/Fournisseur/OllamaProvider.php) envoie `model`, `messages`, `stream: false` et `options.temperature` / `options.num_predict`. Ces champs sont conformes à [ollama-api-guide.md](../api/ollama-api-guide.md).

Deux paramètres de la doc manquent :

- **`options.num_ctx`**. La doc souligne qu'il est important pour un chatbot avec une base de connaissances : si le contexte est trop petit pour le prompt système (règles, cadrage, documents Markdown de 006) et l'historique, Ollama **tronque le prompt sans renvoyer d'erreur**. Le contexte par défaut d'Ollama (quelques milliers de tokens) est vite dépassé par le mode « Markdown complet » de 006.
- **`keep_alive`**. Sans lui, Ollama décharge le modèle après 5 minutes d'inactivité, et la question suivante subit le temps de chargement.

Une valeur fixe de 8192 ne suffit pas : avec les réglages par défaut, documents (6000) + consignes admin (1000) + historique (1500) + question (~170) + règles + réponse (1024) font déjà environ 10 000 tokens, et `num_ctx` contient aussi la réponse. De plus, `TokenEstimator` (4 caractères par token) sous-estime le français.

Le cloud Ollama (`https://ollama.com/api`, `Bearer`) n'est pas concerné : `AiGenerationService::isValidProviderUrl()` n'accepte que `http://localhost`, `127.0.0.1` ou `::1` pour Ollama.

## Objectif

Avec Ollama, les règles et les documents du chatbot arrivent entiers au modèle, et l'enchaînement des questions reste fluide.

## Décisions

| Sujet | Décision |
|---|---|
| `num_ctx` | **Déduit des réglages**, pas du prompt réel, par `OllamaContextSize::calculer()` : somme des budgets (documents, consignes admin, historique si activé, question, marge de 1000 pour les règles, limite de sortie) × 1,25, arrondie au multiple de 4096 supérieur, bornée entre 2048 et 131072. Défauts → 16384. |
| Stabilité | La valeur ne change pas d'une requête à l'autre (**Ollama recharge le modèle quand `num_ctx` change**). L'arrondi absorbe les petites modifications de réglages. |
| Dépassement | Pas de troncature côté plugin. Si l'estimation de la requête × 1,25 dépasse `num_ctx`, un `warning` est journalisé (catégorie `ollama`, nombres de tokens seulement). |
| Réglage | Filtre `wpia_ollama_num_ctx( int $calcule, array $reglages )`. Valeur non entière → valeur calculée ; sinon bornée entre 2048 et 131072. Pas de champ dans l'admin. |
| `keep_alive` | `'30m'` (`OllamaProvider::KEEP_ALIVE`), comme le conseille la doc. Pas de réglage. |
| Cloud Ollama | Hors périmètre. L'en-tête `Authorization` n'est pas ajouté. |

## Tâches

1. `OllamaContextSize` : calcul, filtre, bornes, détection du dépassement.
2. `AiGenerationService` : calcul de `num_ctx` pour Ollama uniquement, avertissement de dépassement.
3. `OllamaProvider` : `keep_alive` au premier niveau, `options.num_ctx`.
4. `documentation/generation-ia.md` : section Ollama (calcul, mémoire nécessaire, filtre, avertissement, `keep_alive`).

## Hors périmètre

- Ollama cloud ou distant (hors localhost).
- Ajuster `num_ctx` à la taille de chaque prompt.
- Fournisseur personnalisé pointé sur Ollama `/v1`.
- Vérifier au démarrage que le modèle est présent (`GET /api/tags`) : le test de connexion de l'admin le fait déjà.

## Critères d'acceptation

- Le corps envoyé à `/api/chat` contient `"keep_alive":"30m"` et `"options":{"temperature":…,"num_predict":…,"num_ctx":…}`.
- Réglages par défaut et limite de sortie 1024 → `num_ctx` = 16384 ; historique désactivé → 12288 ; budgets maximaux → 131072.
- Filtre `wpia_ollama_num_ctx` : `20000` → 20000, `"32768"` → 32768, `100` → 2048, `999999` → 131072, `"abc"` ou `null` → valeur calculée.
- Un prompt estimé trop long pour `num_ctx` est envoyé et produit un `warning` `ollama` sans contenu.
- Les autres fournisseurs n'envoient ni `num_ctx` ni `keep_alive`.

## Tests

Dans `tests/run.php` : bouchon `apply_filters` configurable (`$GLOBALS['wpia_filters']`), test « ollama request and normalized response » et corps exact complétés, trois tests ajoutés (calcul, filtre, avertissement).
