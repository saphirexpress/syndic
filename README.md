# Syndic App

Application de gestion d'un syndic de copropriété (5 appartements, cotisation mensuelle de 100 DH) —
PHP 8.3, Slim 4, Twig, Bootstrap 5, JavaScript natif, PDO, MySQL 8. Aucun ORM, aucun framework JS.

**Sommaire** : [Local](#développement-local-docker--optionnel) · [Base](#base-de-données) · [Auth](#authentification-et-rôles) ·
[Appartements](#appartements) · [Paiements](#cotisations-et-paiements) · [Dépenses](#dépenses) · [Caisse](#caisse) ·
[Tableau de bord](#tableau-de-bord) · [Rapports](#rapports-et-exports) · [Tests](#tests) · [Sécurité](#sécurité) ·
[Exploitation](#exploitation) · [Déploiement](#déploiement-github--ethiodeploy) · [Structure](#structure)

Documentation détaillée : [docs/DEPLOIEMENT.md](docs/DEPLOIEMENT.md) (mise en production, sauvegardes, restauration) ·
[docs/DATABASE.md](docs/DATABASE.md) (modèle de données).

## Développement local (Docker — optionnel)

```bash
cp .env.example .env                      # puis ajuster les mots de passe
docker compose up -d --build              # démarrer
docker compose logs -f                    # logs
docker compose exec app bash              # shell dans le conteneur PHP
docker compose exec app composer install  # dépendances
docker compose down                       # arrêter (les données MySQL persistent)
```

- Application : http://localhost:8090 (`APP_PORT`)
- Santé PHP/MySQL : http://localhost:8090/health
- phpMyAdmin : http://localhost:8081 (lié à 127.0.0.1, local uniquement)

## Base de données

```bash
docker compose exec app php bin/migrate.php        # migrations (rejouables sans effet)
docker compose exec app php bin/seed.php           # données initiales
docker compose exec app php bin/verify-schema.php  # vérification du schéma
```

Documentation du modèle : [docs/DATABASE.md](docs/DATABASE.md).

## Authentification et rôles

- Création du premier administrateur (local ou production) :
  `ADMIN_PASSWORD='MotDePasse123' php bin/create-admin.php email@exemple.ma Prénom Nom`
  (dans Docker : `docker compose exec -e ADMIN_PASSWORD=... app php bin/create-admin.php ...`).
- Rôles : `admin` (syndic) et `resident` (lié à un appartement). Les droits sont vérifiés côté serveur
  (`AuthMiddleware`, `RoleMiddleware`, contrôle d'appartement dans les controllers).
- Sécurité : `password_hash`, session régénérée à la connexion, cookie HttpOnly/SameSite (Secure en HTTPS),
  expiration (`SESSION_IDLE_MINUTES`=30, `SESSION_ABSOLUTE_MINUTES`=480), blocage après 5 échecs / 15 min par email
  (20 par IP), jeton CSRF sur tous les formulaires.
- Derrière un proxy, l'IP utilisée est `REMOTE_ADDR` (`X-Forwarded-For` n'est pas cru).
- Tests d'intégration : `docker compose exec app php tests/auth_flow.php`

## Appartements

- Admin : liste, création, modification, activation/désactivation (`/apartments`). Aucun appartement n'est jamais
  supprimé (désactivation seulement ; la base refuse la suppression s'il a des opérations).
- Un appartement ne peut être désactivé que si aucun compte utilisateur actif n'y est rattaché.
- Fiche `/apartments/{id}` : détails, cotisations, paiements, dû/payé/reste et indicateur « à jour / en retard »
  (calculés depuis la base ; les paiements annulés ne comptent pas). Un résident ne voit que son appartement.
- Tests : `docker compose exec app php tests/apartments_flow.php`

## Cotisations et paiements

- **Cotisations** (`/contributions`, admin) : génération mensuelle (montant = paramètre `monthly_contribution`, 100 DH),
  idempotente (contrainte unique appartement+mois+année). Vues : par mois, impayés (périodes échues), paiements partiels,
  avec total attendu / encaissé / reste à percevoir.
- **Paiements** (`/payments`, admin) : le paiement est réparti **explicitement** sur une ou plusieurs cotisations
  (partiel, solde, ou anticipé : générer d'abord les mois futurs). Le total réparti doit égaler le montant ; une affectation
  ne peut pas dépasser le reste dû. Un jeton à usage unique empêche le double envoi.
- Chaque paiement = **une transaction SQL** : paiement + affectations + statuts + écriture de caisse (`transactions`) + audit.
  Seuls les paiements réellement encaissés alimentent la caisse.
- **Annulation** : motif obligatoire, paiement conservé (statut `cancelled`), cotisations de nouveau dues, écriture inverse
  (`reversal`) en caisse. Un paiement validé n'est jamais modifié.
- **Reçus PDF** (`/payments/{id}/receipt`, Dompdf) : admin, ou résident pour son appartement uniquement.
- Statut d'une cotisation = recalculé depuis les affectations de paiements *valides* (source de vérité).
- Tests : `docker compose exec app php tests/payments_flow.php`

## Dépenses

- **Variables** (`/expenses/new`) : catégorie, libellé, description, montant, date, « effectué par », justificatif facultatif.
  **Fixes** : modèles récurrents (`/recurring-expenses`, mensuel / trimestriel / annuel, début, fin facultative, actif) ;
  le syndic **valide** la génération d'un mois (`/recurring-expenses/generate`) → dépenses « en attente ».
  Une même dépense récurrente ne peut pas être générée deux fois pour une période (contrainte unique + contrôle applicatif).
- **Comptabilisation** : « en attente » = aucun effet sur la caisse ; « payée » = sortie de caisse (même transaction SQL) ;
  annuler une dépense payée ajoute une écriture inverse. Une dépense payée n'est jamais modifiée (annuler puis recréer).
- **Justificatifs** : PDF/JPG/JPEG/PNG, 5 Mo max, type MIME réel vérifié (et cohérent avec l'extension), fichier renommé
  (32 hex aléatoires), stocké **en base** (table `receipt_files`, jamais dans `public/`), servi uniquement par
  `/expenses/{id}/receipt` après contrôle des droits. Résident : dépenses **payées** uniquement (liste, détail, justificatif).
- Filtres : catégorie, fixe/variable, mois, année, statut (admin) ; totaux mensuels fixes / variables / payé / en attente.
- Tests : `docker compose exec app php tests/expenses_flow.php`

## Caisse

- **Solde = solde initial + entrées − sorties**, toujours recalculé depuis le journal `transactions` (jamais stocké).
  Journal `/cash` : filtres date / type / source, solde cumulé par ligne, pagination, récapitulatif mensuel avec report
  (ouverture d'un mois = clôture du précédent), export CSV (Excel FR, anti-injection de formule), détail d'une écriture.
- **Écritures immuables** : aucune route ni méthode de modification/suppression ; une correction = annulation tracée
  (écriture inverse chaînée à l'originale, une seule fois). Les paiements et dépenses écrivent leur écriture dans la
  même transaction SQL que l'opération.
- **Solde initial** (`/cash/opening`) : versionné ; le corriger annule l'ancienne version (écriture inverse) puis crée la
  nouvelle ; négatif autorisé ; formulaire à jeton unique.
- **Rapprochement** (`/cash/reconciliation` ou `php bin/reconcile.php`, code de sortie 1 si anomalie, utilisable en
  tâche planifiée) : compare journal ↔ paiements, dépenses, annulations, affectations et statuts de cotisations.
- Résident : solde, totaux, récapitulatif mensuel et journal **anonymisé** (pas d'appartement ni de référence de paiement,
  pas de motif d'annulation, pas de détail ni d'export).
- Tests : `docker compose exec app php tests/cash_flow.php`

## Tableau de bord

La page d'accueil `/` (alias `/dashboard`) est le tableau de bord, accessible à tout utilisateur connecté.

- **Indicateurs** : solde actuel, recettes et dépenses du mois, cotisations attendues / encaissées / reste, nombre d'appartements à jour / en retard.
- **Graphiques** (Chart.js) : recettes/dépenses sur 12 mois, répartition charges fixes/variables, évolution du solde, suivi des cotisations par appartement.
- **Dernières opérations** : date, libellé, appartement ou catégorie, type, montant.
- **Période** : filtre mois/année (`/?year=2026&month=3`) ; fenêtre de 12 mois se terminant au mois choisi. Une période invalide retombe sur le mois courant.
- **Actualisation** : bouton, rafraîchissement automatique toutes les 60 s et au retour sur l'onglet, via `GET /dashboard/data` (JSON, `no-store`). Les chiffres sont recalculés depuis la base à chaque appel, donc toute opération est visible immédiatement.
- **Rôles** : l'administrateur voit le détail par appartement et les retards. Un résident voit les totaux de l'immeuble, son propre appartement (« Mon appartement ») et un journal anonymisé ; aucune donnée des autres appartements n'est envoyée au navigateur.
- **Règles de calcul** : recettes et dépenses sont nettes des annulations (écritures d'annulation), les dépenses en attente et le solde d'ouverture sont exclus des flux du mois, et le solde provient du journal de caisse (même source que la page Caisse).
- Test : `php tests/dashboard_flow.php`.

## Rapports et exports

Menu **Rapports** (`/reports`). Chaque rapport s'affiche à l'écran (imprimable) et s'exporte en **PDF**, **Excel (.xlsx)** et **CSV** via `?format=pdf|xlsx|csv`.

| Rapport | URL | Accès |
|---|---|---|
| Mensuel (synthèse de caisse, recettes, dépenses, dépenses par catégorie, cotisations par appartement) | `/reports/monthly?year=2026&month=3` | administrateur |
| Annuel (évolution mensuelle de la caisse, dépenses par catégorie, cotisations par appartement, taux de recouvrement) | `/reports/annual?year=2026` | administrateur |
| Relevé d'appartement (arriérés, cotisations, paiements de l'année) | `/reports/apartment?apartment_id=3&year=2026` | administrateur : tous ; résident : le sien uniquement (403 sinon) |

- **Un seul calcul, quatre formats** : `ReportService` produit un modèle de tableaux que l'écran, le PDF, l'Excel et le CSV se contentent de mettre en forme ; les chiffres sont donc identiques partout. Ils proviennent du journal de caisse (recettes et dépenses nettes des annulations, dépenses en attente exclues) et sont les mêmes que ceux du tableau de bord.
- **Cohérence vérifiée** : ouverture + recettes − dépenses (+ éventuel solde initial/correction) = clôture, et l'ouverture d'un mois est la clôture du mois précédent.
- **Excel sans dépendance** : le `.xlsx` est écrit directement (XML + archive ZIP), sans PhpSpreadsheet ni extension `zip`/`gd`, donc compatible avec un hébergement mutualisé. Les montants sont de vrais nombres.
- **Sécurité** : les cellules CSV commençant par `= + - @` sont neutralisées ; dans l'Excel les textes ne sont jamais des formules ; l'HTML est échappé. Les exports sont envoyés en pièce jointe (`nosniff`, `no-store`) et chaque export est tracé dans le journal d'audit (`report_exported`).
- Le CSV utilise `;` et un BOM UTF-8 (ouverture directe dans Excel en français).
- Test : `php tests/reports_flow.php`.

## Tests

Toute la batterie (517 vérifications automatiques, ~2 min) :

```bash
docker compose exec app php tests/run_all.php            # ajouter --quick pour sauter le test de performance
```

| Suite | Contrôle |
|---|---|
| `bin/verify-schema.php` | contraintes de la base (clés, unicité, CHECK) |
| `tests/auth_flow.php`, `apartments_flow.php`, `payments_flow.php`, `expenses_flow.php`, `cash_flow.php`, `dashboard_flow.php`, `reports_flow.php` | un module chacun, de bout en bout par HTTP |
| `tests/security_flow.php` | **toutes les routes** (anonyme / résident / admin), CSRF, XSS, injection SQL, en-têtes, IP derrière proxy, redirection HTTPS |
| `tests/financial_invariants.php [URL] [graine]` | 300 opérations aléatoires reproductibles : solde = modèle indépendant, statuts, annulations uniques, rapprochement |
| `tests/backup_flow.php` | sauvegarde → restauration dans une base jetable → comparaison table par table |
| `tests/perf_check.php` | pages lourdes sur 5 ans d'historique, plans d'exécution |

Les tests créent leurs propres données (préfixes `T8-`, `T9-`, `TF-`…) sur des années isolées (2008–2017) et les suppriment.

## Sécurité

Résumé (détail, limites et preuves : [docs/DEPLOIEMENT.md § 7](docs/DEPLOIEMENT.md)) : accès contrôlé côté serveur sur chaque route,
CSRF sur tous les `POST`, requêtes préparées, sorties échappées, CSP stricte sans script inline ni CDN (Bootstrap et Chart.js
servis localement), HSTS/HTTPS forcé en production, cookies `HttpOnly`/`SameSite`/`Secure`, anti force brute (par e-mail et par IP),
pages d'erreur sans détail technique, justificatifs hors de `public/`, journal de caisse immuable, rapprochement automatisé.

## Exploitation

| Commande | Rôle |
|---|---|
| `php bin/preflight.php` | contrôle de mise en production (config, comptes de test, dossiers, migrations, cohérence) — `1` si bloquant |
| `php bin/backup.php [--keep=14]` | sauvegarde de la base (PHP pur, SHA-256, justificatifs inclus), avec rotation |
| `php bin/restore.php FICHIER [--force]` | restauration contrôlée (refuse d'écraser sans `--force`) |
| `php bin/reconcile.php` | rapprochement financier — `1` si anomalie (à planifier chaque nuit) |
| `php bin/migrate.php` · `seed.php` · `create-admin.php` | base de données et premier administrateur |

Variables d'environnement (`.env.example`) :

| Variable | Défaut | Rôle |
|---|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` | **`APP_DEBUG=false` en ligne** |
| `APP_FORCE_HTTPS` | `false` | redirection HTTPS + HSTS |
| `TRUSTED_PROXIES` | vide | IP/CIDR du reverse proxy dont on croit `X-Forwarded-For` |
| `DB_HOST` `DB_PORT` `DB_DATABASE` `DB_USERNAME` `DB_PASSWORD` | — | connexion MySQL |
| `DATABASE_URL` | — | `mysql://user:pass@hôte:port/base` (remplace `DB_*`) |
| `SYNDIC_AUTO_INIT` | `0` | `1` : migrations + premier admin (`ADMIN_EMAIL`/`ADMIN_PASSWORD`) à chaque démarrage du conteneur |
| `BACKUP_DIR` | `storage/backups` | sauvegardes (hors de `public/`) |
| `SESSION_IDLE_MINUTES` / `SESSION_ABSOLUTE_MINUTES` | `30` / `480` | durée des sessions |

## Déploiement GitHub → EthioDeploy

Docker n'est **pas** requis en production. Procédure complète, checklist et dépannage : [docs/DEPLOIEMENT.md](docs/DEPLOIEMENT.md).

1. `git init && git add . && git commit` (`.env`, `vendor/` et `storage/*` sont ignorés), puis pousser sur GitHub.
2. Sur EthioDeploy : connecter le dépôt, runtime PHP 8.3 + Apache, **document root = `public/`**.
3. Build : `composer install --no-dev --optimize-autoloader`.
4. Variables d'environnement : `APP_ENV=production`, `APP_DEBUG=false`, `APP_FORCE_HTTPS=true`, `DB_*` ou `DATABASE_URL` (voir `docs/DEPLOIEMENT.md` § 4 bis pour un hébergeur à conteneur).
5. `php bin/migrate.php && php bin/seed.php`, puis `ADMIN_PASSWORD=… php bin/create-admin.php email Prénom Nom`.
6. `php bin/preflight.php` doit se terminer sans `[FAIL]`. Tester `/health` et `/login` en HTTPS.
7. Planifier `bin/backup.php` et `bin/reconcile.php` (cron de l'hébergeur — à confirmer), et copier les sauvegardes hors du serveur.

Ne **jamais** importer la base locale en production (comptes de test, appartements de démonstration).

## Structure

```
public/        point d'entrée (index.php), .htaccess, assets/ (js, css, vendor/ : Bootstrap, Chart.js — servis localement)
src/           Controllers · Services (règles métier) · Repositories (SQL) · Middleware · Database · Support
templates/     Twig (layouts, un dossier par module)
config/        app.php (variables d'environnement), services.php (câblage), routes.php
database/      migrations SQL versionnées
bin/           migrate, seed, create-admin, preflight, backup, restore, reconcile, verify-schema
tests/         suites d'intégration, test de sécurité, invariants financiers, performance, run_all.php
docs/          DATABASE.md, DEPLOIEMENT.md
storage/       cache, logs, receipts, backups (ignorés par Git)
docker/        configuration de développement local
.htaccess      filet de sécurité si le document root ne peut pas être public/
```
