# Déploiement Apache dans un sous-chemin

Le projet peut être servi sous un sous-chemin, par exemple `/gachamelia`, à condition
de configurer le préfixe côté Symfony.

## Variables à définir

```dotenv
APP_BASE_PATH=/gachamelia
DEFAULT_URI=https://example.test/gachamelia/
```

`APP_BASE_PATH` est utilisé par le front controller pour que Symfony reconnaisse
le sous-chemin public pendant les requêtes HTTP. Le front est servi par
AssetMapper : les URLs des assets (`importmap()`, `asset()`) sont préfixées à
l'exécution avec le base path de la requête Symfony, et les imports relatifs entre
modules JavaScript/CSS sont résolus par le navigateur. Le préfixe n'est donc pas
figé au moment de la compilation et il ne faut pas le définir dans
`framework.assets.base_path`, sinon les URLs sont préfixées deux fois.
`DEFAULT_URI` permet à Symfony de générer des URLs correctes hors requête HTTP.

Changer `APP_BASE_PATH` ne demande pas de recompiler les assets, seulement de vider
le cache :

```shell
php bin/console cache:clear
```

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
Le front controller normalise ensuite la requête avec `APP_BASE_PATH` pour que
`/gachamelia/` soit traité comme la page d'accueil de l'application, et non
comme une route `/gachamelia/`.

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
- Le handler PHP/FPM configuré par le vhost ou la configuration globale Apache.
