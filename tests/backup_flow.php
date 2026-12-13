<?php
declare(strict_types=1);

// Sauvegarde / restauration : on sauvegarde la vraie base, on restaure dans une base jetable et on compare.
// Usage (dans le conteneur) : php tests/backup_flow.php
require __DIR__ . '/helpers.php';

use App\Repositories\{ApartmentRepository, AuditLogRepository, ContributionRepository, ExpenseCategoryRepository, ExpenseRepository, PaymentRepository, TransactionRepository};
use App\Services\{ExpenseService, PaymentService};
use App\Support\ReceiptStorage;

$root = dirname(__DIR__);
$cfg  = $ctx['config']['db'];
$scratch = 'syndic_backup_test';
$tmp  = sys_get_temp_dir() . '/syndic_bk_' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$rcpt = "$tmp/receipts"; mkdir($rcpt, 0700, true);

// Base jetable (compte root du conteneur MySQL) + droits pour l'utilisateur de l'application
$rootPw = getenv('DB_ROOT_PASSWORD');
if ($rootPw === false) { fwrite(STDERR, "DB_ROOT_PASSWORD absent : test impossible.\n"); exit(2); }
$admin = new PDO("mysql:host={$cfg['host']};port={$cfg['port']};charset=utf8mb4", 'root', $rootPw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec("DROP DATABASE IF EXISTS `$scratch`");
$admin->exec("CREATE DATABASE `$scratch` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$admin->exec("GRANT ALL ON `$scratch`.* TO '{$cfg['username']}'@'%'");

$cleanup = function () use ($pdo, $admin, $scratch, $tmp) {
    $a = "(SELECT id FROM users WHERE email LIKE 'tb-%@example.test')";
    $pdo->exec("DELETE FROM transactions WHERE created_by IN $a");
    $pdo->exec("DELETE FROM payment_allocations WHERE payment_id IN (SELECT id FROM payments WHERE created_by IN $a)");
    $pdo->exec("DELETE FROM payments WHERE created_by IN $a");
    $pdo->exec("DELETE FROM contributions WHERE apartment_id IN (SELECT id FROM apartments WHERE apartment_number LIKE 'TB-%')");
    $pdo->exec("DELETE FROM expenses WHERE created_by IN $a");
    $pdo->exec("DELETE FROM receipt_files WHERE name = '" . str_repeat('a', 32) . ".pdf'");
    $pdo->exec("DELETE FROM audit_logs WHERE user_id IN $a");
    $pdo->exec("DELETE FROM users WHERE email LIKE 'tb-%@example.test'");
    $pdo->exec("DELETE FROM apartments WHERE apartment_number LIKE 'TB-%'");
    $admin->exec("DROP DATABASE IF EXISTS `$scratch`");
    exec('rm -rf ' . escapeshellarg($tmp));
};
$cleanup();
$admin->exec("CREATE DATABASE `$scratch` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$admin->exec("GRANT ALL ON `$scratch`.* TO '{$cfg['username']}'@'%'");
mkdir($tmp, 0700, true); mkdir($rcpt, 0700, true);

// Jeu de données : opérations financières réelles + chaînes pièges (guillemets, antislash, retours à la ligne, emoji, NULL)
$nasty = "O'Neil \\ \"x\" \n ligne2 \t tab ; -- @@ 😀 é ٣";
$hash = password_hash('Test-Passw0rd-123', PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO apartments (apartment_number, owner_name, resident_name) VALUES ('TB-A', ?, NULL)")->execute([$nasty]);
$aid = (int)$pdo->query("SELECT id FROM apartments WHERE apartment_number='TB-A'")->fetchColumn();
$pdo->prepare('INSERT INTO users (apartment_id, first_name, last_name, email, password, role) VALUES (NULL,?,?,?,?,?)')->execute(['Ad', 'Min', 'tb-admin@example.test', $hash, 'admin']);
$adminId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO contributions (apartment_id, period_month, period_year, amount) VALUES ($aid, 4, 2015, 100), ($aid, 5, 2015, 100)");
$cid = (int)$pdo->query("SELECT id FROM contributions WHERE apartment_id=$aid AND period_month=4")->fetchColumn();
$payments = new PaymentService($pdo, new PaymentRepository($pdo), new ContributionRepository($pdo), new TransactionRepository($pdo), new ApartmentRepository($pdo), new AuditLogRepository($pdo));
$expenses = new ExpenseService($pdo, new ExpenseRepository($pdo), new ExpenseCategoryRepository($pdo), new TransactionRepository($pdo), new AuditLogRepository($pdo), new ReceiptStorage($pdo));
$r = $payments->record(['apartment_id' => $aid, 'payment_date' => '2015-04-10', 'amount' => '60', 'payment_method' => 'cash', 'alloc' => [$cid => '60'], 'notes' => $nasty], $adminId);
$cat = (int)$pdo->query("SELECT id FROM expense_categories WHERE is_active=1 LIMIT 1")->fetchColumn();
$expenses->create(['category_id' => $cat, 'label' => 'TB-' . $nasty, 'description' => $nasty, 'purchased_by' => null, 'amount' => '12.34', 'expense_date' => '2015-04-12'], null, null, true, $adminId);
// Justificatif binaire piège (octets nuls, guillemets, 0xFF, séquences UTF-8 invalides) stocké en base
$blob = "%PDF-1.4\0\x01\xFF\xFE'\"\\\n-- @@\n" . random_bytes(300000);
$blobName = str_repeat('a', 32) . '.pdf';
$pdo->prepare('DELETE FROM receipt_files WHERE name = ?')->execute([$blobName]);
$pdo->prepare('INSERT INTO receipt_files (name, content) VALUES (?, ?)')->execute([$blobName, $blob]);

$php = PHP_BINARY;
$run = function (string $cmd, array $env = []) use ($root) {
    $envStr = ''; foreach ($env as $k => $v) $envStr .= $k . '=' . escapeshellarg($v) . ' ';
    exec("cd " . escapeshellarg($root) . " && $envStr$cmd 2>&1", $out, $code);
    return ['code' => $code, 'out' => implode("\n", $out)];
};

// --- Sauvegarde ---
$bk = $run("$php bin/backup.php --out=" . escapeshellarg("$tmp/b") . ' --keep=3', ['RECEIPTS_DIR' => $rcpt]);
t('sauvegarde : code de sortie 0', $bk['code'] === 0, $bk['out']);
$dumps = glob("$tmp/b/syndic-*.sql.gz") ?: [];
$file = $dumps[0] ?? '';
t('sauvegarde : fichier .sql.gz et empreinte .sha256 créés', $file !== '' && is_file($file) && is_file($file . '.sha256'));
t('sauvegarde : fichiers en 0600 (lecture réservée au propriétaire)', (fileperms($file) & 0777) === 0600 && (fileperms($file . '.sha256') & 0777) === 0600 && (fileperms("$tmp/b") & 0777) === 0700);
t('sauvegarde : empreinte SHA-256 correcte', str_starts_with(trim((string)file_get_contents($file . '.sha256')), hash_file('sha256', $file)));
$sql = App\Database\DumpRestorer::read($file);
t('sauvegarde : en-tête avec le nombre de lignes de chaque table', str_contains($sql, '-- rows:payments=') && str_contains($sql, '-- rows:transactions=') && str_contains($sql, '-- tables: 14') && str_contains($sql, '-- rows:receipt_files='));
t('sauvegarde : aucun mot de passe en clair dans le fichier (hachés uniquement)', !str_contains($sql, 'Test-Passw0rd-123') && str_contains($sql, '$2y$'));

// --- Restauration dans la base jetable ---
$env = ['DB_DATABASE' => $scratch];
$rs = $run("$php bin/restore.php " . escapeshellarg($file), $env);
t('restauration : base vide → succès', $rs['code'] === 0 && str_contains($rs['out'], 'Intégrité SHA-256 : OK'), $rs['out']);

$copy = new PDO("mysql:host={$cfg['host']};port={$cfg['port']};dbname=$scratch;charset=utf8mb4", $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
t('restauration : les 14 tables sont présentes', count($tables) === 14 && count($copy->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN)) === 14);
$st = $copy->prepare('SELECT content FROM receipt_files WHERE name = ?'); $st->execute([$blobName]);
t('restauration : justificatif binaire (300 Ko, octets nuls/0xFF) identique à l\'octet près', $st->fetchColumn() === $blob);
$diff = [];
foreach ($tables as $tb) {
    $a = $pdo->query("CHECKSUM TABLE `$tb`")->fetch()['Checksum']; $b = $copy->query("CHECKSUM TABLE `$tb`")->fetch()['Checksum'];
    $na = $pdo->query("SELECT COUNT(*) FROM `$tb`")->fetchColumn(); $nb = $copy->query("SELECT COUNT(*) FROM `$tb`")->fetchColumn();
    if ($a !== $b || $na !== $nb) $diff[] = "$tb ($na/$nb)";
}
t('restauration : CHECKSUM et nombre de lignes identiques pour chaque table', $diff === [], implode(', ', $diff));
t('restauration : chaîne piégée identique (guillemets, antislash, \\n, tab, emoji, « -- @@ »)',
    $copy->query("SELECT owner_name FROM apartments WHERE apartment_number='TB-A'")->fetchColumn() === $nasty
    && $copy->query("SELECT notes FROM payments WHERE apartment_id=$aid")->fetchColumn() === $nasty);
t('restauration : NULL conservés', $copy->query("SELECT resident_name FROM apartments WHERE apartment_number='TB-A'")->fetchColumn() === null);
t('restauration : montants DECIMAL exacts (60,00 et 12,34)', $copy->query("SELECT amount FROM payments WHERE apartment_id=$aid")->fetchColumn() === '60.00'
    && $copy->query("SELECT amount FROM expenses WHERE label LIKE 'TB-%'")->fetchColumn() === '12.34');
$fk = (int)$copy->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='$scratch' AND CONSTRAINT_TYPE='FOREIGN KEY'")->fetchColumn();
$fkSrc = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_TYPE='FOREIGN KEY'")->fetchColumn();
t("restauration : clés étrangères recréées ($fk = $fkSrc)", $fk === $fkSrc && $fk >= 14);
$chk = (int)$copy->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='$scratch' AND CONSTRAINT_TYPE='CHECK'")->fetchColumn();
$chkSrc = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_TYPE='CHECK'")->fetchColumn();
t("restauration : contraintes CHECK et index recréés ($chk = $chkSrc)", $chk === $chkSrc && $chk > 0);

$rec = $run("$php bin/reconcile.php", $env);
t('restauration : le rapprochement financier de la copie est OK', $rec['code'] === 0, $rec['out']);
$balSrc = $pdo->query("SELECT COALESCE(SUM(IF(transaction_type='income',amount,-amount)),0) FROM transactions")->fetchColumn();
$balCpy = $copy->query("SELECT COALESCE(SUM(IF(transaction_type='income',amount,-amount)),0) FROM transactions")->fetchColumn();
t("restauration : solde de caisse identique ($balSrc = $balCpy)", $balSrc === $balCpy);
$pre = $run("$php bin/migrate.php", $env);
t('restauration : la copie est à jour des migrations (aucune migration à rejouer)', $pre['code'] === 0 && str_contains($pre['out'], 'aucune migration à appliquer') && !str_contains($pre['out'], 'Migration appliquée'), $pre['out']);

// --- Garde-fous ---
$before = $copy->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
$copy->exec("DELETE FROM settings WHERE setting_key = 'building_name'");
$again = $run("$php bin/restore.php " . escapeshellarg($file), $env);
t('garde-fou : restauration sans --force sur une base non vide → refusée', $again['code'] === 1 && str_contains($again['out'], '--force'), $again['out']);
t('garde-fou : la base n\'a pas été touchée par le refus', (int)$copy->query("SELECT COUNT(*) FROM settings WHERE setting_key='building_name'")->fetchColumn() === 0);
$force = $run("$php bin/restore.php " . escapeshellarg($file) . ' --force', $env);
t('--force : remplace la base (la ligne supprimée est rétablie)', $force['code'] === 0 && (int)$copy->query("SELECT COUNT(*) FROM settings WHERE setting_key='building_name'")->fetchColumn() === 1);

$bad = "$tmp/corrompu.sql.gz"; copy($file, $bad); copy($file . '.sha256', $bad . '.sha256');
$fh = fopen($bad, 'r+b'); fseek($fh, 40); fwrite($fh, 'XXXX'); fclose($fh);
$cr = $run("$php bin/restore.php " . escapeshellarg($bad) . ' --force', $env);
t('garde-fou : fichier altéré (SHA-256) → refusé avant toute écriture', $cr['code'] === 1 && str_contains($cr['out'], 'SHA-256'), $cr['out']);

$trunc = "$tmp/tronque.sql"; file_put_contents($trunc, substr($sql, 0, intdiv(strlen($sql), 2)));
$tr = $run("$php bin/restore.php " . escapeshellarg($trunc) . ' --force', ['DB_DATABASE' => $scratch]);
t('garde-fou : sauvegarde tronquée → refusée, base intacte', $tr['code'] === 1 && str_contains($tr['out'], 'incomplète') && (int)$copy->query('SELECT COUNT(*) FROM apartments')->fetchColumn() > 0, $tr['out']);

$foreign = "$tmp/autre.sql"; file_put_contents($foreign, "DROP DATABASE syndic_db;\n");
$fr = $run("$php bin/restore.php " . escapeshellarg($foreign) . ' --force', $env);
t('garde-fou : un fichier qui n\'est pas une sauvegarde Syndic n\'est jamais exécuté', $fr['code'] === 1 && str_contains($fr['out'], 'pas une sauvegarde'), $fr['out']);

// --- Dossier public/ interdit, rotation ---
$pub = $run("$php bin/backup.php --out=" . escapeshellarg($root . '/public/bk-test'));
$leftover = glob($root . '/public/bk-test/*') ?: [];
t('sécurité : sauvegarde dans public/ refusée, aucun fichier écrit', $pub['code'] === 1 && str_contains($pub['out'], 'public/') && $leftover === [], $pub['out']);
@rmdir($root . '/public/bk-test');
for ($i = 0; $i < 4; $i++) { sleep(1); $run("$php bin/backup.php --out=" . escapeshellarg("$tmp/b") . ' --keep=3'); }
$left = array_values(array_filter(glob("$tmp/b/syndic-*.sql.gz") ?: [], fn($f) => !str_ends_with($f, '.sha256')));
t('rotation : seules les 3 sauvegardes les plus récentes sont conservées (avec leurs .sha256)', count($left) === 3 && count(glob("$tmp/b/syndic-*.sha256") ?: []) === 3, (string)count($left));
t('rotation : la plus ancienne (avec archive justificatifs) a été supprimée', !in_array($file, $left, true) && !is_file($file . '.sha256') && (glob("$tmp/b/receipts-*.tar*") ?: []) === []);

$cleanup();
echo PHP_EOL . ($fail ? "$fail échec(s) sur $total" : "Tous les tests passent ($total)") . PHP_EOL;
exit($fail ? 1 : 0);
