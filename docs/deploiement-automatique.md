# Déploiement automatique

Pousser un tag `X.Y.Z` publie la release, puis le job `deploy` de `release.yml` envoie le
contenu de son ZIP sur `cila.camelia-studio.org/gachamelia` par FTP.

## Réglages du dépôt

Dans **Paramètres > Actions** :

| Type | Nom | Valeur |
| --- | --- | --- |
| Secret | `HOST`, `USERNAME`, `PASSWORD` | Accès FTP |
| Variable | `DEPLOY_MODE` | `deploy` pour mettre en ligne. Absente ou autre valeur que `deploy` : pas de mise en ligne, `dry-run` par défaut. |

Le passage à blanc (`dry-run`) compare la release et le serveur sans rien modifier. Il liste
les fichiers présents seulement sur le serveur : hormis `.env.local`, ils ne sont pas repris
dans la nouvelle version.

Le workflow **Deploy** se lance à la main pour un tag déjà publié, dans l'un ou l'autre mode.

## Étapes

1. Envoi de la release dans `gachamelia_new`, pendant que le site reste en ligne.
2. Dépôt de `.gitea/deploy/migrate.php`, protégé par une clé à usage unique. Appelé une fois,
   il copie le `.env.local` du site en ligne et applique les migrations, puis il est supprimé.
3. Vérification de l'accueil et d'une feuille de style dans `gachamelia_new`.
4. Suppression du `gachamelia_old` précédent, puis échange des dossiers.
5. Nouvelle vérification, puis fermeture de l'accès web à `gachamelia_old`.

En cas d'échec avant la fin de l'étape 5, l'ancienne version reste en ligne ou y est remise.

## À savoir

- **Migrations** : elles s'appliquent pendant que l'ancienne version est en ligne et ne sont
  pas annulées en cas d'échec. Elles doivent rester compatibles avec la version précédente :
  supprimer une colonne dans une version ultérieure à celle qui cesse de l'utiliser.
- **Sauvegarde** : la base n'est pas sauvegardée par le déploiement.
- **Journaux** : ceux de la CI sont publics. Le détail d'une erreur de migration se lit dans
  le journal d'erreurs PHP du serveur.

## Revenir en arrière

Par FTP, dans `cila.camelia-studio.org` :

1. dans `gachamelia_old`, remplacer `.htaccess` par `.htaccess.original` ;
2. renommer `gachamelia` en `gachamelia_broken`, puis `gachamelia_old` en `gachamelia`.

Le schéma de la base garde les migrations déjà appliquées.
