# API bot Gachamélia

Cette documentation décrit le contrat HTTP que le bot Discord doit utiliser pour
remplacer les accès directs à la base de données. L'API est multi-serveur :
toutes les données de catalogue et de runtime sont scoped par `discordId` de
serveur Discord.

## Principes

- Toutes les routes métier sont sous `/api`.
- Les payloads et réponses sont en JSON.
- Les écritures du catalogue (`ranks`, `roles`, `stats`, `elements`, messages)
  sont faites par le backoffice. Le bot lit ce catalogue, puis écrit seulement
  l'état runtime des serveurs, emojis et membres.
- Les IDs numériques retournés par l'API sont les IDs internes backoffice. Les
  IDs Discord restent des chaînes.
- Si l'application est servie sous un sous-chemin, par exemple `/gachamelia`, le
  bot doit préfixer les routes : `/gachamelia/api/...`.

## Authentification

### Obtenir un token

```http
POST /api/auth/token
Authorization: Basic base64(client_id:client_secret)
```

Réponse `200` :

```json
{
  "token_type": "Bearer",
  "access_token": "eyJ...",
  "expires_in": 3600
}
```

Le bot doit mettre le token en cache jusqu'à son expiration, puis en redemander
un. Toutes les routes protégées attendent ensuite :

```http
Authorization: Bearer <access_token>
```

Erreurs :

- `401 {"error":"invalid_client"}` sur `/api/auth/token`
- `401 {"error":"unauthorized"}` sur les autres routes protégées

### Vérifier le token

Route optionnelle de debug :

```http
GET /api/me
Authorization: Bearer <access_token>
```

Réponse :

```json
{
  "client_id": "gachamelia-bot",
  "roles": ["ROLE_BOT"]
}
```

## Format des erreurs

Les erreurs métier renvoient généralement :

```json
{ "error": "server_not_found" }
```

Les erreurs Symfony génériques renvoient :

```json
{
  "error": "not_found",
  "message": "Not Found",
  "status": 404
}
```

Codes fréquents :

- `400 invalid_json` : JSON illisible.
- `400 invalid_payload` : champ obligatoire absent ou mauvais type.
- `401 unauthorized` : token Bearer absent/invalide.
- `404 server_not_found` : serveur inconnu du backoffice.
- `404 user_not_found` : fiche membre absente pour une route qui ne crée pas.
- `404 rank_not_found`, `role_not_found`, `element_not_found`, `stat_not_found`.
- `409 rank_catalogue_empty`, `role_catalogue_empty`, `element_catalogue_empty`.
- `409 staff_rank_not_found` : aucun rang `is_staff` dans le catalogue serveur.
- `409 catalogue_not_ready` : catalogue incomplet ou distribution invalide. Les
  rangs, rang staff inclus, et les rôles doivent chacun totaliser 100 %. Les
  probabilités rang/stat doivent aussi totaliser 100 % pour chaque rang.

## Séquence recommandée côté bot

Au démarrage :

1. Récupérer un token via `POST /api/auth/token`.
2. Pour chaque serveur où le bot est présent, appeler `POST /api/discord-servers`.
3. Si le bot pilote aussi la configuration serveur, synchroniser les IDs de
   canaux/rôle via `PATCH /api/discord-servers/{discordId}/settings`.
4. Rafraîchir le cache des emojis du bot via `PUT /api/discord-emojis`.
5. Rafraîchir le cache des emojis de chaque serveur via `PUT /api/discord-emojis`.
6. Charger le catalogue serveur via `GET /api/discord-servers/{discordId}/catalogue`.

À l'arrivée d'un membre, au ready/load des membres, sur `/ficheperso`, ou avant
un message de départ :

1. Appeler `PUT /api/discord-servers/{discordId}/users/{userDiscordId}`.
2. Utiliser la réponse `user` pour lire le rang, le rôle, les éléments et les stats.
3. Utiliser le catalogue en cache pour retrouver les messages welcome/bye du rang.

Pour garder exactement le tirage actuel côté Java, le bot peut tirer lui-même
`rank_id`, `role_id` et `element_ids` depuis le catalogue, puis les envoyer dans
le `PUT`. Si ces champs ne sont pas envoyés, l'API complète les valeurs
manquantes avec des choix par défaut pondérés.

Ces pourcentages sont absolus : l’API tire sur une échelle fixe de 1 à 100 et
ne normalise pas une somme incomplète. Le rang staff participe au tirage
ordinaire. Avec `{"staff": true}`, il est attribué comme un raccourci :

- si le rang staff n’est pas un palier de progression, il remplace le rang du membre ;
- s’il est un palier, le membre y monte seulement s’il est en dessous ou hors progression.
  Sa progression repart de zéro dans ce palier, et le journal enregistre un événement
  `staff_shortcut`, qui ne compte pas dans les hauts-faits de passage. Un membre staff
  qui a dépassé ce palier le garde : la réconciliation au démarrage ne le fait jamais redescendre.

## Serveurs Discord

### Créer ou rafraîchir le serveur minimal

```http
POST /api/discord-servers
Authorization: Bearer <access_token>
Content-Type: application/json
```

Payload :

```json
{
  "discord_id": "123456789012345678",
  "name": "Dev-Bots",
  "icon": "discord-icon-hash"
}
```

`icon` peut être `null`. Il correspond au hash Discord, pas à une URL complète.

Réponses :

- `201` si le serveur vient d'être créé.
- `200` si le serveur existait et que son cache a été rafraîchi.

```json
{
  "server": {
    "discord_id": "123456789012345678",
    "name": "Dev-Bots",
    "icon": "discord-icon-hash",
    "settings": {
      "welcome_channel_id": null,
      "bye_channel_id": null,
      "staff_role_id": null,
      "quick_leave_filter_enabled": false,
      "quick_leave_delay_minutes": 10
    }
  }
}
```

### Configurer les IDs runtime du serveur

```http
PATCH /api/discord-servers/{discordId}/settings
Authorization: Bearer <access_token>
Content-Type: application/json
```

Payload :

```json
{
  "welcome_channel_id": "111111111111111111",
  "bye_channel_id": "222222222222222222",
  "staff_role_id": "333333333333333333"
}
```

Un champ absent conserve sa valeur actuelle. Un champ présent avec `null`
désactive la valeur correspondante. Toute autre valeur doit être une chaîne non
vide de 32 caractères maximum.

Réponse :

```json
{
  "server": {
    "discord_id": "123456789012345678",
    "name": "Dev-Bots",
    "icon": "discord-icon-hash",
    "settings": {
      "welcome_channel_id": "111111111111111111",
      "bye_channel_id": "222222222222222222",
      "staff_role_id": "333333333333333333",
      "quick_leave_filter_enabled": false,
      "quick_leave_delay_minutes": 10
    }
  }
}
```

Erreurs spécifiques :

- `400 invalid_json` si le body n'est pas un JSON objet.
- `400 invalid_payload` si un ID est d'un autre type, vide ou dépasse 32
  caractères.
- `401 unauthorized` si le token Bearer est absent ou invalide.
- `404 server_not_found` si le serveur n'existe pas dans le backoffice.

## Cache emojis

### Rafraîchir les emojis du bot

```http
PUT /api/discord-emojis
Authorization: Bearer <access_token>
Content-Type: application/json
```

Payload :

```json
{
  "source": "bot",
  "emojis": [
    {
      "id": "111111111111111111",
      "name": "gachamelia",
      "animated": true,
      "available": true
    }
  ]
}
```

### Rafraîchir les emojis d'un serveur

```json
{
  "source": "server",
  "discord_server_id": "123456789012345678",
  "emojis": [
    {
      "id": "222222222222222222",
      "name": "ambre",
      "animated": false,
      "available": true
    }
  ]
}
```

Réponse :

```json
{
  "cache": {
    "source": "server",
    "cache_key": "server:123456789012345678",
    "received": 1,
    "available": 1
  }
}
```

Les emojis déjà en cache mais absents du nouveau snapshot sont marqués
`available=false`, ils ne sont pas supprimés. Le snapshot est validé en entier
avant toute mutation : une entrée malformée ou deux entrées portant le même
`id` font rejeter toute la requête.

Erreurs spécifiques :

- `400 invalid_source` si `source` n'est pas `bot` ou `server`.
- `400 invalid_payload` si le snapshot est incomplet, mal typé ou contient un
  `id` dupliqué.
- `404 server_not_found` pour un cache serveur inconnu.

## Catalogue serveur

### Lire le catalogue complet

```http
GET /api/discord-servers/{discordId}/catalogue
Authorization: Bearer <access_token>
```

Le bot ajoute `?message_xp_filters=1` pour recevoir les préfixes de commandes exclus dans `catalogue.progression.excluded_message_prefixes`.

Réponse :

```json
{
  "server": {
    "discord_id": "123456789012345678",
    "name": "Dev-Bots",
    "icon": "discord-icon-hash",
    "settings": {
      "welcome_channel_id": "111111111111111111",
      "bye_channel_id": "222222222222222222",
      "staff_role_id": "333333333333333333",
      "quick_leave_filter_enabled": false,
      "quick_leave_delay_minutes": 10
    }
  },
  "catalogue": {
    "ranks": [
      {
        "id": 1,
        "discord_id": "987654321098765432",
        "name": "Novice",
        "percentage": 35,
        "bye_title": "Novice sortant",
        "is_staff": false,
        "welcome_messages": [
          { "id": 100, "message": "Bienvenue %username%." }
        ],
        "bye_messages": [
          { "id": 200, "message": "A bientot %username%." }
        ]
      }
    ],
    "roles": [
      {
        "id": 2,
        "name": "Comete",
        "percentage": 45,
        "emoji": {
          "source": "server",
          "unicode": null,
          "id": "123456789012345678",
          "name": "comete",
          "animated": false,
          "markup": "<:comete:123456789012345678>",
          "cdn_url": "https://cdn.discordapp.com/emojis/123456789012345678.webp?size=64&quality=lossless"
        },
        "stats": [
          { "id": 10, "name": "Force", "percentage": 70 }
        ]
      }
    ],
    "stats": [
      { "id": 10, "name": "Force" }
    ],
    "elements": [
      {
        "id": 3,
        "name": "Ambre",
        "emoji": {
          "source": "unicode",
          "unicode": "🌘",
          "id": null,
          "name": null,
          "animated": false,
          "markup": "🌘",
          "cdn_url": null
        }
      }
    ]
  }
}
```

Utilisation actuelle côté bot :

- `ranks` remplace `RankRepository.findAll()`.
- `roles` remplace `RoleRepository.findAll()`.
- `elements` remplace `ElementRepository.findAll()`.
- `stats` remplace `StatRepository.findAll()`.
- `role.stats` fournit la distribution des statistiques propre à chaque rôle.
- `rank.welcome_messages` remplace `getRandomWelcomeMessage(rank)`.
- `rank.bye_messages` remplace `getRandomByeMessage(rank)`.
- `server.settings.welcome_channel_id` indique le salon d'arrivée.
- `server.settings.bye_channel_id` indique le salon de départ.
- `server.settings.staff_role_id` indique le rôle Discord qui doit déclencher le
  rang staff côté bot.
- `server.settings.quick_leave_filter_enabled` active le filtre des départs
  rapides, réglé depuis le backoffice uniquement (le `PATCH /settings` ne le
  modifie pas).
- `server.settings.quick_leave_delay_minutes` (1 à 60, 10 par défaut) est le
  délai de ce filtre : le bot attend ce délai avant d'annoncer une arrivée, et
  n'annonce ni l'arrivée ni le départ d'un membre parti avant la fin du délai.

Le bot doit gérer le cas d'un catalogue incomplet : sans rang, rôle ou élément,
les routes runtime ne peuvent pas initialiser une fiche complète.

## Fiches membres runtime

### Créer ou assurer une fiche membre

```http
PUT /api/discord-servers/{discordId}/users/{userDiscordId}
Authorization: Bearer <access_token>
Content-Type: application/json
```

Payload minimal :

```json
{}
```

Payload avec attribution explicite :

```json
{
  "rank_id": 1,
  "role_id": 2,
  "element_ids": [3],
  "initialize_stats": true
}
```

Payload pour forcer le rang staff :

```json
{
  "staff": true
}
```

Réponses :

- `201` si la fiche vient d'être créée.
- `200` si la fiche existait déjà.

```json
{
  "user": {
    "id": 50,
    "discord_id": "424242424242424242",
    "rank": {
      "id": 1,
      "discord_id": "987654321098765432",
      "name": "Novice",
      "is_staff": false
    },
    "role": {
      "id": 2,
      "name": "Comete"
    },
    "elements": [
      { "id": 3, "name": "Ambre" }
    ],
    "stats": [
      { "id": 10, "name": "Aura", "value": 0 },
      { "id": 11, "name": "Force", "value": 0 }
    ]
  }
}
```

Comportement :

- Crée la fiche si elle n'existe pas.
- Applique d'abord `staff`, `rank_id`, `role_id`, `element_ids` si présents.
- Si le rang manque encore, effectue le tirage pondéré parmi tous les rangs du
  catalogue, rang staff inclus selon son pourcentage.
- Si le rôle manque encore, choisit un rôle depuis le catalogue.
- Si les éléments sont vides, ajoute un élément du catalogue.
- Initialise les stats manquantes à `0`, puis distribue les points de stats
  attendus pour la rareté du membre (voir
  [Attribution des stats](#attribution-des-stats)), sauf si
  `initialize_stats=false`.

`staff=true` prend le dessus sur `rank_id` si les deux sont envoyés.

### Modifier les attributions d'une fiche existante

```http
PATCH /api/discord-servers/{discordId}/users/{userDiscordId}
Authorization: Bearer <access_token>
Content-Type: application/json
```

Payload :

```json
{
  "rank_id": 1,
  "role_id": 2,
  "element_ids": [3, 4]
}
```

Ou pour appliquer le rang staff :

```json
{
  "staff": true
}
```

Cette route ne crée pas la fiche et n'initialise pas les stats. Elle met à jour
uniquement les champs présents. `element_ids` remplace toute la liste des
éléments du membre.

Réponse : même format `user` que la route `PUT`.

### Ecrire les stats d'une fiche

```http
PUT /api/discord-servers/{discordId}/users/{userDiscordId}/stats
Authorization: Bearer <access_token>
Content-Type: application/json
```

Payload :

```json
{
  "stats": [
    { "id": 10, "value": 12 },
    { "id": 11, "value": 7 }
  ]
}
```

Comportement :

- La fiche doit déjà exister.
- Chaque entrée est créée ou mise à jour dans `user_stats`.
- `value` est un entier.
- Les `id` doivent correspondre à des stats du même serveur.
- Un même `id` ne peut apparaître qu'une fois dans le payload.

Réponse : même format `user` que la route `PUT`.

### Accorder de l’XP

```http
POST /api/discord-servers/{discordId}/users/{userDiscordId}/xp
Authorization: Bearer <token>
Content-Type: application/json
```

```json
{
  "source": "message",
  "channel_id": "123456789",
  "message_length": 100,
  "channel_message_count": 120,
  "mention_penalty": false,
  "boosting": true,
  "role_ids": ["234567891", "345678912"],
  "display_name": "Astrée"
}
```

`display_name` est optionnel : c’est le pseudo du membre sur le serveur (1 à 100 caractères, espaces aux extrémités retirés). L’API le conserve avec les hauts-faits du joueur, pour qu’ils restent lisibles après son départ.

Le bot vérifie l’éligibilité Discord. Il envoie la longueur en points de code Unicode après suppression des espaces aux extrémités, ainsi que le nombre de messages précédents dans les 168 dernières heures. Le nombre peut être plafonné à 286, où le coefficient atteint son minimum.

`mention_penalty` est optionnel et vaut `false` par défaut. Le bot l’envoie à `true` pour un message avec trois à cinq mentions d’utilisateurs ou deux à trois mentions de rôles. Le gain total, bonus compris, est alors multiplié par α = 0,5 avant l’arrondi. Le champ est refusé à `true` pour une période vocale. Le bot n’appelle pas la route pour les messages qui rapportent 0 XP.

`role_ids` contient les identifiants des rôles Discord du membre sur ce serveur. L’API retient le montant le plus élevé parmi les rôles associés à un bonus dans le backoffice, puis ajoute +1,5 si le membre booste le serveur.

Pour une période vocale, envoyer `source: "voice"` avec le salon, le statut de boost et les identifiants de rôle. Deux booléens optionnels, `false` par défaut et refusés à `true` pour un message :

- `solo` : le membre est la seule personne humaine du salon. Le gain de base devient `voice_solo_xp` (3 par défaut) à la place de `voice_xp` ;
- `streaming` : le membre a partagé son écran pendant toute la période. `voice_stream_bonus_xp` (5 par défaut) est ajouté à la base avant les coefficients de boost et de rôle, qui s’y appliquent aussi.

 Le serveur comptabilise cinq minutes par gain dans le jour en cours, selon le fuseau Europe/Paris. Après 180 minutes, la route répond avec `progression.gain: 0` et les totaux du joueur. Les gains vocaux antérieurs à la migration restent dans le journal XP. Les minutes sont enregistrées à partir de la migration.

La réponse contient `progression` (`gain`, `rank_ups`, `new_constellations`, `quarter`) et `user`. Pendant la mise à jour des deux services, les requêtes historiques qui envoient uniquement `source` et `channel_id` conservent les gains de base.

Quand le gain fait franchir un quart de palier, une rareté ou une constellation, `user.stats` contient déjà les points de stats correspondants.

### Hauts-faits de progression

```http
GET /api/discord-servers/{discordId}/progression-records
Authorization: Bearer <token>
```

Chaque gain d’XP met à jour le tableau des hauts-faits du serveur. L’API garde un classement par catégorie (top 5 pour l’XP totale, top 3 pour les durées, une seule personne pour les premiers passages), avec une ligne au plus par joueur :

| Catégorie | Valeur | Meilleur |
| --- | --- | --- |
| `total_xp` | XP totale | la plus haute |
| `rank_1_to_2`, `rank_2_to_3`, `rank_3_to_4`, `rank_4_to_5` | durée du passage de rang, en secondes | la plus courte |
| `rank_5_to_constellation_1` | durée entre le 5★ et ✪1, en secondes | la plus courte |
| `constellation_1_to_2` … `constellation_4_to_5` | durée entre deux constellations, en secondes | la plus courte |
| `first_rank_1_to_2` … `first_constellation_4_to_5` | horodatage Unix du premier passage, pour chacune des neuf durées | le plus ancien |

Les durées sont mesurées dans le journal de progression. Le passage 1★ → 2★ part de la création de la fiche. Un passage dont le départ n’est pas journalisé (rang posé à la main, passage antérieur au journal) n’est pas classé. À égalité, le haut-fait le plus ancien passe devant.

La réponse porte aussi `public_channel_role_id` : le rôle membre choisi dans les réglages du serveur, ou `null`. Le bot ne nomme un salon de `stats.channels` que si `@everyone` ou ce rôle peut le voir.

```json
{
  "records": {
    "total_xp": [
      {
        "position": 1,
        "value": 18250,
        "user_discord_id": "42",
        "player_name": "Astrée",
        "achieved_at": "2026-12-09T12:38:46+01:00"
      }
    ],
    "rank_1_to_2": [],
    "first_rank_1_to_2": []
  },
  "stats": {
    "active_members": {"recent": 12, "all_time": 31},
    "member_daily_xp": {"recent": 140, "all_time": 118},
    "server_daily_xp": {"recent": 1430, "all_time": 1105},
    "channels": [{"channel_id": "123456789", "xp": 48210}]
  }
}
```

Toutes les catégories sont présentes, dans l’ordre du tableau ci-dessus, même vides. `player_name` vaut `null` tant que le bot n’a pas envoyé de `display_name` pour ce joueur. Un haut-fait reste au tableau après le départ du joueur.

`stats` porte sur les membres actifs, ceux qui ont gagné au moins 1 XP. `recent` couvre les 30 derniers jours (jour en cours compris, fuseau Europe/Paris), `all_time` tout le journal journalier. `member_daily_xp` est la moyenne gagnée par un membre sur un jour où il est actif ; `server_daily_xp` la moyenne distribuée par jour sur tout le serveur. `active_members.all_time` compte les fiches ayant de l’XP. `channels` liste les cinq salons, texte ou vocaux, qui ont distribué le plus d’XP ; ce cumul commence au déploiement de cette version.

Chaque appel à `POST /api/discord-servers` reconstitue aussi le tableau du serveur depuis les totaux et tout le journal de progression. La fusion est idempotente : un haut-fait n’est jamais dégradé et les pseudos connus sont gardés. Le tableau se remplit donc avec l’historique au premier démarrage du bot après le déploiement, sans commande à lancer. Les pseudos des hauts-faits reconstitués se remplissent au prochain gain d’XP de chaque joueur. Un échec de reconstruction est journalisé et n’empêche pas la synchronisation du serveur.

### Attribution des stats

L’API distribue les points de stats de base à la création de la fiche (`PUT`) et à chaque gain d’XP. Elle complète les stats jusqu’au total attendu pour la rareté, le quart de palier et les constellations du membre. Un membre dont le rang n’appartient pas à la progression (staff, progression non configurée) ne reçoit aucun point.

| Rareté | Total à l’obtention | 1/4 ☽ | 2/4 ☽ | 3/4 ☽ | 4/4 ☽ |
| --- | --- | --- | --- | --- | --- |
| 1★ | 10 | +1 | +1 | +1 | +2 |
| 2★ | 100 (+85) | +5 | +10 | +5 | +10 |
| 3★ | 200 (+70) | +10 | +15 | +20 | +25 |
| 4★ | 400 (+130) | +25 | +50 | +25 | +100 |
| 5★ | 1 000 (+400) | +111 par constellation | | | |

Chaque point va à une stat du rôle du membre, selon les pourcentages rôle/stat configurés dans le backoffice. Les stats dont la part est inférieure de plus de 10 points à leur pourcentage sont servies en priorité. Celles qui le dépassent de plus de 10 points ne reçoivent plus de points. Le choix reste aléatoire, pondéré par les pourcentages. Une stat à 0 % ne reçoit aucun point. Les points déjà attribués ne sont jamais retirés, même après un changement de rôle.

## Mapping depuis le bot Java actuel

| Code actuel | Remplacement API |
| --- | --- |
| `UserService.getOrCreateUser(discordId)` | `PUT /api/discord-servers/{guildId}/users/{discordId}` |
| `UserRepository.update(user)` pour rang/rôle/éléments | `PATCH /api/discord-servers/{guildId}/users/{discordId}` |
| `StatRepository.saveUserStat(userStat)` | `PUT /api/discord-servers/{guildId}/users/{discordId}/stats` |
| `StatRepository.getUserStats(user)` | champ `user.stats` retourné par `PUT` ou `PUT /stats` |
| Configuration welcome/bye/staff serveur | `PATCH /api/discord-servers/{guildId}/settings` ou `server.settings` du catalogue |
| `RankRepository.findAll()` | `GET /api/discord-servers/{guildId}/catalogue`, champ `catalogue.ranks` |
| `RoleRepository.findAll()` | `catalogue.roles` |
| `ElementRepository.findAll()` | `catalogue.elements` |
| `StatRepository.findAll()` | `catalogue.stats` |
| `getRandomWelcomeMessage(rank)` | tirer dans `rank.welcome_messages` du catalogue en cache |
| `getRandomByeMessage(rank)` | tirer dans `rank.bye_messages` du catalogue en cache |
| `getRankStaff()` | trouver le rang `is_staff=true` dans `catalogue.ranks` ou utiliser `{"staff": true}` |

## Flux par événement Discord

### Ready

1. Token.
2. Upsert serveur.
3. Optionnel : synchroniser `welcome_channel_id`, `bye_channel_id` et `staff_role_id`.
4. Refresh emojis bot et serveur.
5. Lire catalogue.
6. Pour chaque membre chargé : `PUT /users/{discordId}`.
7. Si le membre a `server.settings.staff_role_id` : `PUT /users/{discordId}` avec
   `{"staff": true}`.
8. Ajouter côté Discord le rôle lié au `user.rank.discord_id` retourné.

### Arrivée membre

1. `PUT /users/{discordId}`.
2. Ajouter le rôle Discord `user.rank.discord_id`.
3. Retrouver le rang complet dans le catalogue par `user.rank.id`.
4. Tirer un message dans `rank.welcome_messages`.
5. Poster dans `server.settings.welcome_channel_id`. Si
   `server.settings.quick_leave_filter_enabled` est vrai, attendre
   `quick_leave_delay_minutes` et ne poster que si le membre est encore là.
6. Construire l'embed avec `user.rank`, `user.role`, `user.elements`.

### Départ membre

1. `PUT /users/{discordId}` pour récupérer la fiche existante ou la créer si
   elle n'existait pas.
2. Retrouver le rang complet dans le catalogue par `user.rank.id`.
3. Tirer un message dans `rank.bye_messages`.
4. Poster dans `server.settings.bye_channel_id`, sauf si le filtre des départs
   rapides est actif et que le membre part avant la fin du délai.
5. Utiliser `rank.bye_title` comme titre si non-null, sinon le fallback bot.

### Ajout du rôle staff

1. Si le rôle ajouté correspond à `server.settings.staff_role_id`, appeler
   `PUT /users/{discordId}` avec `{"staff": true}`.
2. Ajouter côté Discord le rôle `user.rank.discord_id` retourné.

### Commande `/ficheperso`

1. `PUT /users/{discordId}`.
2. Utiliser `user.rank`, `user.role`, `user.elements` et `user.stats`.
3. Retrouver les détails emojis du rôle/élément via le catalogue si nécessaire.

## Variables côté bot recommandées

```dotenv
API_BASE_URL=https://example.test/gachamelia
API_CLIENT_ID=gachamelia-bot
API_CLIENT_SECRET=change-me
```

`API_BASE_URL` ne doit pas finir obligatoirement par `/`; le client Java peut
normaliser en supprimant le slash final avant d'ajouter `/api/...`.
