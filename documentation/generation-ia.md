# Génération IA

## Utilisation

La génération passe par `WPIA\Service\Ia\AiGenerationService`. Le service lit la
configuration active enregistrée par l’administration ; aucun identifiant de
fournisseur ni secret ne doit être transmis par l’appelant.

```php
$service = new \WPIA\Service\Ia\AiGenerationService();
$result  = $service->generate( 'Résume le texte suivant...' );

if ( is_wp_error( $result ) ) {
	// Afficher uniquement get_error_message() : le message est expurgé.
	return;
}

$text = $result['content'];
```

Le résultat comporte le texte (`content`), le modèle utilisé (`model`) et les
compteurs de tokens connus (`usage.input_tokens`, `usage.output_tokens` et
`usage.total_tokens`). Les compteurs inconnus valent `null`. Une réponse coupée
par la limite de tokens porte en plus `tronquee` (`true`) et `raison_arret`
(voir [Réponses tronquées](#réponses-tronquées)).

Un second argument optionnel `$contexte` précise l'identité utilisée par les
limites de consommation : `visiteur` (identifiant déjà pseudonymisé, calculé par
défaut depuis la requête) et `session` (jeton brut de conversation, haché avant
stockage). Les limites sont décrites dans [limites.md](limites.md).

## Conversation multi-tours

`generate()` fait un seul échange. Pour envoyer un historique, utiliser
`generateChat()` :

```php
$result = $service->generateChat(
	array(
		'messages'  => array(
			array( 'role' => 'user', 'content' => 'Quelles sont ses compétences ?' ),
			array( 'role' => 'assistant', 'content' => 'PHP, JavaScript…' ),
			array( 'role' => 'user', 'content' => 'Et en base de données ?' ), // la question, toujours en dernier
		),
		'chatbot_id' => 1,                                   // facultatif : doit être le chatbot actif
		'identites'  => array( 'visiteur' => 'u:7', 'session' => $jeton ), // comme `$contexte` de generate()
	)
);
```

- **Validation** : rôles `user` et `assistant` uniquement, contenu non vide, dernier
  message `user`, 40 messages et 8 000 caractères par message au plus. Sinon,
  `wpia_invalid_request` sans appel ni réservation. Le prompt système n'est
  jamais reçu de l'appelant : il est construit par le serveur.
- **Historique** : tous les messages sauf le dernier. Réglages de la section
  consommation : `history_enabled` (désactivé, seule la question est envoyée),
  `history_max_messages` (6 par défaut) et `history_token_budget` (1 500 par
  défaut). La troncature se fait toujours au début, deux messages à la fois, et
  le premier message conservé est un message `user`. La question n'est jamais
  tronquée.
- **Alternance** : deux messages consécutifs de même rôle sont fusionnés
  (séparés par une ligne vide).
- **Ordre envoyé** : prompt système (partie stable, puis partie variable),
  historique, question. Le plus stable vient en premier, car les fournisseurs qui
  mettent le prompt en cache (OpenAI, Anthropic) s'appuient sur le préfixe commun
  entre deux requêtes.
- **Limites** : la réservation porte sur tout ce qui est envoyé, historique
  conservé compris (voir [limites.md](limites.md)).

### Cache de prompt

- **Anthropic** : quand la partie stable du prompt système dépasse 1 024 tokens
  estimés, `system` est envoyé en blocs : le bloc stable porte
  `cache_control: {type: "ephemeral"}` et le bloc variable, s'il existe, le suit.
  Sinon, `system` reste une chaîne (corps identique à l'ancien). Sous le minimum
  propre au modèle (512 à 4 096 tokens selon le modèle), l'API ignore le marquage
  sans erreur : le seuil de 1 024 sert seulement à ne pas marquer les petits
  prompts. À revoir si les modèles configurés changent.
- **OpenAI et autres** : rien à faire, le cache d'OpenAI est automatique ; la
  partie stable est placée en premier pour former un préfixe commun.
- **Comptage** : `usage.input_tokens` contient **tous** les tokens d'entrée
  traités. Anthropic les sépare (`input_tokens` exclut le cache) : le service
  additionne `input_tokens`, `cache_creation_input_tokens` et
  `cache_read_input_tokens`. Chez OpenAI, `prompt_tokens` inclut déjà
  `cached_tokens`. `usage.cache_read_tokens` est ajouté quand le fournisseur le
  renvoie. Le limiteur compte des tokens, pas un coût : lire dans le cache ne
  réduit pas la consommation comptée.

## Flux et paramètres

1. Le service charge les identifiants de fournisseur, compte API et chatbot de
   `wpia_active_configuration`, puis vérifie leurs relations et leur état actif.
2. Il sélectionne le fournisseur depuis `AIProviderCatalog` et lit l’URL, le
   modèle, le prompt système, la température et le nombre de tokens du chatbot.
3. Le nombre maximal de tokens envoyé est le minimum entre la limite du chatbot
   et `max_tokens_request`. Le timeout provient de `api_timeout`.
4. La clé est déchiffrée avec `SecretCipher` juste avant la requête ; elle n’est
   jamais placée dans le résultat, un message d’erreur ou un journal.
   La consommation est ensuite réservée auprès de `UsageLimiter`. Si une limite
   est atteinte, `generate()` renvoie `wpia_limit_reached` (statut 429) sans
   appeler le fournisseur.
5. L’adaptateur réalise la requête HTTP. `ResponseNormalizer` valide le statut,
   le JSON, le texte et les compteurs avant de retourner le résultat standard.

Les fournisseurs OpenAI, Mistral et personnalisés utilisent le format
`/chat/completions` compatible OpenAI. Anthropic utilise `/messages` et Ollama
utilise `/api/chat`. Le fournisseur personnalisé doit donc exposer une API
compatible OpenAI. Les appels externes utilisent l’API HTTP sûre de WordPress ;
Ollama est autorisé en HTTP uniquement sur localhost.

Paramètres envoyés par fournisseur :

| Fournisseur | Température | Limite de sortie | Autre |
|---|---|---|---|
| OpenAI | non envoyée | `max_completion_tokens` | `reasoning_effort: "low"` si modèle de raisonnement |
| Mistral | `temperature` | `max_tokens` | `reasoning_effort: "none"` |
| Anthropic | non envoyée | `max_tokens` | cache du prompt système |
| Ollama | `options.temperature` | `options.num_predict` | `stream: false`, `keep_alive: "30m"`, `options.num_ctx` |
| Personnalisé | `temperature` | `max_tokens` | — |

OpenAI ne reçoit jamais `temperature` : les modèles de raisonnement (GPT-5,
GPT-6, o3, o4-mini…) la refusent. La limite de sortie est envoyée dans
`max_completion_tokens`, qui compte aussi les tokens de raisonnement. Les
modèles dont le nom commence par `gpt-5`, `gpt-6` ou `o` suivi d’un chiffre
reçoivent `reasoning_effort: "low"`, sauf les variantes `-chat`
(`gpt-5-chat-latest`) ; les variantes `-pro`, qui n’acceptent que `high`, ne
sont pas prises en charge. Avec un modèle de raisonnement, une limite de sortie
trop basse peut donner une réponse vide. Le fournisseur personnalisé envoie
toujours `temperature` et `max_tokens`, attendus par les serveurs compatibles
OpenAI (vLLM, LM Studio, Ollama `/v1`).

Mistral reçoit toujours `reasoning_effort: "none"` : les modèles hybrides comme
Mistral Small 4 (`mistral-small-latest`) répondent alors vite, sans bloc de
réflexion. Ce réglage n’est pas modifiable dans l’administration. Quand
`content` est un tableau de morceaux, seuls les morceaux texte sont gardés (un
morceau sans `type` compte comme texte) ; les morceaux de réflexion ne sont
jamais montrés au visiteur.

Le modèle Anthropic proposé par défaut est `claude-haiku-5-5`. Il ne sert qu’à
préremplir le champ « Modèle » : un chatbot déjà enregistré garde son modèle.
Si un ancien chatbot Anthropic utilise encore `claude-3-5-haiku-latest`
(retiré), remplacez le modèle dans l’administration.

### Ollama : taille de contexte et maintien en mémoire

Ollama **tronque sans erreur** un prompt plus long que sa taille de contexte
(`options.num_ctx`), et sa valeur par défaut (quelques milliers de tokens) est
vite dépassée par les règles, les documents et l’historique. Le plugin envoie
donc toujours `num_ctx`, calculé par `OllamaContextSize` à partir des réglages,
pas du prompt réel :

```
besoin  = context_token_budget + prompt_admin_max_tokens
        + history_token_budget (si l’historique est activé)
        + max_message_length / 3 + 1000 (règles, cadrage)
        + limite de sortie du chatbot (num_ctx contient aussi la réponse)
num_ctx = besoin × 1,25, arrondi au multiple de 4096 supérieur,
          borné entre 2048 et 131072
```

Le facteur 1,25 compense l’estimation à 4 caractères par token, optimiste pour
le français. Avec les réglages par défaut et une limite de sortie de 1024,
`num_ctx` vaut 16384. Ollama recharge le modèle quand `num_ctx` change :
l’arrondi évite qu’une petite modification de réglage provoque un rechargement,
et la valeur ne change jamais d’une requête à l’autre.

La mémoire nécessaire augmente avec `num_ctx` (cache KV) : compter de l’ordre
de 1 à 2 Go pour 16k tokens avec un modèle de 7-8B, davantage pour un gros
modèle. Si la machine manque de mémoire, baissez les budgets de documents et
d’historique, ou imposez une valeur avec le filtre :

```php
add_filter( 'wpia_ollama_num_ctx', static fn( int $calcule, array $reglages ): int => 8192, 10, 2 );
```

La valeur filtrée est validée (entier, sinon la valeur calculée est gardée) et
bornée entre 2048 et 131072. Quand l’estimation d’une requête × 1,25 dépasse
`num_ctx`, un avertissement est écrit dans le journal (catégorie `ollama`, avec
les seuls nombres de tokens) : la réponse risque d’ignorer le début du prompt.

`keep_alive: "30m"` garde le modèle chargé 30 minutes après la dernière
question (5 minutes par défaut chez Ollama), ce qui évite le temps de
chargement entre deux questions. Ce réglage n’est pas modifiable.

Le fournisseur personnalisé pointé sur Ollama `/v1` n’envoie ni `num_ctx` ni
`keep_alive` : utilisez le fournisseur Ollama.

## Erreurs et confidentialité

`generate()` et `generateChat()` retournent un `WP_Error` en cas d’erreur. Son
message est générique et peut être présenté à l’utilisateur. Ses données
(`status`, `provider_code`, `request_id`, `retry_after`) servent au journal et
ne sont jamais renvoyées au navigateur.

### Codes d’erreur

| Code | Cause | Chat public (statut, code) | Réservation (005) |
|---|---|---|---|
| `wpia_timeout` | Délai de réponse dépassé | 503 `wpia_service_unavailable` | Annulée |
| `wpia_network_error` | Fournisseur injoignable | 503 `wpia_service_unavailable` | Annulée |
| `wpia_authentication_error` | HTTP 401 ou 403 | 503 `wpia_service_unavailable` | Annulée |
| `wpia_rate_limited` | HTTP 429 ; `retry_after` (secondes, max. 3600) si l’en-tête `retry-after` est numérique | 503 `wpia_service_busy`, « Le service est très sollicité… » | Annulée |
| `wpia_provider_unavailable` | HTTP 503, ou 529 (surcharge Anthropic) | 503 `wpia_service_busy`, même message | Annulée |
| `wpia_provider_error` | Autre statut hors 2xx, ou `finish_reason: "error"` (Mistral) | 503 `wpia_service_unavailable` | Annulée (HTTP), confirmée (2xx) |
| `wpia_refusal` | HTTP 200 avec `stop_reason: "refusal"` (Anthropic) ou `finish_reason: "content_filter"` (OpenAI, personnalisé) | 422 `wpia_refusal`, « Le modèle n’a pas pu répondre à cette question. » | Confirmée (estimation) |
| `wpia_invalid_response` | JSON invalide, structure inattendue ou réponse > 1 Mio | 503 `wpia_service_unavailable` | Confirmée (estimation) |
| `wpia_empty_response` | Aucun texte, y compris une réponse tronquée vide | 503 `wpia_service_unavailable` | Confirmée (estimation) |
| `wpia_missing_api_key`, `wpia_secret_error`, configuration | Configuration incomplète ou clé illisible | 503 `wpia_service_unavailable` | Pas de réservation |
| `wpia_limit_reached` | Limite de consommation atteinte (005) | 429 `wpia_limit_reached` | Refusée |

Il n’y a **pas** de nouvelle tentative automatique : la requête du visiteur est
synchrone, et une nouvelle tentative doublerait l’attente et la réservation.

### Réponses tronquées

Les raisons d’arrêt `length` (OpenAI, Ollama), `max_tokens` (Anthropic),
`model_length` (Mistral) et `model_context_window_exceeded` signalent une
réponse coupée. Le texte partiel est **servi** (il a été facturé), avec
`tronquee => true` et `raison_arret`, et une ligne `info` est journalisée. Le
front n’affiche pas encore cette information.

### Lire les journaux

Les journaux (catégorie `api`) ne contiennent ni prompt, ni réponse, ni URL, ni
clé, ni message d’erreur du fournisseur : celui d’OpenAI peut reprendre un
morceau de la clé (« Incorrect API key provided: sk-… »). Seul un **code
machine** est extrait du corps de l’erreur (`error.code`, puis `error.type`,
puis `code`, puis `type`), ainsi que l’identifiant de requête (`x-request-id`
pour OpenAI et Mistral, `request-id` pour Anthropic).

```
error  AI generation failed (anthropic, wpia_provider_error, HTTP 400, invalid_request_error, req_018abc).
error  AI generation failed (openai, wpia_authentication_error, HTTP 401, invalid_api_key, req_0123…).
error  AI generation failed (mistral, wpia_provider_error, HTTP 400, invalid_request_error, unknown_model).
error  AI generation failed (ollama, wpia_provider_error, HTTP 404).
error  AI generation failed (limits, wpia_limit_reached).
info   Response truncated (anthropic, max_tokens).
```

Dans l’ordre : fournisseur, code du plugin, statut HTTP, code du fournisseur,
identifiant de requête. Les trois derniers n’apparaissent que s’ils sont connus,
et seulement pour un appel réel au fournisseur. L’identifiant de requête est à
communiquer au support du fournisseur. Ollama renvoie un message libre : aucun
code n’en est tiré.

La réponse fournisseur est plafonnée à 1 Mio. Les fournisseurs sans compteur de
tokens renvoient `null` pour cette mesure.
Une ancienne clé stockée en clair est refusée par le service : réenregistrez la
configuration depuis l’administration pour que `CompteApiRepository` la chiffre.

## Ajouter un fournisseur

1. Ajouter sa configuration par défaut dans `AIProviderCatalog`.
2. Ajouter un adaptateur dans `src/Service/Ia/Fournisseur/` qui étend
   `AbstractProvider` et implémente `generate()`.
3. Construire l’URL, l’authentification et le payload dans cet adaptateur ; ne
   jamais journaliser la requête ou la clé.
4. Ajouter son extraction de contenu et de tokens dans `ResponseNormalizer`.
5. L’enregistrer dans la sélection de `AiGenerationService` et couvrir le
   format de requête et de réponse par des tests.

## Vérification

Lancer la suite autonome sans dépendance de test externe avec :

```sh
php tests/run.php
```

Elle couvre les cinq formats de requête (corps identique à l'ancien pour un seul message, historique, troncature, fusion des rôles), la normalisation des succès et les
erreurs réseau, timeout, authentification, structure/JSON, contenu vide et
absence de clé, ainsi que les raisons d'arrêt (troncature, refus), les statuts
429, 503 et 529 et le contenu des journaux d'erreur (issue 015).
