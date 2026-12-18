#!/usr/bin/env bash
#
# Déploie le contenu du ZIP d'une release par FTP, par échange de dossiers.
#
#   deploy.sh dry-run <dossier décompressé>   compare avec le serveur, sans rien écrire
#   deploy.sh deploy  <dossier décompressé>
#   deploy.sh clean-old                       supprime l'ancienne version gardée en secours
#
# La version en ligne n'est remplacée qu'une fois la nouvelle envoyée, migrée et vérifiée.
# Les migrations déjà passées ne sont pas annulées en cas d'échec.
set -euo pipefail

MODE="${1:-}"
SOURCE="${2:-}"
: "${FTP_HOST:?Secret HOST manquant}" "${FTP_USERNAME:?Secret USERNAME manquant}" "${FTP_PASSWORD:?Secret PASSWORD manquant}"
: "${FTP_ROOT:?}" "${SITE_ROOT_URL:?}" "${SITE_DIR:?}"

NEW_DIR="${SITE_DIR}_new"
OLD_DIR="${SITE_DIR}_old"
HERE="$(cd "$(dirname "$0")" && pwd)"
WORK="$(mktemp -d)"

[[ "$MODE" =~ ^(dry-run|deploy|clean-old)$ ]] || { echo "Mode inconnu : '${MODE}'." >&2; exit 2; }
[[ "$SITE_DIR" =~ ^[A-Za-z0-9-]+$ ]] || { echo "Nom de dossier invalide : '${SITE_DIR}'." >&2; exit 2; }
[[ "$MODE" == clean-old ]] || [[ -f "$SOURCE/public/index.php" &&-f "$SOURCE/vendor/autoload.php" ]] || { echo "Archive incomplète : '${SOURCE}'." >&2; exit 2; }

# Lit les commandes lftp sur l'entrée standard. Le mot de passe passe par l'environnement :
# il n'apparaît ni dans la liste des processus ni dans les messages.
ftp() {
    {
        printf '%s\n' 'set cmd:fail-exit yes' 'set ftp:ssl-allow no' 'set dns:order "inet inet6"' \
            'set net:timeout 30' 'set net:max-retries 3' 'set net:reconnect-interval-base 5' "cd ${FTP_ROOT}"
        cat
    } | LFTP_PASSWORD="$FTP_PASSWORD" lftp --env-password -u "$FTP_USERNAME" "$FTP_HOST"
}

remote_dirs() { ftp <<< 'cls -1 --classify' | sed -n 's#/$##p'; }
has_dir() { grep -qxF "$2" <<< "$1"; }
http_code() { curl -sS -o /dev/null --max-time 60 -w '%{http_code}' "$1" || true; }

# Quelques essais, au cas où le serveur mettrait un instant à répondre.
check_site() {
    local url="$1" code='' asset
    for _ in 1 2 3 4 5 6; do
        code="$(http_code "$url/")"
        [[ "$code" == 200 ]] && break
        sleep 3
    done
    [[ "$code" == 200 ]] || { echo "Échec : $url/ répond $code." >&2; return 1; }

    asset="$(cd "$SOURCE/public" && find assets -name '*.css' | sort | head -n 1)"
    code="$(http_code "$url/$asset")"
    [[ -n "$asset" && "$code" == 200 ]] || { echo "Échec : $url/$asset répond $code." >&2; return 1; }
    echo "$url/ répond correctement."
}

key="$(openssl rand -hex 32)"
hash="$(printf %s "$key" | sha256sum | cut -d' ' -f1)"
sed -e "s/__MIGRATE_KEY_HASH__/$hash/" -e "s/__CURRENT_DIR__/$SITE_DIR/" "$HERE/migrate.php" > "$WORK/migrate.php"

# Dépose migrate.php dans la nouvelle version, l'appelle et affiche le code HTTP.
run_php() {
    ftp <<< "put -O $NEW_DIR/public \"$WORK/migrate.php\"" >&2 || { echo 000; return 0; }
    curl -sS --max-time 330 -X POST -H "X-Migrate-Key: $key" -H "X-Migrate-Action: $1" \
        -o "$WORK/migrate.log" -w '%{http_code}' "$SITE_ROOT_URL/$NEW_DIR/migrate.php" || true
}

# Le .env.local part en premier : sans le .htaccess, il serait lisible depuis le web.
# PHP supprime ensuite ses fichiers de cache, que le compte FTP n'a pas toujours le droit de supprimer.
remove_new_dir() {
    ftp <<< "rm -f $NEW_DIR/.env.local"
    run_php clean-new > /dev/null 2>&1 || true
    ftp <<< "rm -rf $NEW_DIR"
}

# Passe par migrate.php, donc demande un dossier public/ dans la nouvelle version.
remove_old_dir() {
    ftp <<< "rm -f $OLD_DIR/.env.local"
    run_php clean-old > /dev/null
    ftp <<< "rm -rf $OLD_DIR"
}

live=no
cleanup() {
    local status=$? dirs
    trap - EXIT
    if [[ "$MODE" == deploy && "$status" -ne 0 && "$live" == no ]]; then
        echo "Échec du déploiement : remise en état du serveur." >&2
        if dirs="$(remote_dirs)"; then
            if ! has_dir "$dirs" "$SITE_DIR" && has_dir "$dirs" "$OLD_DIR"; then
                ftp <<< "mv $OLD_DIR $SITE_DIR" && echo "Ancienne version remise en ligne." >&2 \
                    || echo "À FAIRE À LA MAIN : renommer $OLD_DIR en $SITE_DIR." >&2
            fi
            if has_dir "$dirs" "$NEW_DIR"; then
                remove_new_dir || echo "À FAIRE À LA MAIN : supprimer $NEW_DIR." >&2
            fi
            echo "Remise en état terminée." >&2
        else
            echo "Serveur FTP injoignable : vérifier à la main $SITE_DIR, $NEW_DIR et $OLD_DIR." >&2
        fi
    fi
    if [[ "$MODE" == clean-old && "$status" -ne 0 ]]; then
        echo "Nettoyage interrompu." >&2
        if dirs="$(remote_dirs)" && has_dir "$dirs" "$NEW_DIR"; then
            remove_new_dir || echo "À FAIRE À LA MAIN : supprimer $NEW_DIR." >&2
        fi
    fi
    rm -rf "$WORK"
    exit "$status"
}
trap cleanup EXIT
trap 'exit 143' TERM INT

dirs="$(remote_dirs)"
has_dir "$dirs" "$SITE_DIR" || { echo "Dossier $SITE_DIR introuvable dans $FTP_ROOT." >&2; live=unknown; exit 1; }

if [[ "$MODE" == dry-run ]]; then
    ftp <<< "cd $SITE_DIR; find ." | sed 's#^\./##' | grep -vE '/$|^$|^var/' | sort > "$WORK/remote.txt"
    (cd "$SOURCE" && find . -type f | sed 's#^\./##' | sort) > "$WORK/local.txt"
    echo "Fichiers dans la release : $(wc -l < "$WORK/local.txt")"
    echo "Fichiers en ligne, hors var/ : $(wc -l < "$WORK/remote.txt")"
    echo "Absents du serveur : $(comm -23 "$WORK/local.txt" "$WORK/remote.txt" | wc -l)"
    echo "Présents seulement sur le serveur, non repris sauf .env.local :"
    comm -13 "$WORK/local.txt" "$WORK/remote.txt" | sed 's/^/  /'
    for dir in "$NEW_DIR" "$OLD_DIR"; do
        if has_dir "$dirs" "$dir"; then echo "Attention : $dir existe et serait supprimé."; fi
    done
    echo "Passage à blanc terminé, rien n'a été modifié."
    exit 0
fi

if [[ "$MODE" == clean-old ]]; then
    has_dir "$dirs" "$OLD_DIR" || { echo "Aucune ancienne version à supprimer."; exit 0; }
    # Tant que le site en ligne ne répond pas, l'ancienne version peut encore servir.
    code="$(http_code "$SITE_ROOT_URL/$SITE_DIR/")"
    [[ "$code" == 200 ]] || { echo "Le site répond $code : $OLD_DIR est conservé." >&2; exit 1; }

    echo "== Suppression de $OLD_DIR"
    if has_dir "$dirs" "$NEW_DIR"; then remove_new_dir; fi
    # Dossier provisoire réduit à migrate.php, pour ne rien déposer dans le site en ligne.
    ftp <<< "mkdir $NEW_DIR; put -O $NEW_DIR \"$HERE/../../.htaccess\"; mkdir $NEW_DIR/public"
    remove_old_dir
    remove_new_dir
    echo "$OLD_DIR est supprimé."
    exit 0
fi

echo "== Envoi dans $NEW_DIR"
if has_dir "$dirs" "$NEW_DIR"; then remove_new_dir; fi
ftp <<< "mirror -R --no-perms --parallel=10 \"$SOURCE\" $NEW_DIR"

echo "== Configuration et migrations"
# PHP écrit grâce aux droits du groupe : .env.local et var/ sont créés par FTP, puis remplis par PHP.
: > "$WORK/env"
ftp <<< "put \"$WORK/env\" -o $NEW_DIR/.env.local; chmod 660 $NEW_DIR/.env.local; mkdir $NEW_DIR/var; chmod 775 $NEW_DIR/var"
code="$(run_php prepare)"
if [[ "$code" != 200 ]]; then
    # Les journaux de la CI sont publics : le message complet peut nommer la base et son utilisateur.
    grep -oE 'SQLSTATE\[[^]]*\]( \[[0-9]+\])?|Version[0-9]+|^Droits insuffisants.*' "$WORK/migrate.log" 2>/dev/null | sort -u >&2 || true
    echo "Échec de la préparation (HTTP $code). Détail dans le journal d'erreurs PHP du serveur." >&2
    exit 1
fi
cat "$WORK/migrate.log"
ftp <<< "chmod 640 $NEW_DIR/.env.local"

echo "== Vérification de la nouvelle version"
check_site "$SITE_ROOT_URL/$NEW_DIR"

echo "== Mise en ligne"
if has_dir "$dirs" "$OLD_DIR"; then remove_old_dir; fi
# Le cache compilé contient le chemin du dossier provisoire.
code="$(run_php clean-new)"
[[ "$code" == 200 ]] || { echo "Échec du vidage de var/ (HTTP $code)." >&2; exit 1; }
ftp <<< "rm $NEW_DIR/public/migrate.php"
ftp <<< "mv $SITE_DIR $OLD_DIR; mv $NEW_DIR $SITE_DIR"
# OPcache sert l'ancien code jusqu'à sa prochaine vérification des fichiers (2 s par défaut).
sleep 5
if ! check_site "$SITE_ROOT_URL/$SITE_DIR"; then
    ftp <<< "mv $SITE_DIR $NEW_DIR; mv $OLD_DIR $SITE_DIR"
    echo "Ancienne version remise en ligne." >&2
    exit 1
fi
live=yes

echo "== Fermeture de l'accès web à $OLD_DIR"
printf 'Require all denied\n' > "$WORK/.htaccess"
ftp <<< "mv $OLD_DIR/.htaccess $OLD_DIR/.htaccess.original; put -O $OLD_DIR \"$WORK/.htaccess\""
code="$(http_code "$SITE_ROOT_URL/$OLD_DIR/")"
[[ "$code" == 403 ]] || { echo "La nouvelle version est en ligne, mais $OLD_DIR répond encore $code." >&2; exit 1; }
echo "Déploiement terminé."
