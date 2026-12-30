#!/usr/bin/env bash
# Sauvegarde Reliance dans ~/sauvegardes, conservée 14 jours.
#
#   bash deploiement/sauvegarder.sh        base et fichiers déposés (chaque nuit : reliance-sauvegarde.timer)
#   bash deploiement/sauvegarder.sh base   base seule (avant chaque déploiement)
set -euo pipefail
cd "$(dirname "$0")/.."
umask 077
DOSSIER="$HOME/sauvegardes"; QUAND="$(date +%F-%H%M%S)"
mkdir -p "$DOSSIER"

base="$DOSSIER/reliance-base-$QUAND.dump"
trap 'rm -f "$base.partiel"' EXIT
docker compose --env-file .env -f deploiement/docker-compose.production.yml exec -T base \
  sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom' > "$base.partiel" </dev/null
[ "$(head -c 5 "$base.partiel")" = PGDMP ] || { echo "Sauvegarde de la base invalide." >&2; exit 1; }
mv "$base.partiel" "$base"; echo "  $base ($(du -h "$base" | cut -f1))"

if [ "${1:-}" != base ]; then
  fichiers="reliance-fichiers-$QUAND.tgz"
  docker compose --env-file .env -f deploiement/docker-compose.production.yml exec -T api \
    tar -cz -C /app/storage app > "$DOSSIER/$fichiers" </dev/null
  gzip -t "$DOSSIER/$fichiers"; echo "  $DOSSIER/$fichiers ($(du -h "$DOSSIER/$fichiers" | cut -f1))"
fi
find "$DOSSIER" -maxdepth 1 -type f \( -name 'reliance-base-*' -o -name 'reliance-fichiers-*' \) -mtime +14 -delete
