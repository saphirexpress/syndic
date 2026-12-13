# Déploiement et exploitation — Syndic App

Guide de mise en production sur un hébergement PHP 8.1+ / MySQL 8 (EthioDeploy, ou tout hébergement Apache standard).
Docker sert uniquement au développement local ; il n'est pas nécessaire en production.

> **Ce que ce guide ne peut pas savoir** : les capacités exactes de votre hébergeur (tâches planifiées, volume persistant,
> reverse proxy, accès SSH). Les points à confirmer avec lui sont marqués **À VÉRIFIER**.

---

## 1. Avant de commencer — checklist

| ☐ | Point | Comment |
|---|---|---|
| ☐ | PHP ≥ 8.1 avec `pdo_mysql`, `mbstring`, `fileinfo`, `dom`, `json` | `php bin/preflight.php` le contrôle |
| ☐ | Base MySQL 8 + compte **dédié** (pas `root`) | fournis par l'hébergeur |
| ☐ | Document root = dossier `public/` | sinon voir § 2.2 |
| ☐ | Hébergeur sans disque persistant : § 4 bis | § 4 bis |
| ☐ | HTTPS actif sur le domaine | `APP_FORCE_HTTPS=true` |
| ☐ | Tâche planifiée (cron) pour sauvegarde + rapprochement | § 5 — **À VÉRIFIER** |
| ☐ | **Ne jamais copier la base locale en production** | elle contient des comptes de test |

## 2. Première mise en ligne

### 2.1 Code

```bash
git clone <depot> && cd syndic
composer install --no-dev --optimize-autoloader     # sans dépendances de développement
```

(Si l'hébergeur déploie depuis GitHub, la commande `composer install` ci-dessus est l'étape de build.)

### 2.2 Document root

Le **document root doit être `public/`**. C'est la seule façon d'isoler `.env`, `vendor/`, `src/`, `config/`, `database/`
et `storage/` du web.

Si l'hébergeur impose la racine du projet, le fichier `.htaccess` à la racine redirige tout vers `public/` : `/.env`,
`/vendor/…`, `/src/…`, `/database/…` répondent alors 404 (comportement testé). C'est un filet de sécurité, pas le réglage recommandé.

### 2.3 Variables d'environnement

À définir dans l'interface de l'hébergeur (ou dans un fichier `.env` **hors dépôt**, jamais commité) :

| Variable | Production | Rôle |
|---|---|---|
| `APP_ENV` | `production` | |
| `APP_DEBUG` | `false` | **jamais `true` en ligne** (afficherait des traces) |
| `APP_FORCE_HTTPS` | `true` | redirection HTTP→HTTPS + HSTS |
| `TRUSTED_PROXIES` | IP du reverse proxy | **À VÉRIFIER** (voir § 6) |
| `DB_HOST` `DB_PORT` `DB_DATABASE` `DB_USERNAME` `DB_PASSWORD` | valeurs de l'hébergeur | |
| `DATABASE_URL` | `mysql://user:pass@hôte:3306/base` | alternative à `DB_*` (add-on d'hébergeur) |
| `BACKUP_DIR` | ex. `/data/syndic/backups` | hors de `public/` (le script refuse sinon) |
| `SESSION_IDLE_MINUTES` / `SESSION_ABSOLUTE_MINUTES` | `30` / `480` | |

### 2.4 Base de données et premier administrateur

```bash
php bin/migrate.php                                   # crée les 13 tables
php bin/seed.php                                      # catégories de dépenses + paramètres (PAS de données de démo en production)
ADMIN_PASSWORD='Un-Mot-De-Passe-Long-1' php bin/create-admin.php syndic@exemple.ma Prénom Nom
```

Puis, dans l'application, connecté en administrateur :

1. **Appartements** : créer les 5 vrais appartements (numéro, propriétaire).
2. **Utilisateurs** : créer un compte résident par appartement.
3. **Caisse → Solde initial** : saisir le solde réel de la caisse à la date de démarrage.
4. **Cotisations** : générer les cotisations des mois à suivre.

### 2.5 Contrôle de mise en production

```bash
php bin/preflight.php
```

Vérifie PHP et ses extensions, `APP_DEBUG=false`, HTTPS forcé, mot de passe MySQL non trivial, dossiers inscriptibles,
justificatifs hors de `public/`, migrations appliquées, un administrateur actif, **absence de comptes de test et
d'appartements de démonstration**, présence des paramètres, et rapprochement financier. Code de sortie `1` si un point
**bloquant** échoue : ne mettez pas en ligne tant qu'il y a un `[FAIL]`.

Contrôles complémentaires : `https://votre-domaine/health` doit répondre `{"status":"ok"}` (sans numéros de version en production),
et `https://votre-domaine/.env` doit répondre 404.

## 3. Mise à jour

```bash
php bin/backup.php                  # 1. toujours sauvegarder avant
git pull && composer install --no-dev --optimize-autoloader
php bin/migrate.php                 # 2. migrations (rejouables sans effet ; une migration modifiée est refusée)
php bin/preflight.php               # 3. contrôle
```

Retour arrière : redéployer la version précédente du code. Il n'existe pas de migration « inverse » : si une migration doit
être défaite, restaurer la sauvegarde faite à l'étape 1 (§ 5.3) — d'où l'importance de sauvegarder avant.

## 4. Justificatifs

Les justificatifs de dépenses (PDF/JPG/PNG, 5 Mo max) sont stockés **dans la base** (table `receipt_files`) : aucun
dossier à rendre persistant, et ils font partie de chaque sauvegarde SQL. Ils sont servis uniquement par l'application
après contrôle des droits. (`RECEIPTS_DIR` n'est plus utilisé.)

## 4 bis. Hébergeur à conteneur sans disque persistant (ex. EthioDeploy)

1. Ajouter l'add-on **MySQL** : l'hébergeur injecte `DATABASE_URL` (`mysql://utilisateur:motdepasse@hôte:port/base`),
   lue par l'application (elle prend le pas sur `DB_*`).
2. Le `Dockerfile` écoute sur `$PORT` (80 en local). Avec `SYNDIC_AUTO_INIT=1`, chaque démarrage exécute
   `bin/init-production.php` : migrations, données de référence, et **premier administrateur seulement s'il n'y en a aucun**
   (`ADMIN_EMAIL`, `ADMIN_PASSWORD`, facultatifs `ADMIN_FIRST_NAME`, `ADMIN_LAST_NAME`).
3. Variables : `APP_ENV=production`, `APP_DEBUG=false`, `SYNDIC_AUTO_INIT=1`, `ADMIN_*`. `APP_FORCE_HTTPS=true` et
   `TRUSTED_PROXIES` seulement après avoir vérifié l'adresse des proxys de l'hébergeur (voir § 6).
4. Pas d'accès shell ni cron : **sauvegarde = Rapports → « Télécharger une sauvegarde »** (admin, journalisé). À faire
   régulièrement et à conserver hors de l'hébergeur. Les sessions sont perdues à chaque redémarrage (reconnexion).

## 5. Sauvegardes et restauration

### 5.1 Sauvegarder

```bash
php bin/backup.php [--out=DOSSIER] [--keep=14]
```

- Dump logique en **PHP pur** (aucun `mysqldump` requis) : instantané cohérent, sans bloquer l'application.
- Produit `syndic-AAAAMMJJ-HHMMSS.sql.gz`, son empreinte `.sha256` (justificatifs inclus). Fichiers en `0600`.
- Rotation : conserve les `--keep` dernières (14 par défaut), supprime les plus anciennes avec leur archive.
- Refuse d'écrire dans `public/`. Code de sortie `1` en cas d'échec.

**Planification** (**À VÉRIFIER** : l'hébergeur doit offrir un cron) — exemple quotidien à 2 h, rapprochement à 3 h :

```
0 2 * * *  cd /chemin/syndic && php bin/backup.php >> storage/logs/backup.log 2>&1
0 3 * * *  cd /chemin/syndic && php bin/reconcile.php >> storage/logs/reconcile.log 2>&1 || echo "ANOMALIE FINANCIERE" | mail -s "Syndic" syndic@exemple.ma
```

> ⚠️ Une sauvegarde qui reste sur le même serveur que la base ne protège pas d'une perte du serveur.
> **Copiez-les régulièrement ailleurs** (autre machine, stockage externe). Elles contiennent les e-mails et les mots de passe
> **hachés** des utilisateurs, ainsi que toutes les données financières : protégez-les (accès restreint, idéalement chiffrées
> lors du transfert et du stockage externe).

### 5.2 Vérifier qu'une sauvegarde est exploitable (à faire régulièrement)

Une sauvegarde jamais restaurée n'est pas une garantie. Restaurez-la dans une base **séparée** :

```bash
# base vide « syndic_verif » créée au préalable, avec les droits pour le compte applicatif
DB_DATABASE=syndic_verif php bin/restore.php storage/backups/syndic-XXXX.sql.gz
DB_DATABASE=syndic_verif php bin/reconcile.php        # la copie doit être financièrement cohérente
```

### 5.3 Restaurer (incident)

```bash
php bin/restore.php storage/backups/syndic-XXXX.sql.gz            # base vide : OK
php bin/restore.php storage/backups/syndic-XXXX.sql.gz --force    # remplace une base existante
php bin/reconcile.php && php bin/preflight.php
```

- Sans `--force`, la restauration **refuse** si la base contient déjà des tables (rien n'est modifié).
- Le fichier est vérifié avant toute écriture : empreinte SHA-256, en-tête Syndic App, fin de fichier présente.
  Un fichier altéré, tronqué ou étranger est refusé.
- Après restauration, le nombre de lignes de chaque table est comparé à celui consigné dans la sauvegarde.
- Les justificatifs sont restaurés avec la base.
- La restauration remplace les tables : **les opérations saisies depuis la sauvegarde sont perdues**.
  Prévenez l'administrateur et refaites les saisies manquantes.

## 6. HTTPS et reverse proxy

- Servir l'application **uniquement en HTTPS**, puis activer `APP_FORCE_HTTPS=true` : redirection 301 (308 pour les `POST`),
  en-tête HSTS (1 an), cookie de session `Secure`.
- Si un reverse proxy de l'hébergeur termine le HTTPS, il doit transmettre `X-Forwarded-Proto: https`.
- **`TRUSTED_PROXIES`** : l'application utilise l'adresse IP du visiteur pour limiter les tentatives de connexion
  (20 échecs / 15 min par IP, 5 par e-mail). Derrière un reverse proxy, `REMOTE_ADDR` est l'IP **du proxy** : tous les visiteurs
  partageraient alors le même compteur et quelques tentatives échouées bloqueraient tout le monde. Renseignez l'IP (ou la plage
  CIDR) du proxy dans `TRUSTED_PROXIES` : `X-Forwarded-For` est alors lu de droite à gauche en ignorant les proxys de confiance,
  et un en-tête forgé par le visiteur n'est jamais cru. **À VÉRIFIER** auprès de l'hébergeur : présence d'un proxy et son adresse.

## 7. Sécurité — état et limites

En place (vérifié par `tests/security_flow.php`, 45 contrôles) :

- **Accès** : chaque route enregistrée est testée pour l'anonyme (redirigé), le résident (403 sur toute route d'administration) et l'administrateur.
- **CSRF** : refus de tout `POST` sans jeton valide (toutes les routes `POST`), jetons à usage unique sur les formulaires financiers.
- **XSS** : Twig échappe toutes les sorties ; aucun `|raw`, aucun `innerHTML` ; CSP stricte `script-src 'self'` (aucun script ni gestionnaire inline, plus aucun CDN : Bootstrap et Chart.js sont servis localement, empreintes SRI vérifiées).
- **SQL** : requêtes préparées partout, aucune concaténation de saisie ; 48 sondes d'injection sans effet.
- **En-têtes** : CSP, `X-Frame-Options: DENY`, `nosniff`, `Referrer-Policy`, `Permissions-Policy`, `Cache-Control: no-store` (rien en cache après déconnexion), HSTS en HTTPS.
- **Sessions** : cookie `HttpOnly` + `SameSite=Lax` (+ `Secure` en HTTPS), régénération à la connexion, expiration d'inactivité et absolue, invalidation à la déconnexion.
- **Mots de passe** : `password_hash` ; politique ≥ 10 caractères avec lettre et chiffre ; blocage anti force brute.
- **Erreurs** : en production, page générique, aucun chemin ni message SQL ; le détail va dans le journal du serveur.
- **Fichiers** : justificatifs hors de `public/`, type MIME réel vérifié, renommés, servis avec CSP `sandbox` et contrôle des droits.
- **Intégrité financière** : transactions SQL, journal de caisse immuable, annulations par écriture inverse unique, rapprochement automatisé.
- **Dépendances** : `composer audit` : aucune vulnérabilité connue (à relancer à chaque mise à jour).

Limites assumées :

- `style-src` conserve `'unsafe-inline'` (attributs `style=""` pour des largeurs) ; cela n'autorise pas l'exécution de scripts.
- Pas de réinitialisation de mot de passe par e-mail ni d'authentification à deux facteurs (hors périmètre) : un mot de passe oublié se réinitialise par l'administrateur.
- La sauvegarde n'est pas chiffrée par l'application (voir § 5.1).
- Ni analyse antivirus des justificatifs, ni WAF : ce sont des protections de l'hébergeur.

## 8. Dépannage

| Symptôme | Cause probable | Action |
|---|---|---|
| Page blanche / erreur 500 | extension PHP manquante, droits, base inaccessible | `php bin/preflight.php` ; journal d'erreurs PHP du serveur |
| Tous les utilisateurs bloqués à la connexion | reverse proxy : tous partagent une IP | renseigner `TRUSTED_PROXIES` (§ 6) |
| Boucle de redirection HTTPS | le proxy ne transmet pas `X-Forwarded-Proto` | le faire configurer, ou désactiver `APP_FORCE_HTTPS` le temps du diagnostic |
| Graphiques absents | `public/assets/vendor/` non déployé | vérifier que le dossier est dans le dépôt |
| `bin/reconcile.php` signale une anomalie | écriture de caisse incohérente (saisie directe en base ?) | ne rien corriger à la main ; analyser avec le code d'anomalie, restaurer si nécessaire |
