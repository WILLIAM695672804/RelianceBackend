#!/usr/bin/env bash
# Met en service la version approuvée dans GitHub. Lancé toutes les deux minutes par reliance-suivi.timer.
#
#   bash deploiement/suivre.sh             déploie s'il y a du nouveau
#   bash deploiement/suivre.sh --forcer    redéploie (après un changement de .env ou un échec)
#
# GitHub n'a aucun accès à ce serveur : c'est lui qui lit les branches publiques « en-service/<environnement> ».
set -euo pipefail

RACINE="$(cd "$(dirname "$0")/../.." && pwd)"
SERVEUR="$RACINE/RelianceBackend"; SITE="$RACINE/RelianceFrontend"; ETAT="$RACINE/etat"

dire() { printf '%s  %s\n' "$(date '+%F %T')" "$*"; }
voulue() { git -C "$1" ls-remote origin "refs/heads/en-service/$ENVIRONNEMENT" | cut -f1; }
version() { git -C "$1" rev-parse HEAD; }

placer() { # dépôt, version
  if [ -n "$(git -C "$1" status --porcelain --untracked-files=no)" ]; then
    dire "Fichiers modifiés à la main dans $1 : rien n'a été changé."; return 1
  fi
  git -C "$1" fetch -q origin "refs/heads/en-service/$ENVIRONNEMENT"
  git -C "$1" checkout -q --detach "$2"
}

# Lu par GitHub sur https://<domaine>/version.json pour confirmer la mise en service.
publier_etat() { # état, version du serveur, version du site
  printf '{"etat":"%s","serveur":"%s","site":"%s","date":"%s"}\n' "$1" "$2" "$3" "$(date -Is)" > "$ETAT/public/version.json"
}

deployer() { PASSER_BRANCHE=1 bash "$SERVEUR/deploiement/deployer.sh" --semer-si-vide </dev/null; }

repond() {
  local domaine essai; domaine="$(sed -n 's/^DOMAINE=//p' "$SERVEUR/.env")"
  for essai in $(seq 30); do
    if curl -fsS -m 10 -o /dev/null "https://$domaine/api/v1/skills" 2>/dev/null \
      && curl -fsS -m 10 -o /dev/null "https://$domaine/" 2>/dev/null; then return 0; fi
    sleep 4
  done
  dire "https://$domaine ne répond pas correctement."; return 1
}

principal() {
  ENVIRONNEMENT="$(cat "$ETAT/environnement")"
  mkdir -p "$ETAT/public"
  exec 9> "$ETAT/verrou"; flock -n 9 || { dire "Un déploiement est déjà en cours."; exit 0; }

  local v s ancien_v ancien_s
  v="$(voulue "$SERVEUR")"; s="$(voulue "$SITE")"
  if [ -z "$v" ] || [ -z "$s" ]; then dire "En attente d'une première approbation dans GitHub."; exit 0; fi
  if [ "${1:-}" != --forcer ]; then
    [ "$(cat "$ETAT/en-service" 2>/dev/null || true)" != "$v $s" ] || exit 0
    [ "$(cat "$ETAT/echec" 2>/dev/null || true)" != "$v $s" ] || exit 0
  fi

  ancien_v="$(version "$SERVEUR")"; ancien_s="$(version "$SITE")"
  dire "Déploiement : serveur ${v:0:7}, site ${s:0:7}"
  if [ -n "$(docker ps -q --filter name=reliance-base)" ]; then bash "$SERVEUR/deploiement/sauvegarder.sh" base; fi

  if placer "$SERVEUR" "$v" && placer "$SITE" "$s" && deployer && repond; then
    echo "$v $s" > "$ETAT/en-service"; rm -f "$ETAT/echec"; publier_etat en-service "$v" "$s"
    # Images remplacées : sans ce ménage, chaque version occupe le disque. Jamais sur un serveur partagé.
    if [ "$ENVIRONNEMENT" = production ]; then docker image prune -f >/dev/null; docker builder prune -f --filter until=336h >/dev/null; fi
    dire "En service."; return 0
  fi

  echo "$v $s" > "$ETAT/echec"
  publier_etat echec "$v" "$s"
  if [ -s "$ETAT/en-service" ] && [ "$ancien_v $ancien_s" != "$v $s" ]; then
    dire "Échec : retour à la version précédente (les migrations de la base ne sont pas annulées)."
    if placer "$SERVEUR" "$ancien_v" && placer "$SITE" "$ancien_s" && deployer && repond; then
      dire "Version précédente rétablie."
    else
      dire "RETOUR IMPOSSIBLE : intervention nécessaire."
    fi
  fi
  exit 1
}

# Sur une seule ligne : « git » remplace ce fichier pendant son exécution.
principal "$@"; exit
