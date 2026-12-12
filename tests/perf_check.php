<?php
declare(strict_types=1);

// Performance : 5 ans d'historique (2008-2012) pour 5 appartements, 540 écritures (≈ 4 fois le volume d'un an réel de 5 appartements,
// qui est d'environ 60 paiements + dépenses par an), mesure des pages les plus lourdes.
// Usage (dans le conteneur) : php tests/perf_check.php
require __DIR__ . '/helpers.php';

$pw = 'Test-Passw0rd-123';
$cleanup = function () use ($pdo) {
    $a = "(SELECT id FROM users WHERE email LIKE 'tp-%@example.test')";
    $pdo->exec("DELETE FROM transactions WHERE created_by IN $a");
    $pdo->exec("DELETE FROM payment_allocations WHERE payment_id IN (SELECT id FROM payments WHERE created_by IN $a)");
    $pdo->exec("DELETE FROM payments WHERE created_by IN $a");
    $pdo->exec("DELETE FROM contributions WHERE apartment_id IN (SELECT id FROM apartments WHERE apartment_number LIKE 'TP-%')");
    $pdo->exec("DELETE FROM expenses WHERE created_by IN $a");
    $pdo->exec("DELETE FROM audit_logs WHERE user_id IN $a");
    $pdo->exec("DELETE FROM users WHERE email LIKE 'tp-%@example.test'");
    $pdo->exec("DELETE FROM apartments WHERE apartment_number LIKE 'TP-%'");
    $pdo->exec('DELETE FROM login_attempts');
};
$cleanup();
if ((int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE transaction_date BETWEEN '2008-01-01' AND '2012-12-31'")->fetchColumn() > 0) { fwrite(STDERR, "2008-2012 non vide.\n"); exit(2); }

$hash = password_hash($pw, PASSWORD_DEFAULT);
for ($i = 1; $i <= 5; $i++) $pdo->exec("INSERT INTO apartments (apartment_number, owner_name) VALUES ('TP-$i', 'Propriétaire $i')");
$apts = $pdo->query("SELECT id FROM apartments WHERE apartment_number LIKE 'TP-%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$pdo->prepare('INSERT INTO users (apartment_id, first_name, last_name, email, password, role) VALUES (NULL,?,?,?,?,?)')->execute(['Ad', 'Min', 'tp-admin@example.test', $hash, 'admin']);
$uid = (int)$pdo->lastInsertId();
$cat = (int)$pdo->query('SELECT id FROM expense_categories ORDER BY id LIMIT 1')->fetchColumn();

$t0 = microtime(true);
$pdo->beginTransaction();
$insC = $pdo->prepare("INSERT INTO contributions (apartment_id, period_month, period_year, amount, status) VALUES (?,?,?,100,'paid')");
$insP = $pdo->prepare("INSERT INTO payments (payment_reference, payment_date, amount, apartment_id, payment_method, status, created_by) VALUES (?,?,100,?,'cash','valid',?)");
$insA = $pdo->prepare('INSERT INTO payment_allocations (payment_id, contribution_id, allocated_amount) VALUES (?,?,100)');
$insT = $pdo->prepare('INSERT INTO transactions (transaction_type, source_type, source_id, label, amount, transaction_date, created_by) VALUES (?,?,?,?,?,?,?)');
$insE = $pdo->prepare("INSERT INTO expenses (category_id, label, amount, expense_date, status, created_by, paid_at) VALUES (?,?,?,?,'paid',?,?)");   // paid_at = date de l'écriture de caisse (le rapprochement les compare)
$n = 0;
foreach ([2008, 2009, 2010, 2011, 2012] as $y) for ($m = 1; $m <= 12; $m++) {
    $d = sprintf('%d-%02d-05', $y, $m);
    foreach ($apts as $a) {
        $insC->execute([$a, $m, $y]); $cid = (int)$pdo->lastInsertId();
        $insP->execute(['TPERF-' . (++$n), $d, $a, $uid]); $pid = (int)$pdo->lastInsertId();
        $insA->execute([$pid, $cid]);
        $insT->execute(['income', 'payment', $pid, 'Paiement TPERF', '100.00', $d, $uid]);
    }
    for ($e = 1; $e <= 4; $e++) {
        $insE->execute([$cat, "TP-dépense $y-$m-$e", '45.50', sprintf('%d-%02d-%02d', $y, $m, 8 + $e), $uid, sprintf('%d-%02d-%02d 10:00:00', $y, $m, 8 + $e)]); $eid = (int)$pdo->lastInsertId();
        $insT->execute(['expense', 'expense', $eid, "Dépense — TP-dépense $y-$m-$e", '45.50', sprintf('%d-%02d-%02d', $y, $m, 8 + $e), $uid]);
    }
}
$pdo->commit();
$rows = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE created_by=$uid")->fetchColumn();
printf("Jeu de données : %d écritures, %d paiements, %d cotisations (insérés en %.1f s)\n", $rows, $n, $n, microtime(true) - $t0);

$admin = new Client(); $admin->login('tp-admin@example.test', $pw);
$time = function (string $label, callable $f, float $limit) use (&$time) {
    $f();                                                    // chauffe (cache Twig, plan MySQL)
    $best = INF; for ($i = 0; $i < 3; $i++) { $s = microtime(true); $r = $f(); $best = min($best, microtime(true) - $s); }
    t(sprintf('%s : %.0f ms (limite %.0f ms)', $label, $best * 1000, $limit * 1000), $best < $limit);
    return $r;
};
$time('tableau de bord (page)', fn() => $admin->get('/?year=2012&month=12'), 1.0);
$d = $time('tableau de bord (JSON, 4 graphiques)', fn() => $admin->get('/dashboard/data?year=2012&month=12'), 1.0);
t('tableau de bord : 12 mois de recettes de 500 DH', abs(array_sum(json_decode($d['body'], true)['charts']['flows']['income']) - 6000) < 0.01);
$time('journal de caisse (page)', fn() => $admin->get('/cash'), 1.0);
$time('journal de caisse (export CSV, tout l\'historique)', fn() => $admin->get('/cash/export'), 1.5);
$time('rapport annuel HTML', fn() => $admin->get('/reports/annual?year=2012'), 1.0);
$time('rapport mensuel HTML', fn() => $admin->get('/reports/monthly?year=2012&month=6'), 1.0);
$time('rapport annuel PDF', fn() => $admin->get('/reports/annual?year=2012&format=pdf'), 3.0);
$time('rapport annuel Excel', fn() => $admin->get('/reports/annual?year=2012&format=xlsx'), 1.5);
$time('liste des paiements', fn() => $admin->get('/payments'), 1.0);
$time('liste des dépenses', fn() => $admin->get('/expenses'), 1.0);
$time('cotisations (vue mensuelle)', fn() => $admin->get('/contributions?year=2012&month=6'), 1.0);
$time('rapprochement financier (page)', fn() => $admin->get('/cash/reconciliation'), 2.0);

$s = microtime(true);
$issues = (new App\Services\ReconciliationService(new App\Repositories\ReconciliationRepository($pdo)))->run();
t(sprintf('rapprochement sur %d écritures : %.0f ms, aucune anomalie', $rows, (microtime(true) - $s) * 1000), $issues === [] && (microtime(true) - $s) < 2.0,
    json_encode(array_slice($issues, 0, 3), JSON_UNESCAPED_UNICODE));

// Plans d'exécution : aucune requête principale ne doit balayer une table entière sans index utile
$bad = [];
foreach ([
    'cotisations d\'un appartement' => "SELECT * FROM contributions WHERE apartment_id = {$apts[0]} AND period_year = 2012",
    'paiements par appartement/date' => "SELECT * FROM payments WHERE apartment_id = {$apts[0]} AND payment_date BETWEEN '2012-01-01' AND '2012-12-31'",
    'affectations par cotisation' => 'SELECT * FROM payment_allocations WHERE contribution_id = 1',
    'dépenses par date' => "SELECT * FROM expenses WHERE expense_date BETWEEN '2012-01-01' AND '2012-12-31'",
    'écritures par date' => "SELECT * FROM transactions WHERE transaction_date BETWEEN '2012-01-01' AND '2012-12-31'",
    'écriture par source' => "SELECT * FROM transactions WHERE source_type = 'payment' AND source_id = 1",
    'tentatives de connexion' => "SELECT COUNT(*) FROM login_attempts WHERE email = 'x@y.z' AND attempted_at > NOW() - INTERVAL 15 MINUTE",
] as $label => $sql) {
    $plan = $pdo->query('EXPLAIN ' . $sql)->fetchAll();
    foreach ($plan as $p) if (($p['type'] ?? '') === 'ALL' && (int)($p['rows'] ?? 0) > 200) $bad[] = "$label ({$p['table']}: {$p['rows']} lignes)";
}
t('plans d\'exécution : pas de balayage complet de grande table sur les requêtes courantes', $bad === [], implode('; ', $bad));

$cleanup();
echo PHP_EOL . ($fail ? "$fail échec(s) sur $total" : "Tous les tests passent ($total)") . PHP_EOL;
exit($fail ? 1 : 0);
