#!/usr/bin/env bash
# Dépose sur le VPS la clé Firebase (alertes) et l'adresse Sentry (erreurs), depuis le poste.
#
#   bash deploiement/deposer-cles.sh                                       préproduction
#   SERVEUR=root@reliance-cm.org bash deploiement/deposer-cles.sh production
#
# Aucune valeur n'est affichée. Prend effet au déploiement suivant. Relançable.
set -euo pipefail
cd "$(dirname "$0")/.."
ENVIRONNEMENT="${1:-preproduction}"
if [ "$ENVIRONNEMENT" = production ]; then : "${SERVEUR:?SERVEUR=root@<domaine> est requis en production}"; fi
SERVEUR="${SERVEUR:-root@152.53.116.238}"
FIREBASE="${FIREBASE:-$HOME/.reliance-firebase.json}"
echec() { printf '\033[31m%s\033[0m\n' "$*" >&2; exit 1; }

[ -f "$FIREBASE" ] || echec "Clé Firebase absente : $FIREBASE"
python3 -I - "$FIREBASE" <<'P' || echec "Ce fichier n'est pas une clé de compte de service Firebase."
import json, sys
d = json.load(open(sys.argv[1]))
sys.exit(not (d.get("type") == "service_account" and d.get("project_id") and d.get("private_key") and d.get("client_email")))
P
dsn="$(sed -n 's/^SENTRY_LARAVEL_DSN=//p' .env | head -1)"
[[ "$dsn" =~ ^https://[a-z0-9]+@[a-z0-9.-]+/[0-9]+$ ]] || echec "SENTRY_LARAVEL_DSN absente du .env local."

echo "Connexion à $SERVEUR"
# Les valeurs passent par l'entrée standard : elles n'apparaissent ni à l'écran ni dans la liste des processus.
{
  printf 'FCM_CREDENTIALS=%s\n' "$(base64 -w0 < "$FIREBASE")"
  printf 'SENTRY_LARAVEL_DSN=%s\n' "$dsn"
  printf 'SENTRY_ENVIRONMENT=%s\nSENTRY_TRACES_SAMPLE_RATE=0.1\n' "$ENVIRONNEMENT"
} | ssh -o StrictHostKeyChecking=yes "$SERVEUR" 'set -eu
cd ~/reliance/RelianceBackend
[ -f .env ] || { echo "Fichier .env absent du serveur : rien n’a été changé." >&2; exit 1; }
umask 077
neuf=$(mktemp .env.XXXXXX); trap "rm -f $neuf" EXIT
grep -vE "^(FCM_CREDENTIALS|SENTRY_LARAVEL_DSN|SENTRY_ENVIRONMENT|SENTRY_TRACES_SAMPLE_RATE)=" .env > "$neuf"
[ -z "$(tail -c1 "$neuf")" ] || echo >> "$neuf"
cat >> "$neuf"
[ "$(grep -cE "^(FCM_CREDENTIALS|SENTRY_LARAVEL_DSN)=.+" "$neuf")" = 2 ] || { echo "Transmission incomplète : rien n’a été changé." >&2; exit 1; }
cp -p .env .env.avant-cles
cat "$neuf" > .env; chmod 600 .env .env.avant-cles
echo "  clés déposées ; ancien fichier conservé dans .env.avant-cles"'
echo "Étape suivante, sur le serveur : bash deploiement/suivre.sh --forcer"
