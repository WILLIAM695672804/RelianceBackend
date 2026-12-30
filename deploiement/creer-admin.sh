#!/usr/bin/env bash
# Crée le premier administrateur, une fois Reliance en service. À lancer sur le serveur.
#
#   bash deploiement/creer-admin.sh
#
# Le mot de passe est chiffré en base ; il n'est écrit dans aucun fichier.
set -euo pipefail
cd "$(dirname "$0")/.."
echec() { printf '\033[31m%s\033[0m\n' "$*" >&2; exit 1; }
composer_() { docker compose --env-file .env -f deploiement/docker-compose.production.yml "$@"; }
sql() { composer_ exec -T base sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -tA -v adresse="$1"' _ "$1"; }
nombre() { echo "select count(*) from users u join model_has_roles m on m.model_id = u.id join roles r on r.id = m.role_id where r.name = 'admin' and lower(u.email) = lower(:'adresse');" | sql "$1"; }

[ -n "$(composer_ ps -q --status running api)" ] || echec "Reliance n'est pas encore en service : journalctl -u reliance-suivi"

read -rp "Adresse de l'administrateur : " ADMIN_EMAIL
[[ "$ADMIN_EMAIL" =~ ^[^[:space:]@\'\"]+@[^[:space:]@\'\"]+\.[^[:space:]@\'\"]+$ ]] || echec "Adresse invalide."
# Le semeur donnerait le rôle à un compte existant sans changer son mot de passe : il pourrait être à un tiers.
[ "$(echo "select count(*) from users where lower(email) = lower(:'adresse');" | sql "$ADMIN_EMAIL")" = 0 ] \
  || echec "Un compte utilise déjà cette adresse : rien n'a été changé."
read -rsp "Mot de passe (12 caractères au moins) : " ADMIN_PASSWORD; echo
[ "${#ADMIN_PASSWORD}" -ge 12 ] || echec "Trop court."
read -rsp "Le même, une seconde fois : " confirmation; echo
[ "$ADMIN_PASSWORD" = "$confirmation" ] || echec "Les deux saisies diffèrent."

export ADMIN_EMAIL ADMIN_PASSWORD
# Configuration relue sans le cache, qui ignorerait ces deux valeurs.
composer_ run --rm -T -e ADMIN_EMAIL -e ADMIN_PASSWORD -e APP_CONFIG_CACHE=/tmp/sans-cache.php \
  api php artisan db:seed --class=AdminUserSeeder --force </dev/null
[ "$(nombre "$ADMIN_EMAIL")" = 1 ] || echec "L'administrateur n'a pas été créé."
echo "Administrateur créé : https://$(sed -n 's/^DOMAINE=//p' .env)/connexion"
