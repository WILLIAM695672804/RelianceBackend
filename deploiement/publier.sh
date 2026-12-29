#!/usr/bin/env bash
# Publie sur le VPS les branches locales main (serveur) et devFrontend (site), depuis le poste.
#
#   bash deploiement/publier.sh               code, sauvegarde, OSRM, déploiement, contrôles
#   bash deploiement/publier.sh --sans-osrm   sans le moteur d'itinéraires
#
# Le mot de passe du serveur est demandé une seule fois, par ssh. Relançable sans dommage.
set -euo pipefail
cd "$(dirname "$0")/.."

SERVEUR="${SERVEUR:-root@152.53.116.238}"
GRAPHE="${OSRM_DONNEES:-$HOME/.local/share/reliance-osrm}/actif"
SITE=https://reliance.the7ing.site
VOISIN=https://smartpredict.the7ing.site
AVEC_OSRM=1
case "${1:-}" in
  --sans-osrm) AVEC_OSRM=0 ;;
  "") ;;
  *) sed -n '2,7p' "$0"; exit 1 ;;
esac

titre() { printf '\n\033[1m%s\033[0m\n' "$*"; }
echec() { printf '\033[31m%s\033[0m\n' "$*" >&2; exit 1; }
code() { curl -s -o /dev/null --max-time 15 -w '%{http_code}' -H 'Accept: application/json' "$1" || true; }

if [ "$AVEC_OSRM" = 1 ] && [ ! -f "$GRAPHE/cameroun.osrm.properties" ]; then
  echec "Graphe routier absent : bash deploiement/osrm.sh preparer"
fi

TMP="$(mktemp -d)"
distant() { ssh -o ControlPath="$TMP/ssh" "$SERVEUR" "$@"; }
trap 'ssh -o ControlPath="$TMP/ssh" -O exit "$SERVEUR" 2>/dev/null || true; rm -rf "$TMP"' EXIT

titre "Connexion à $SERVEUR"
ssh -fNM -o ControlPath="$TMP/ssh" -o StrictHostKeyChecking=yes -o ServerAliveInterval=30 "$SERVEUR"

titre "Contrôles préalables"
voisin_avant="$(code "$VOISIN")"
echo "  SASI répond $voisin_avant"
distant AVEC_OSRM="$AVEC_OSRM" bash -s <<'D'
set -euo pipefail
cd ~/reliance/RelianceBackend
[ "$(git branch --show-current)" = main ] || { echo "Le serveur n'est pas sur la branche main." >&2; exit 1; }
[ -z "$(git status --porcelain --untracked-files=no)" ] || { git status -s >&2; echo "Modifications locales sur le serveur : rien n'a été changé." >&2; exit 1; }
memoire=$(awk '/MemAvailable/{print int($2/1024)}' /proc/meminfo)
disque=$(df -Pm "$HOME" | awk 'NR==2{print $4}')
[ "$(git -C ../RelianceFrontend branch --show-current)" = devFrontend ] || { echo "Le site du serveur n'est pas sur devFrontend." >&2; exit 1; }
[ -z "$(git -C ../RelianceFrontend status --porcelain --untracked-files=no)" ] || { git -C ../RelianceFrontend status -s >&2; echo "Site modifié sur le serveur : rien n'a été changé." >&2; exit 1; }
echo "  version $(git log -1 --format=%h), mémoire disponible $memoire Mio, disque libre $disque Mio"
[ "$disque" -ge 4000 ] || { echo "Moins de 4 Go libres : rien n'a été changé." >&2; exit 1; }
if [ "$AVEC_OSRM" = 1 ] && [ "$memoire" -lt 800 ] && [ -z "$(docker ps -q --filter name=reliance-osrm)" ]; then
  echo "Mémoire trop juste pour OSRM (800 Mio requis), SASI en pâtirait : rien n'a été changé." >&2
  echo "Relancez avec --sans-osrm." >&2; exit 1
fi
D

titre "Sauvegarde de la base"
distant bash -s <<'D'
set -euo pipefail
cd ~/reliance/RelianceBackend
umask 077; mkdir -p ~/sauvegardes
f=~/sauvegardes/avant-publication-$(date +%F-%H%M%S).dump
docker compose --env-file .env -f deploiement/docker-compose.production.yml exec -T base \
  sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom' > "$f" </dev/null
[ "$(head -c 5 "$f")" = PGDMP ] || { echo "Sauvegarde invalide." >&2; exit 1; }
echo "  $f ($(du -h "$f" | cut -f1))"
D

if [ "$AVEC_OSRM" = 1 ]; then
  titre "Graphe routier"
  empreinte="$(cd "$GRAPHE" && LC_ALL=C bash -c "sha256sum -- *" | sha256sum | cut -d' ' -f1)"
  if [ "$(distant 'cat ~/.local/share/reliance-osrm/empreinte 2>/dev/null || true')" = "$empreinte" ]; then
    echo "  déjà à jour"
  else
    echo "  copie de $(du -sh "$GRAPHE" | cut -f1) avant compression ; la durée dépend de votre connexion…"
    distant 'rm -rf ~/.local/share/reliance-osrm/neuf; mkdir -p ~/.local/share/reliance-osrm/neuf'
    tar -C "$GRAPHE" -cz . | distant 'tar -C ~/.local/share/reliance-osrm/neuf --no-same-owner -xz'
    distant EMPREINTE="$empreinte" bash -s <<'D'
set -euo pipefail
cd ~/.local/share/reliance-osrm
[ "$(cd neuf && LC_ALL=C bash -c "sha256sum -- *" | sha256sum | cut -d' ' -f1)" = "$EMPREINTE" ] || { echo "Copie altérée." >&2; exit 1; }
chmod -R a+rX neuf
docker rm -f "$(docker ps -aq --filter name=reliance-osrm | head -1)" >/dev/null 2>&1 || true
rm -rf ancien; if [ -d actif ]; then mv actif ancien; fi
mv neuf actif; echo "$EMPREINTE" > empreinte
echo "  graphe en place"
D
  fi
fi

titre "Code"
git bundle create -q "$TMP/main.bundle" main
distant 'cat > /tmp/reliance-main.bundle' < "$TMP/main.bundle"
distant 'cd ~/reliance/RelianceBackend && git fetch -q /tmp/reliance-main.bundle main && git merge --ff-only -q FETCH_HEAD && rm /tmp/reliance-main.bundle && git log -1 --format="  %h %s"'

git -C ../RelianceFrontend bundle create -q "$TMP/site.bundle" devFrontend
distant 'cat > /tmp/reliance-site.bundle' < "$TMP/site.bundle"
distant 'cd ~/reliance/RelianceFrontend && git fetch -q /tmp/reliance-site.bundle devFrontend && git merge --ff-only -q FETCH_HEAD && rm /tmp/reliance-site.bundle && git log -1 --format="  site : %h %s"'

titre "Déploiement"
distant 'cd ~/reliance/RelianceBackend && bash deploiement/deployer.sh' </dev/null

titre "Vérifications"
if [ "$AVEC_OSRM" = 1 ]; then
  distant bash -s <<'D' || echec "OSRM ne répond pas ; le suivi fonctionne, sans tracé."
cd ~/reliance/RelianceBackend
for i in $(seq 20); do
  docker compose --env-file .env -f deploiement/docker-compose.production.yml exec -T api php -r \
    '$r=json_decode(@file_get_contents("http://reliance-osrm:5000/route/v1/driving/11.5174,3.8870;11.5120,3.8230?overview=false"),true);
     if(($r["code"]??"")!=="Ok")exit(1); printf("  OSRM : Bastos → Mvan, %.1f km\n",$r["routes"][0]["distance"]/1000);' </dev/null && exit 0
  sleep 2
done
exit 1
D
fi
[ "$(code "$SITE/api/v1/skills")" = 200 ] || echec "L'API ne répond pas correctement."
[ "$(code "$SITE/api/v1/auth/social/providers")" = 200 ] || echec "L'ancienne version de l'API est encore servie."
echo "  API en ligne à jour ; route des itinéraires : $(code "$SITE/api/v1/jobs/x/route") (401 attendu sans connexion)"
echo "  SASI : $voisin_avant avant, $(code "$VOISIN") après"
distant 'free -m | sed -n 1,2p; docker stats --no-stream --format "  {{.Name}} {{.MemUsage}}"'
