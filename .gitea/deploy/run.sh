#!/usr/bin/env bash
#
# Prépare le runner, récupère le ZIP de la release TAG et lance deploy.sh dans le mode MODE.
# Le mode clean-old n'utilise pas de release : TAG y est inutile.
set -euo pipefail

: "${MODE:?}"
if [[ "$MODE" != clean-old ]]; then
    [[ "${TAG:-}" =~ ^v?[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Tag invalide : '${TAG:-}'." >&2; exit 2; }
fi

export FTP_ROOT=cila.camelia-studio.org
export SITE_ROOT_URL=https://cila.camelia-studio.org
export SITE_DIR=gachamelia
here="$(dirname "$0")"

apt-get update -qq
apt-get install -y --no-install-recommends ca-certificates curl lftp openssl unzip > /dev/null

if [[ "$MODE" == clean-old ]]; then
    exec bash "$here/deploy.sh" clean-old
fi

name=gachamelia-backoffice
release="$(mktemp -d)"
curl -fsSL --retry 3 -o "$release/release.zip" "${RELEASES_URL:?}/${TAG}/${name}-${TAG}.zip"
unzip -q "$release/release.zip" -d "$release"

bash "$here/deploy.sh" "$MODE" "$release/$name"
