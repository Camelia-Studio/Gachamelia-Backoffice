# Déploiement Apache dans un sous-chemin

Le projet peut être servi sous un sous-chemin, par exemple `/gachamelia`. Le préfixe
est déduit de la requête : il n'y a pas de variable à définir pour lui.

`DEFAULT_URI` permet à Symfony de générer des URLs correctes hors requête HTTP. Le
`.env` versionné contient l'URL de production ; pour un autre emplacement, la remplacer
dans `.env.local` :

```dotenv
DEFAULT_URI=https://example.test/gachamelia
```

URL de redirection à déclarer dans l'application Discord :
`<DEFAULT_URI>/connexion/discord/retour`.

Le front est servi par AssetMapper : les URLs des assets (`importmap()`, `asset()`)
sont préfixées à l'exécution avec le base path de la requête Symfony, et les imports
relatifs entre modules JavaScript/CSS sont résolus par le navigateur. Il ne faut pas
définir le préfixe dans `framework.assets.base_path`, sinon les URLs sont préfixées
deux fois.

## Assets du front

Le front n'a pas d'étape de build Node : `assets/` contient du JavaScript et du CSS
natifs, exposés par `importmap.php`.

- En développement, AssetMapper sert directement les fichiers de `assets/`.
- En production, compiler les assets (digest dans les noms de fichiers) lors de
  la préparation de la release :

```shell
APP_ENV=prod APP_DEBUG=0 php bin/console asset-map:compile
```

La compilation écrit `public/assets/` (ignoré par git). Supprimer ce dossier en
local pour retrouver le mode développement.

Le workflow de release inclut les assets compilés dans le ZIP : leur compilation
sur l'hébergeur n'est pas nécessaire. L'archive ne contient que les éléments utiles à
l'exécution : `bin/console`, `config`, `migrations`, `public`, `src`, `templates`,
`vendor` (production), `.env`, `.htaccess`, les fichiers Composer et `importmap.php`.
Le tout est rangé dans un dossier `gachamelia-backoffice/`, dont il faut déployer le
contenu dans le dossier du site.
Les sources d'`assets/` n'y sont pas : ne pas relancer `asset-map:compile` sur
l'hébergeur.

Les images (`assets/images`) passent aussi par AssetMapper : leur URL est versionnée.
`site.webmanifest` est rendu par Symfony pour référencer l'icône versionnée.

## Apache recommandé : alias vers `public/`

```apache
Alias /gachamelia /var/www/gachamelia/public

<Directory /var/www/gachamelia/public>
    AllowOverride All
    Require all granted
</Directory>
```

Dans ce mode, `public/.htaccess` gère le fallback vers `index.php` et conserve
le sous-chemin dans les URLs.

## Apache sans modification du vhost

Si le vhost pointe vers un dossier parent commun, par exemple
`/Volumes/Melaine/Coding/came/demo`, le projet peut être placé dans un
sous-dossier sans ajouter d'alias Apache :

```text
/Volumes/Melaine/Coding/came/demo/
└── gachamelia/
    ├── .htaccess
    └── public/
```

Dans ce mode, le `.htaccess` à la racine délègue les requêtes vers `public/`.
Le front controller masque ensuite le segment `/public` pour que `/gachamelia/` soit
traité comme la page d'accueil de l'application.

## Apache compatible : alias vers la racine du projet

```apache
Alias /gachamelia /var/www/gachamelia

<Directory /var/www/gachamelia>
    AllowOverride All
    Require all granted
</Directory>
```

Dans ce mode, le `.htaccess` à la racine envoie les assets existants vers
`public/` et les autres requêtes vers `public/index.php`.

## Pré-requis Apache

- Apache 2.4 ou plus récent.
- `mod_rewrite` activé.
- `AllowOverride All` ou règles équivalentes dans la configuration Apache.
- PHP 8.5 ou supérieur pour le handler PHP/FPM, avec `ctype`, `iconv` et `pdo_mysql`.
- L'extension `intl` est recommandée par Symfony.
