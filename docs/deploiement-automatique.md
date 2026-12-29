# Déploiement automatique

Pousser un tag `X.Y.Z` publie la release, puis le job `deploy` de `release.yml` envoie le
contenu de son ZIP sur `cila.camelia-studio.org/gachamelia` par FTP.

Les workflows et les scripts viennent de
[`ci-common`](https://git.crystalyx.net/camelia-studio/ci-common), stratégie `symfony`.

## Réglages du dépôt

Dans **Paramètres > Actions** :

| Type | Nom | Valeur |
| --- | --- | --- |
| Secret | `HOST`, `USERNAME`, `PASSWORD` | Accès FTP |
| Variable | `DEPLOY_MODE` | `deploy` pour mettre en ligne. Absente ou autre valeur que `deploy` : pas de mise en ligne, `dry-run` par défaut. |

Le passage à blanc (`dry-run`) compare la release et le serveur sans rien modifier. Il liste
les fichiers présents seulement sur le serveur : hormis `.env.local`, ils ne sont pas repris
dans la nouvelle version.

Le workflow **Deploy** se lance à la main : `dry-run` ou `deploy` pour un tag déjà publié, et
`clean-old` pour supprimer `gachamelia_old` une fois la nouvelle version validée. Ce dernier
refuse si le site en ligne ne répond pas. Le retour en arrière décrit plus bas n'est alors plus
possible jusqu'au déploiement suivant.

## Étapes

1. Envoi de la release dans `gachamelia_new`, pendant que le site reste en ligne.
2. Création de `.env.local` (660, puis 640) et de `var/` (775), pour que PHP puisse y écrire :
   il n'utilise pas le même compte que le FTP, mais partage son groupe.
3. Dépôt du script de migration de `ci-common`, protégé par une clé propre à chaque déploiement.
   Il copie le `.env.local` du site en ligne et applique les migrations.
4. Vérification de l'accueil et d'une feuille de style dans `gachamelia_new`.
5. Suppression du `gachamelia_old` précédent, vidage de `var/`, suppression de `migrate.php`,
   puis échange des dossiers.
6. Nouvelle vérification, puis fermeture de l'accès web à `gachamelia_old`.

En cas d'échec avant la fin de la vérification de l'étape 6, l'ancienne version reste en ligne
ou y est remise. Le nettoyage du serveur peut prendre plusieurs minutes : attendre la fin du
job avant de le relancer.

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
