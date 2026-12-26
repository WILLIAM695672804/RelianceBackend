#!/usr/bin/env bash
# Moteur d'itinéraires OSRM, données OpenStreetMap du Cameroun (© contributeurs OpenStreetMap, ODbL).
#
#   bash deploiement/osrm.sh preparer   télécharge l'extrait et construit le graphe routier
#   bash deploiement/osrm.sh demarrer   lance le moteur sur 127.0.0.1:5001
#   bash deploiement/osrm.sh arreter
#
# « preparer » se rejoue pour actualiser les routes ; l'ancien graphe sert jusqu'au redémarrage.
set -euo pipefail

IMAGE="${OSRM_IMAGE:-ghcr.io/project-osrm/osrm-backend:v26.4.0}"
DONNEES="${OSRM_DONNEES:-$HOME/.local/share/reliance-osrm}"
PORT="${OSRM_PORT:-5001}"
NOM=reliance-osrm
SOURCE=https://download.geofabrik.de/africa/cameroon-latest.osm.pbf

outil() { # dossier, commande…
  local dossier="$1"; shift
  docker run --rm --user "$(id -u):$(id -g)" --network none \
    --cpus "${OSRM_CPUS:-4}" --memory "${OSRM_MEMOIRE:-6g}" -v "$dossier:/data" "$IMAGE" "$@"
}

preparer() {
  local neuf="$DONNEES/neuf"
  rm -rf "$neuf"; mkdir -p "$neuf"
  curl -fL --retry 3 -sS -o "$neuf/cameroun.osm.pbf" "$SOURCE"
  local attendu; attendu="$(curl -fsSL "$SOURCE.md5" | cut -d' ' -f1)"
  echo "$attendu  $neuf/cameroun.osm.pbf" | md5sum -c --quiet
  outil "$neuf" osrm-extract -p /opt/car.lua /data/cameroun.osm.pbf
  outil "$neuf" osrm-partition /data/cameroun.osrm
  outil "$neuf" osrm-customize /data/cameroun.osrm
  rm "$neuf/cameroun.osm.pbf"
  # Le graphe n'est remplacé qu'une fois entièrement construit.
  rm -rf "$DONNEES/ancien"
  if [ -d "$DONNEES/actif" ]; then mv "$DONNEES/actif" "$DONNEES/ancien"; fi
  mv "$neuf" "$DONNEES/actif"
  echo "Graphe prêt : $(du -sh "$DONNEES/actif" | cut -f1)"
}

demarrer() {
  docker rm -f "$NOM" >/dev/null 2>&1 || true
  docker run -d --name "$NOM" --restart unless-stopped --user "$(id -u):$(id -g)" \
    --memory "${OSRM_MEMOIRE_SERVICE:-1g}" --cpus 2 -p "127.0.0.1:$PORT:5000" \
    -v "$DONNEES/actif:/data:ro" "$IMAGE" \
    osrm-routed --algorithm mld --max-viaroute-size 3 /data/cameroun.osrm >/dev/null
  # Vérification effective : le conteneur peut démarrer puis s'arrêter sans message.
  local essai
  for essai in $(seq 20); do
    if curl -fsS "http://127.0.0.1:$PORT/nearest/v1/driving/11.52,3.86" >/dev/null 2>&1; then break; fi
    if [ "$essai" = 20 ]; then echo "OSRM ne répond pas : docker logs $NOM" >&2; exit 1; fi
    sleep 1
  done
  echo "OSRM écoute sur http://127.0.0.1:$PORT"
}

arreter() { docker rm -f "$NOM"; }

case "${1:-}" in
  preparer | demarrer | arreter) "$1" ;;
  *) sed -n '2,9p' "$0"; exit 1 ;;
esac
