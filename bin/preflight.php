<?php
declare(strict_types=1);

// Contrôle de mise en production. Usage : php bin/preflight.php
// Code de sortie 1 si un point BLOQUANT échoue (utilisable dans le déploiement). [WARN] = à examiner, non bloquant.
// En APP_ENV=production, les réglages de développement sont bloquants ; en local ils ne sont que signalés.
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
if (is_file($root . '/.env')) Dotenv\Dotenv::createImmutable($root)->safeLoad();
$cfg  = require $root . '/config/app.php';
$prod = $cfg['env'] === 'production';

$fails = 0; $warns = 0;
$ok   = function (string $m) { echo "[OK]   $m" . PHP_EOL; };
$warn = function (string $m) use (&$warns) { $warns++; echo "[WARN] $m" . PHP_EOL; };
$fail = function (string $m) use (&$fails) { $fails++; echo "[FAIL] $m" . PHP_EOL; };
$must = fn(bool $cond, string $good, string $bad, bool $blocking = true) => $cond ? $ok($good) : ($blocking ? $fail($bad) : $warn($bad));
$devOnly = fn(bool $cond, string $good, string $bad) => $must($cond, $good, $bad, $prod);   // bloquant seulement en production

echo "Environnement : {$cfg['env']}" . PHP_EOL;

// --- PHP ---
$must(PHP_VERSION_ID >= 80100, 'PHP ' . PHP_VERSION, 'PHP 8.1 minimum requis (' . PHP_VERSION . ')');
foreach (['pdo_mysql', 'mbstring', 'fileinfo', 'dom', 'json', 'libxml'] as $ext) $must(extension_loaded($ext), "extension $ext", "extension PHP manquante : $ext");
foreach (['gd' => 'images dans les PDF (non utilisé)', 'zip' => 'inutile : l\'export Excel est autonome', 'zlib' => 'sauvegardes non compressées sans zlib', 'phar' => 'archive des justificatifs impossible sans phar'] as $ext => $why) {
    if (!extension_loaded($ext) && in_array($ext, ['zlib', 'phar'], true)) $warn("extension $ext absente : $why");
}

// --- Configuration ---
$devOnly(!$cfg['debug'], 'APP_DEBUG désactivé', 'APP_DEBUG=true : les traces d\'erreur seraient visibles (mettre APP_DEBUG=false)');
$devOnly($prod, 'APP_ENV=production', "APP_ENV={$cfg['env']} (mettre « production »)");
$devOnly($cfg['force_https'], 'APP_FORCE_HTTPS actif (redirection HTTPS + HSTS)', 'APP_FORCE_HTTPS non activé : le site doit être servi uniquement en HTTPS');
if ($cfg['trusted_proxies'] === []) $warn('TRUSTED_PROXIES vide : si l\'hébergeur place un reverse proxy devant PHP, tous les visiteurs auront la même IP (blocage anti force brute collectif). Renseignez l\'IP du proxy.');
else $ok('TRUSTED_PROXIES : ' . implode(', ', $cfg['trusted_proxies']));
$must($cfg['session']['idle_minutes'] <= 60 && $cfg['session']['absolute_minutes'] <= 720, "sessions : inactivité {$cfg['session']['idle_minutes']} min, durée max {$cfg['session']['absolute_minutes']} min", 'durées de session trop longues (≤ 60 min d\'inactivité, ≤ 12 h au total)', false);
$db = $cfg['db'];
$devOnly($db['password'] !== '' && !in_array($db['password'], ['change_me', 'secret', 'root', 'password'], true), 'mot de passe MySQL défini et non trivial', 'mot de passe MySQL vide ou par défaut');
$devOnly($db['username'] !== 'root', 'la base n\'est pas utilisée avec le compte root', 'DB_USERNAME=root : utiliser un compte dédié aux droits limités');

// --- Dossiers ---
$public = realpath($root . '/public');
foreach (['cache' => $cfg['paths']['cache'], 'receipts' => $cfg['paths']['receipts']] as $name => $dir) {
    if (!is_dir($dir)) { @mkdir($dir, 0750, true); }
    $must(is_dir($dir) && is_writable($dir), "dossier $name inscriptible ($dir)", "dossier $name absent ou non inscriptible : $dir");
}
$rec = realpath($cfg['paths']['receipts']) ?: $cfg['paths']['receipts'];
$must($public === false || !str_starts_with($rec . DIRECTORY_SEPARATOR, $public . DIRECTORY_SEPARATOR), 'justificatifs hors de public/', 'RECEIPTS_DIR est dans public/ : les justificatifs seraient téléchargeables');
if (str_starts_with($rec . DIRECTORY_SEPARATOR, realpath($root) . DIRECTORY_SEPARATOR)) {
    $prod ? $warn("justificatifs dans le dossier de l'application ($rec) : un redéploiement peut les effacer. Utiliser RECEIPTS_DIR vers un volume persistant et vérifier qu'il l'est.")
          : $ok('justificatifs dans storage/ (local)');
} else {
    $ok("justificatifs hors du dossier de déploiement ($rec)");
}
foreach (['.env', 'composer.json'] as $sensitive) {
    $url = rtrim((string)getenv('APP_URL'), '/');
    if ($url !== '' && ($h = @get_headers("$url/$sensitive")) && str_contains($h[0], '200')) $fail("/$sensitive accessible publiquement !");
}

// --- Base de données ---
try {
    $pdo = App\Database\Connection::make($db);
    $ok("connexion MySQL ({$db['host']}/{$db['database']})");
} catch (Throwable $e) {
    $fail('connexion MySQL impossible : ' . $e->getMessage());
    echo PHP_EOL . "$fails échec(s) bloquant(s)." . PHP_EOL;
    exit(1);
}
$files = array_map(fn($f) => basename($f, '.sql'), glob($root . '/database/migrations/*.sql') ?: []);
$applied = [];
try { $applied = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable) {}
$pending = array_diff($files, $applied);
$must($pending === [], count($files) . ' migrations appliquées', 'migrations en attente : ' . implode(', ', $pending) . ' (php bin/migrate.php)');

// --- Données de production ---
if (!$pending) {
    $admins = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn();
    $must($admins >= 1, "$admins administrateur(s) actif(s)", 'aucun administrateur actif (ADMIN_PASSWORD=… php bin/create-admin.php email Prénom Nom)');
    $dev = $pdo->query("SELECT email FROM users WHERE email LIKE '%@example.test' OR email LIKE '%@syndic.test' OR email LIKE 'admin@localhost%'")->fetchAll(PDO::FETCH_COLUMN);
    $devOnly($dev === [], 'aucun compte de développement', 'comptes de développement présents (mots de passe connus) : ' . implode(', ', $dev) . ' — les désactiver ou les supprimer');
    $demo = (int)$pdo->query("SELECT COUNT(*) FROM apartments WHERE owner_name LIKE 'Propriétaire Démo%'")->fetchColumn();
    $devOnly($demo === 0, 'aucun appartement de démonstration', "$demo appartement(s) de démonstration à remplacer par les vrais appartements");
    $apts = (int)$pdo->query('SELECT COUNT(*) FROM apartments WHERE is_active=1')->fetchColumn();
    $apts === 5 ? $ok('5 appartements actifs') : $warn("$apts appartement(s) actif(s) (5 attendus pour cet immeuble)");
    $set = $pdo->query("SELECT setting_key, setting_value FROM settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $must(isset($set['monthly_contribution']) && (float)$set['monthly_contribution'] > 0, 'cotisation mensuelle : ' . ($set['monthly_contribution'] ?? '?') . ' DH', 'paramètre monthly_contribution absent (php bin/seed.php)');
    $must((int)$pdo->query('SELECT COUNT(*) FROM expense_categories WHERE is_active=1')->fetchColumn() > 0, 'catégories de dépenses présentes', 'aucune catégorie de dépenses (php bin/seed.php)');
    $opening = $pdo->query("SELECT COUNT(*) FROM transactions WHERE source_type='opening_balance'")->fetchColumn();
    $opening ? $ok('solde initial de la caisse enregistré') : $warn('aucun solde initial enregistré (Caisse → Solde initial) : la caisse démarre à 0');

    // --- Cohérence financière ---
    $issues = (new App\Services\ReconciliationService(new App\Repositories\ReconciliationRepository($pdo)))->run();
    $must($issues === [], 'rapprochement financier : aucune incohérence', count($issues) . ' incohérence(s) financière(s) (php bin/reconcile.php)');
}

echo PHP_EOL . ($fails ? "$fails échec(s) bloquant(s), $warns avertissement(s)." : "Prêt : aucun point bloquant, $warns avertissement(s).") . PHP_EOL;
exit($fails ? 1 : 0);
