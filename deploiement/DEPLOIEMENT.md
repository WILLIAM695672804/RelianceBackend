# Mise en ligne de Reliance

| Branche (serveur et site) | Adresse | Mise en service | Paiements |
|---|---|---|---|
| `main` | https://reliance-cm.org | après approbation dans GitHub | fermés |
| `preprod` | https://reliance.the7ing.site | automatique | simulés |

Après les tests, GitHub fait avancer la branche `en-service/production` ou `en-service/preproduction` du dépôt. Le
serveur la consulte toutes les deux minutes (`suivre.sh`), sauvegarde la base, reconstruit, migre, contrôle, et revient
à la version précédente en cas d'échec (sans annuler les migrations). GitHub ne détient aucun secret ni aucun accès au
serveur ; il lit le résultat sur `/version.json`.

## Installer la production

Sur le serveur neuf (Debian), en root :

```bash
apt update && apt install -y git
mkdir -p ~/reliance && cd ~/reliance
git clone https://github.com/WILLIAM695672804/RelianceBackend.git
bash RelianceBackend/deploiement/installer.sh production
```

Approuver ensuite la mise en service dans GitHub, onglet *Actions* de chacun des deux dépôts, puis :

```bash
journalctl -fu reliance-suivi            # suivre le déploiement
cd ~/reliance/RelianceBackend
bash deploiement/creer-admin.sh          # premier administrateur
```

Alertes sur téléphone et suivi des erreurs, depuis le poste de développement :

```bash
SERVEUR=root@reliance-cm.org \
  bash deploiement/deposer-cles.sh production
```

## Exploiter

| Besoin | Commande, dans `~/reliance/RelianceBackend` |
|---|---|
| Appliquer un changement de `.env`, ou réessayer après un échec | `bash deploiement/suivre.sh --forcer` |
| Modifier les réglages (ouvrir les paiements…) | `bash deploiement/regler.sh --forcer`, puis la commande précédente |
| État des services | `bash deploiement/deployer.sh --etat` |
| Sauvegarder maintenant | `bash deploiement/sauvegarder.sh` |
| Revenir à une version antérieure | dans GitHub, relancer le travail « mise-en-service » de cette version |

`PAIEMENTS=fermes` fait refuser par nginx les recharges, les retraits, les acceptations de devis et les règlements. Le
code n'est pas concerné : un client sans solde ne peut donc pas choisir un technicien qui facture son déplacement.

La sauvegarde nocturne (`~/sauvegardes`, 14 jours) reste sur le serveur : en copier régulièrement une ailleurs.

## Relier la préproduction

Sur le serveur partagé, une seule fois ; `publier.sh` n'a ensuite plus lieu d'être :

```bash
cd ~/reliance && git -C RelianceBackend fetch
git -C RelianceBackend checkout preprod
bash RelianceBackend/deploiement/installer.sh preproduction
```

# Préproduction : installation d'origine, sur le serveur partagé

Second locataire du serveur : SASI y tourne déjà et détient, par son frontal
Caddy, les ports 80 et 443. Reliance ne publie aucun port.

```
Internet ─► Caddy (frontal partagé, 80/443)
              ├─ smartpredict.the7ing.site ──► SASI
              └─ reliance.the7ing.site ─────► reliance-web (nginx)
                                                ├─ /api, /sanctum, /broadcasting ─► api (php-fpm)
                                                ├─ /app, /apps ───────────────────► reverb (WebSocket)
                                                ├─ /storage ──────────────────────► volume, lecture seule
                                                └─ le reste ──────────────────────► interface React
```

Six conteneurs : `base` (PostgreSQL 16 + PostGIS), `cache` (Redis), `api`
(php-fpm 8.3), `reverb`, `planificateur`, `web` (nginx + interface compilée).

## Un seul nom de domaine

L'authentification repose sur Sanctum en mode SPA, donc sur un cookie de
session et un jeton CSRF. Entre deux origines, ce cookie est « cross-site » : il
faut `SameSite=None`, l'en-tête `X-XSRF-TOKEN`, une configuration CORS exacte,
et la moindre erreur rend un `419` sans explication. Sur une origine unique,
aucune de ces pièces n'est nécessaire — c'est nginx qui répartit par chemin.

## 1. Avant de commencer

Trois choses ne s'improvisent pas au moment du déploiement :

| À obtenir | Pourquoi | Sans quoi |
|---|---|---|
| Compte SMTP | vérification d'adresse, réinitialisation de mot de passe | `reliance:verifier-production` refuse le déploiement |
| Clés NotchPay (`business.notchpay.co`) : publique, privée, signature | encaissement et webhooks | idem ; et sans la clé de signature, tout webhook est refusé (503) |

**En préproduction, les clés NotchPay ne sont pas nécessaires.** `regler.sh`
propose de simuler les paiements : le parcours se déroule en entier — un
paiement part « en attente », comme un push USSD, puis se confirme au bout de
cinq secondes et crédite le portefeuille —, sans compte marchand, sans argent
et sans webhook venu de l'extérieur. Les références portent le préfixe `SIM-`,
reconnaissables d'un coup d'œil en base. `PREPRODUCTION=true` doit alors être
déclaré : `reliance:verifier-production` refuse un serveur qui simulerait sans
le dire.
| Enregistrement DNS `A` pour `reliance` vers l'IP du serveur | certificat Let's Encrypt | le script s'arrête avant de construire |

Le DNS se règle chez LWS, rubrique **Zone DNS** — jamais « Sous-domaines », qui
écraserait les enregistrements existants. TTL de quinze minutes.

## 2. Récupérer le code

Les deux dépôts doivent être côte à côte : la composition compile l'interface
depuis `../RelianceFrontend`.

```bash
mkdir -p ~/reliance && cd ~/reliance
git clone https://github.com/WILLIAM695672804/RelianceBackend.git
git clone -b devFrontend https://github.com/WILLIAM695672804/RelianceFrontend.git
cd RelianceBackend
```

`-b devFrontend` n'est pas un détail : la branche `main` de l'interface a
soixante-trois commits de retard. Sans elle, vous déploieriez une version
ancienne, et le `Dockerfile` de l'interface n'y serait même pas.

## 3. Régler

```bash
bash deploiement/regler.sh
```

Il demande le domaine, le SMTP, les clés NotchPay et le premier administrateur ;
il engendre lui-même `APP_KEY`, le mot de passe de la base et les trois clés de
Reverb, écrit `.env` en `600`, et vérifie que docker compose le relit.

## 4. Déployer

```bash
bash deploiement/deployer.sh --semer
```

`--semer` ne sert que la première fois : il remplit les tables de référence et
crée l'administrateur. Ensuite, `bash deploiement/deployer.sh` suffit.

Déroulé : contrôles, réseau partagé, construction des images, démarrage, attente
de la base, migrations, vérification de l'extension PostGIS, semences, caches de
configuration, `reliance:verifier-production`, dépôt du fichier de site dans le
frontal et rechargement, puis relevé d'état.

**Comptez quinze à vingt-cinq minutes la première fois** : `composer install` et
la compilation de l'interface sont longues sur deux cœurs ARM.

## 5. Vérifier

```bash
bash deploiement/deployer.sh --etat
```

Le SMTP mérite un essai à part : le mot de passe est saisi une fois, en
aveugle, et une faute de frappe ne se verrait qu'à la première inscription,
sous la forme d'un courriel qui n'arrive jamais.

```bash
docker compose --env-file .env -f deploiement/docker-compose.production.yml \
    run --rm -T api php artisan reliance:tester-courriel vous@exemple.com
```

Puis ouvrir `https://reliance.the7ing.site`.

## Mémoire : le point à surveiller

La machine a 3,8 Gio et 2 Gio d'échange, partagés avec SASI. Chaque service
porte une borne (`mem_limit`) pour qu'une fuite dans l'un n'emporte pas les
deux applications : au total 1,7 Gio au plus pour Reliance.

Le pic n'est pas à l'exécution mais à la **compilation de l'interface** : React
19, MapLibre et TypeScript demandent près de 1,5 Gio. `NODE_OPTIONS` les borne
dans le Dockerfile. Si la construction meurt sur un `Killed` sans autre message,
c'est la mémoire : portez l'échange à 4 Go avant de recommencer.

```bash
swapoff /echange && fallocate -l 4G /echange && chmod 600 /echange
mkswap /echange && swapon /echange && free -h
```

## Publier depuis le poste de développement

```bash
bash deploiement/publier.sh
```

À lancer dans un terminal : le mot de passe du serveur est demandé une fois. Le script transmet la branche
`main` locale sans passer par GitHub, sauvegarde la base, copie le graphe routier s'il a changé, exécute
`deployer.sh`, puis vérifie Reliance, OSRM et SASI. `--sans-osrm` omet le moteur d'itinéraires.

## Mettre à jour

```bash
cd ~/reliance/RelianceBackend && git pull
cd ../RelianceFrontend && git pull            # branche devFrontend
cd ../RelianceBackend && bash deploiement/deployer.sh
```

Le déploiement reconstruit ce qui a changé, rejoue les migrations, recompile les
caches et relance les services. Rien à recréer à la main.

## Sauvegarder

```bash
mkdir -p ~/sauvegardes
cat > ~/sauvegarder-reliance.sh <<'FIN'
#!/bin/sh
jour=$(date +%F)
cd "$HOME/reliance/RelianceBackend" || exit 1
docker compose --env-file .env -f deploiement/docker-compose.production.yml \
    exec -T base pg_dump -U reliance_user -d reliance_db --format=custom \
    > "$HOME/sauvegardes/reliance-$jour.dump"
docker run --rm -v reliance_storage:/s -v "$HOME/sauvegardes":/out alpine \
    tar czf "/out/reliance-storage-$jour.tgz" -C /s .
find "$HOME/sauvegardes" -name 'reliance-*' -mtime +14 -delete
FIN
chmod +x ~/sauvegarder-reliance.sh
(crontab -l 2>/dev/null; echo "0 3 * * * $HOME/sauvegarder-reliance.sh") | crontab -
```

Le volume `storage` compte autant que la base : il contient les pièces jointes
et les documents d'identité. Une sauvegarde jamais restaurée n'est pas une
sauvegarde — essayez-en une sur une base vide.

## Pannes courantes

| Symptôme | Cause probable | Vérification |
|---|---|---|
| `Killed` pendant la construction | mémoire épuisée | `free -h`, puis porter l'échange à 4 Go |
| `419` à la connexion | `SESSION_DOMAIN` ou `SANCTUM_STATEFUL_DOMAINS` ne correspond pas au domaine servi | `grep -E 'SESSION_DOMAIN|SANCTUM' .env` |
| `502` sur `/api` | php-fpm arrêté | `... logs --tail 30 api` |
| interface vide, console en erreur sur `127.0.0.1` | interface compilée sans `VITE_API_URL` | reconstruire : `... build --no-cache web` |
| WebSocket qui ne se connecte pas | `PUSHER_APP_KEY` différent entre `.env` et l'interface compilée | reconstruire `web` après tout changement de clé |
| webhooks NotchPay en `503` | `NOTCHPAY_HASH_KEY` absente | `reliance:verifier-production` |
| `extension postgis absente` | image de base sans PostGIS | la composition impose `imresamu/postgis`, construction ARM64 du projet PostGIS |
