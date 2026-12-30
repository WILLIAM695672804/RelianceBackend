#!/usr/bin/env bash
# Prépare un serveur, puis le relie à GitHub. À lancer en root sur le serveur ; relançable sans dommage.
#
#   bash RelianceBackend/deploiement/installer.sh production       serveur neuf consacré à Reliance
#   bash RelianceBackend/deploiement/installer.sh preproduction    serveur partagé avec SASI, déjà en service
set -euo pipefail
RACINE="$(cd "$(dirname "$0")/../.." && pwd)"
SERVEUR="$RACINE/RelianceBackend"; SITE="$RACINE/RelianceFrontend"; ETAT="$RACINE/etat"
ENVIRONNEMENT="${1:-}"
titre() { printf '\n\033[1m%s\033[0m\n' "$*"; }
echec() { printf '\033[31m%s\033[0m\n' "$*" >&2; exit 1; }

case "$ENVIRONNEMENT" in production | preproduction) ;; *) sed -n '2,5p' "$0"; exit 1 ;; esac
[ "$(id -u)" = 0 ] || echec "À lancer en root."
[ "$(basename "$(cd "$(dirname "$0")/.." && pwd)")" = RelianceBackend ] || echec "Le dépôt doit s'appeler RelianceBackend."

preparer_serveur_neuf() {
  . /etc/os-release
  [ "$ID" = debian ] || echec "Prévu pour Debian ; ce serveur est sous $ID."
  [ ! -d "$HOME/AppSuivi" ] || echec "SASI est présent : ce serveur est celui de préproduction."
  if [ -z "$(docker ps -q --filter name=frontal-caddy 2>/dev/null || true)" ] && [ -n "$(ss -ltnH '( sport = :80 or sport = :443 )')" ]; then
    ss -ltnp '( sport = :80 or sport = :443 )' >&2
    echec "Un autre programme occupe déjà le port 80 ou 443 : rien n'a été installé."
  fi

  titre "Paquets"
  export DEBIAN_FRONTEND=noninteractive
  apt-get update -q
  apt-get install -yq ca-certificates curl git openssl ufw unattended-upgrades
  if ! docker compose version >/dev/null 2>&1; then
    curl -fsSL https://download.docker.com/linux/debian/gpg -o /etc/apt/keyrings/docker.asc
    chmod a+r /etc/apt/keyrings/docker.asc
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/debian $VERSION_CODENAME stable" > /etc/apt/sources.list.d/docker.list
    apt-get update -q
    apt-get install -yq docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
  fi

  titre "Pare-feu et mémoire d'échange"
  # SSH d'abord : l'ordre inverse couperait la session en cours.
  ufw allow 22/tcp; ufw allow 80/tcp; ufw allow 443; ufw --force enable
  if [ -z "$(swapon --show --noheadings)" ]; then
    fallocate -l 4G /echange; chmod 600 /echange; mkswap /echange; swapon /echange
    grep -q '^/echange ' /etc/fstab || echo '/echange none swap sw 0 0' >> /etc/fstab
  fi
}

minuterie() { # nom, description, script, déclenchement
  cat > "/etc/systemd/system/$1.service" <<U
[Unit]
Description=$2
After=docker.service network-online.target
Wants=network-online.target
[Service]
Type=oneshot
Environment=HOME=$HOME
TimeoutStartSec=infinity
ExecStart=/bin/bash $3
U
  printf '[Unit]\nDescription=%s\n[Timer]\n%s\nPersistent=true\n[Install]\nWantedBy=timers.target\n' "$2" "$4" > "/etc/systemd/system/$1.timer"
}

if [ "$ENVIRONNEMENT" = production ]; then preparer_serveur_neuf; fi

titre "Dépôt du site"
if [ ! -d "$SITE" ]; then git clone -q https://github.com/WILLIAM695672804/RelianceFrontend.git "$SITE"; fi
echo "  $SITE"
mkdir -p "$ETAT/public" "$ETAT/sites"
echo "$ENVIRONNEMENT" > "$ETAT/environnement"

if [ ! -f "$SERVEUR/.env" ]; then ENVIRONNEMENT="$ENVIRONNEMENT" bash "$SERVEUR/deploiement/regler.sh"; fi

GRAPHE="${OSRM_DONNEES:-$HOME/.local/share/reliance-osrm}/actif/cameroun.osrm.properties"
if [ "$ENVIRONNEMENT" = production ] && [ ! -f "$GRAPHE" ]; then
  titre "Itinéraires (carte du Cameroun)"
  OSRM_CPUS=2 OSRM_MEMOIRE=3g bash "$SERVEUR/deploiement/osrm.sh" preparer \
    || echo "  Échec sans gravité : le suivi fonctionnera sans tracé. À reprendre : bash deploiement/osrm.sh preparer"
fi

titre "Liaison avec GitHub"
minuterie reliance-suivi "Reliance : version approuvée dans GitHub" "$SERVEUR/deploiement/suivre.sh" $'OnBootSec=1min\nOnUnitInactiveSec=2min'
minuterie reliance-sauvegarde "Reliance : sauvegarde nocturne" "$SERVEUR/deploiement/sauvegarder.sh" 'OnCalendar=*-*-* 03:00:00'
systemctl daemon-reload
systemctl enable --now reliance-suivi.timer
if [ "$ENVIRONNEMENT" = production ]; then systemctl enable --now reliance-sauvegarde.timer; fi
systemctl start --no-block reliance-suivi.service

titre "Serveur prêt"
echo "  Le déploiement commence dès que la version est approuvée dans GitHub."
echo "  Le suivre :  journalctl -fu reliance-suivi"
if [ "$ENVIRONNEMENT" = production ]; then echo "  Puis créer l'administrateur :  bash $SERVEUR/deploiement/creer-admin.sh"; fi
