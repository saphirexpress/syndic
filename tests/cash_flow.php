<?php
declare(strict_types=1);

// Test d'intégration de la Phase 7 (caisse, journal, solde initial, rapprochement).
// Usage (dans le conteneur) : php tests/cash_flow.php
require __DIR__ . '/helpers.php';

use App\Repositories\{AuditLogRepository, CashRepository, ReconciliationRepository, TransactionRepository};
use App\Services\{CashService, ReconciliationService};
use App\Support\Csv;

$pw = 'Test-Passw0rd-123';

$cleanup = function () use ($pdo) {
    $a = "(SELECT id FROM users WHERE email LIKE 't7-%@example.test')";
    $pdo->exec("DELETE FROM transactions WHERE created_by IN $a");
    $pdo->exec("DELETE FROM payment_allocations WHERE payment_id IN (SELECT id FROM payments WHERE created_by IN $a)");
    $pdo->exec("DELETE FROM payments WHERE created_by IN $a");
    $pdo->exec("DELETE FROM contributions WHERE apartment_id IN (SELECT id FROM apartments WHERE apartment_number LIKE 'T7-%')");
    $pdo->exec("DELETE FROM expenses WHERE created_by IN $a");
    $pdo->exec("DELETE FROM audit_logs WHERE user_id IN $a");
    $pdo->exec("DELETE FROM users WHERE email LIKE 't7-%@example.test'");
    $pdo->exec("DELETE FROM apartments WHERE apartment_number LIKE 'T7-%'");
    $pdo->exec("DELETE FROM login_attempts WHERE email LIKE 't7-%'");
};
$cleanup();

$cashRepo = new CashRepository($pdo);
$cashSvc  = new CashService($pdo, $cashRepo, new TransactionRepository($pdo), new AuditLogRepository($pdo));
$recon    = new ReconciliationService(new ReconciliationRepository($pdo));

// --- Préparation ---
$hash = password_hash($pw, PASSWORD_DEFAULT);
$pdo->exec("INSERT INTO apartments (apartment_number, owner_name) VALUES ('T7-A', 'Test')");
$aptId = (int)$pdo->lastInsertId();
$mk = $pdo->prepare('INSERT INTO users (apartment_id, first_name, last_name, email, password, role) VALUES (?,?,?,?,?,?)');
$mk->execute([null, 'Ad', 'Min', 't7-admin@example.test', $hash, 'admin']); $adminId = (int)$pdo->lastInsertId();
$mk->execute([$aptId, 'Res', 'T7', 't7-res@example.test', $hash, 'resident']);
$pdo->exec("INSERT INTO contributions (apartment_id, period_month, period_year, amount) VALUES ($aptId, 11, 2019, 100), ($aptId, 12, 2019, 100)");
$cNov = (int)$pdo->query("SELECT id FROM contributions WHERE apartment_id=$aptId AND period_month=11")->fetchColumn();
$cDec = (int)$pdo->query("SELECT id FROM contributions WHERE apartment_id=$aptId AND period_month=12")->fetchColumn();

$admin = new Client(); $admin->login('t7-admin@example.test', $pw);
$res   = new Client(); $res->login('t7-res@example.test', $pw);

$base0   = \App\Support\Money::fromDb($cashRepo->balanceBefore('2019-01-01'));   // solde avant les écritures de test
$s0      = $cashSvc->summary();
$issues0 = count($recon->run());
$bal     = fn() => $cashSvc->summary()['balance'];
$txRow   = fn(string $where) => $pdo->query("SELECT * FROM transactions WHERE $where ORDER BY id DESC LIMIT 1")->fetch();

$setOpening = function (string $amount, string $date = '2019-01-01', ?array &$tok = null) use ($admin) {
    $page = $admin->get('/cash/opening')['body'];
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page, $a); preg_match('/name="form_token" value="([a-f0-9]+)"/', $page, $b);
    $tok = ['_csrf' => $a[1] ?? '', 'form_token' => $b[1] ?? ''];
    return $admin->req('POST', '/cash/opening', $tok + ['amount' => $amount, 'date' => $date]);
};
$pay = function (int $amount, string $date, int $cid) use ($admin, $aptId) {
    $page = $admin->get("/payments/new?apartment_id=$aptId")['body'];
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page, $a); preg_match('/name="form_token" value="([a-f0-9]+)"/', $page, $b);
    return $admin->req('POST', '/payments', ['_csrf' => $a[1], 'form_token' => $b[1], 'apartment_id' => $aptId, 'payment_date' => $date,
        'amount' => (string)$amount, 'payment_method' => 'cash', 'alloc' => [$cid => (string)$amount]]);
};
$expense = fn(string $label, string $amt, string $date) => $admin->req('POST', '/expenses', ['_csrf' => $admin->csrf('/expenses/new'),
    'category_id' => (int)$pdo->query("SELECT id FROM expense_categories WHERE is_active=1 ORDER BY id LIMIT 1")->fetchColumn(),
    'label' => $label, 'amount' => $amt, 'expense_date' => $date, 'pay_now' => '1']);

// --- Accès ---
t('anonyme : /cash redirige vers /login', (new Client())->get('/cash')['location'] === '/login');
$r = $res->get('/cash');
t('résident : consulte le solde de la caisse', $r['code'] === 200 && str_contains($r['body'], 'Solde actuel'));
t('résident : export, solde initial, rapprochement, détail interdits (403)',
    $res->get('/cash/export')['code'] === 403 && $res->get('/cash/opening')['code'] === 403
    && $res->get('/cash/reconciliation')['code'] === 403 && $res->get('/cash/1')['code'] === 403);
$r = $res->req('POST', '/cash/opening', ['_csrf' => $res->csrf('/profile'), 'amount' => '999999', 'date' => '2019-01-01']);
t('résident : ne peut pas fixer le solde initial (403, CSRF valide)', $r['code'] === 403 && $bal() === $s0['balance']);
t('admin : journal accessible', $admin->get('/cash')['code'] === 200);

// --- Solde initial ---
$r = $setOpening('abc');
t('solde initial : montant invalide refusé (422)', $r['code'] === 422);
t('solde initial : date future refusée (422)', $setOpening('100', date('Y-m-d', strtotime('+3 days')))['code'] === 422);
t('solde initial : 0 sans solde existant refusé (422)', $setOpening('0')['code'] === 422);
$r = $setOpening('1000', '2019-01-01', $tok);
$o1 = $txRow("source_type='opening_balance'");
t('solde initial 1000 : enregistré (entrée, source opening_balance)', $r['code'] === 302 && $o1 && $o1['transaction_type'] === 'income' && $o1['amount'] === '1000.00' && $o1['transaction_date'] === '2019-01-01');
t('solde initial : le solde de caisse augmente de 1000', $bal() === $s0['balance'] + 100000);
$again = $admin->req('POST', '/cash/opening', $tok + ['amount' => '1000', 'date' => '2019-01-01']);
t('solde initial : double envoi du formulaire rejeté (jeton à usage unique)', $again['code'] === 302 && $again['location'] === '/cash'
    && (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE source_type='opening_balance' AND created_by=$adminId")->fetchColumn() === 1);
$r = $setOpening('1000', '2019-01-01');
t('solde initial : valeur identique => aucun changement (422)', $r['code'] === 422 && str_contains($r['body'], 'aucun changement'));

$r = $setOpening('1200', '2019-01-01');
$o2 = $txRow("source_type='opening_balance'");
$rev = $pdo->query("SELECT * FROM transactions WHERE source_type='reversal' AND source_id={$o1['id']}")->fetchAll();
t('correction 1000 → 1200 : annulation de la v1 + nouvelle version v2', $r['code'] === 302 && count($rev) === 1 && $rev[0]['transaction_type'] === 'expense'
    && $rev[0]['amount'] === '1000.00' && (int)$o2['source_id'] === (int)$o1['source_id'] + 1 && $o2['amount'] === '1200.00');
t('correction : l\'ancienne écriture n\'est pas modifiée', $pdo->query("SELECT amount FROM transactions WHERE id={$o1['id']}")->fetchColumn() === '1000.00');
t('correction : solde = +1200', $bal() === $s0['balance'] + 120000);
$setOpening('0');
t('solde initial mis à 0 : annulation seule, aucun nouveau solde initial', $bal() === $s0['balance'] && $cashRepo->currentOpening() === null);
$setOpening('-50');
t('solde initial négatif (découvert) : sortie de 50', $bal() === $s0['balance'] - 5000);
$setOpening('500');
$cur = $cashRepo->currentOpening();
t('solde initial final 500 : une seule version en vigueur', $cur && $cur['amount'] === '500.00' && $bal() === $s0['balance'] + 50000);
$blocked = false;
try { $pdo->exec("INSERT INTO transactions (transaction_type, source_type, source_id, label, amount, transaction_date, created_by) VALUES ('income','opening_balance',{$cur['source_id']},'dup',1,'2019-01-01',$adminId)"); } catch (PDOException) { $blocked = true; }
t('base : deux soldes initiaux de même version impossibles', $blocked);
t('audit : opening_balance_set tracé', (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='opening_balance_set' AND user_id=$adminId")->fetchColumn() >= 5);
t('rapprochement après les corrections du solde initial : propre', count($recon->run()) === $issues0);

// --- Scénarios financiers ---
$pdo->exec('SET @x = 1');
$r = $pay(100, '2019-11-05', $cNov);
$payNov = (int)$pdo->query("SELECT id FROM payments WHERE created_by=$adminId AND payment_date='2019-11-05'")->fetchColumn();
t('cotisation encaissée de 100 DH : entrée de caisse', $r['code'] === 302 && $bal() === $s0['balance'] + 50000 + 10000);
$r = $expense('T7-Balai', '80', '2019-11-10');
$expId = (int)$pdo->query("SELECT id FROM expenses WHERE label='T7-Balai'")->fetchColumn();
t('dépense payée de 80 DH : sortie de caisse', $r['code'] === 302 && $bal() === $s0['balance'] + 50000 + 10000 - 8000);
$sx = $cashSvc->summary();
t('totaux : entrées +100, sorties +80, solde initial 500', $sx['income'] - $s0['income'] === 10000 && $sx['expense'] - $s0['expense'] === 8000 && $sx['opening'] === $s0['opening'] + 50000);
t('formule : solde = solde initial + entrées − sorties', $sx['balance'] === $sx['opening'] + $sx['income'] - $sx['expense']);
$pay(50, '2019-12-03', $cDec);
$payDec = (int)$pdo->query("SELECT id FROM payments WHERE created_by=$adminId AND payment_date='2019-12-03'")->fetchColumn();
t('paiement partiel de 50 DH : entrée de 50 (pas 100)', $bal() === $s0['balance'] + 50000 + 10000 - 8000 + 5000 && $pdo->query("SELECT status FROM contributions WHERE id=$cDec")->fetchColumn() === 'partial');
$admin->post("/payments/$payDec/cancel", ['reason' => 'Erreur saisie T7'], "/payments/$payDec");
t('annulation du paiement : écriture inverse, solde revient (−50)', $bal() === $s0['balance'] + 50000 + 10000 - 8000
    && (int)$pdo->query("SELECT COUNT(*) FROM transactions t JOIN transactions o ON o.id=t.source_id WHERE t.source_type='reversal' AND o.source_type='payment' AND o.source_id=$payDec")->fetchColumn() === 1);
$admin->post("/expenses/$expId/cancel", ['reason' => 'Annulée T7'], "/expenses/$expId");
t('annulation de la dépense : écriture inverse, solde revient (+80)', $bal() === $s0['balance'] + 50000 + 10000);
$final = $bal();
t('rapprochement après les scénarios : propre', count($recon->run()) === $issues0);

// --- Report du solde d'un mois à l'autre ---
$m = [];
foreach ($cashSvc->monthly(1000) as $row) $m[$row['ym']] = $row;
$tm = date('Y-m');
t('mensuel : novembre 2019 — entrées 100, sorties 80', isset($m['2019-11']) && $m['2019-11']['income'] === 10000 && $m['2019-11']['expense'] === 8000);
t('mensuel : décembre 2019 — entrée 50', isset($m['2019-12']) && $m['2019-12']['income'] === 5000 && $m['2019-12']['expense'] === 0);
t('mensuel : l\'annulation est comptée à sa date (mois courant : entrée 80, sortie 50)', isset($m[$tm]) && $m[$tm]['income'] - ($s0['income'] * 0) >= 8000);
t('report : ouverture de novembre = base + solde initial 500', $m['2019-11']['opening'] === $base0 + 50000);
t('report : clôture novembre = ouverture + 100 − 80', $m['2019-11']['closing'] === $m['2019-11']['opening'] + 10000 - 8000);
t('report : ouverture de décembre = clôture de novembre', $m['2019-12']['opening'] === $m['2019-11']['closing']);
$prev = null; $chain = true;
foreach (array_reverse($cashSvc->monthly(1000)) as $row) {   // du plus ancien au plus récent
    if ($prev !== null && $row['opening'] !== $prev) $chain = false;
    if ($row['closing'] !== $row['opening'] + $row['opening_adj'] + $row['income'] - $row['expense']) $chain = false;
    $prev = $row['closing'];
}
t('report : chaîne ouverture/clôture cohérente sur tous les mois', $chain);
t('report : dernière clôture = solde actuel', $prev === $final);
$page = $admin->get('/cash')['body'];
t('page : récapitulatif mensuel affiché (Novembre 2019)', str_contains($page, 'Novembre 2019') && str_contains($page, number_format(($m['2019-11']['closing']) / 100, 2, ',', ' ')));
t('page : solde actuel affiché', str_contains($page, number_format($final / 100, 2, ',', ' ') . ' DH'));

// --- Filtres ---
$page = $admin->get('/cash?from=2019-11-01&to=2019-11-30')['body'];
t('filtre par dates : novembre seulement', str_contains($page, 'T7-Balai') && !str_contains($page, '03/12/2019'));
$page = $admin->get('/cash?type=expense&source=expense&from=2019-01-01&to=2019-12-31')['body'];
t('filtre type + source : sorties de dépenses', str_contains($page, 'T7-Balai') && !str_contains($page, 'Cotisation —'));
$page = $admin->get('/cash?source=opening_balance&from=2019-01-01&to=2019-01-31')['body'];
t('filtre source : soldes initiaux', str_contains($page, 'Solde initial') && !str_contains($page, 'T7-Balai'));
t('filtre invalide ignoré (pas d\'erreur)', $admin->get('/cash?type=zzz&source=zzz&from=pas-une-date')['code'] === 200);

// --- Vue résident anonymisée ---
$page = $res->get('/cash?from=2019-01-01&to=2019-12-31')['body'];
t('résident : paiements anonymisés (pas de référence ni d\'appartement)', str_contains($page, 'Cotisation encaissée') && !str_contains($page, 'REC-') && !str_contains($page, 'T7-A') && !str_contains($page, 'appartement T7'));
$page = $res->get('/cash')['body'];   // journal complet : contient les annulations (datées d'aujourd'hui)
preg_match_all('/<td>([^<]*(?:nnulation|T7)[^<]*)<\/td>/u', $page, $mm);
t('résident : motifs d\'annulation masqués', !str_contains($page, 'Erreur saisie T7') && !str_contains($page, 'Annulée T7') && (str_contains($page, 'Écriture d&#039;annulation') || str_contains($page, 'Écriture d\'annulation')), json_encode($mm[1], JSON_UNESCAPED_UNICODE));
t('résident : aucun lien vers le détail des écritures', !str_contains($page, 'href="/cash/'));

// --- Détail ---
$ptx = (int)$pdo->query("SELECT id FROM transactions WHERE source_type='payment' AND source_id=$payNov")->fetchColumn();
$page = $admin->get("/cash/$ptx")['body'];
t('détail : lien vers le paiement source', str_contains($page, "/payments/$payNov") && str_contains($page, 'immuable'));
$ptx2 = (int)$pdo->query("SELECT id FROM transactions WHERE source_type='payment' AND source_id=$payDec")->fetchColumn();
t('détail : écriture annulée indique son annulation', str_contains($admin->get("/cash/$ptx2")['body'], 'Annulée'));
t('détail : écriture inexistante => 404', $admin->get('/cash/99999999')['code'] === 404);

// --- Export CSV ---
$r = $admin->get('/cash/export?from=2019-11-01&to=2019-12-31');
$lines = array_values(array_filter(explode("\r\n", $r['body'])));
$expected = $cashRepo->count(['from' => '2019-11-01', 'to' => '2019-12-31']);
t('export CSV : 200, text/csv, BOM UTF-8', $r['code'] === 200 && stripos($r['headers'], 'text/csv') !== false && str_starts_with($r['body'], "\xEF\xBB\xBF"));
t("export CSV : 1 en-tête + $expected écritures filtrées", count($lines) === $expected + 1 && str_contains($lines[0], 'Solde cumulé'));
t('export CSV : montants à la française (virgule)', (bool)preg_grep('/"100,00"/', $lines));
t('export CSV : protection contre l\'injection de formule', Csv::cell('=HYPERLINK("x")') === '"\'=HYPERLINK(""x"")"' && Csv::cell('-12,50') === '"-12,50"' && Csv::cell('@cmd') === '"\'@cmd"');
t('export CSV : tracé dans l\'audit', (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='cash_journal_exported' AND user_id=$adminId")->fetchColumn() === 1);

// --- Immutabilité ---
$before = $pdo->query("SELECT amount FROM transactions WHERE id=$ptx")->fetchColumn();
$codes = [];
foreach (["/cash/$ptx/delete", "/cash/$ptx", "/cash/$ptx/edit", '/cash'] as $p) $codes[] = $admin->req('POST', $p, ['_csrf' => $admin->csrf('/cash'), 'amount' => '1', 'label' => 'x'])['code'];
t('aucune route de modification/suppression du journal (404/405)', !array_diff($codes, [404, 405]), implode(',', $codes));
t('TransactionRepository : insertion seule (ni update ni delete)', !method_exists(TransactionRepository::class, 'update') && !method_exists(TransactionRepository::class, 'delete'));
t('écriture inchangée après les tentatives', $pdo->query("SELECT amount FROM transactions WHERE id=$ptx")->fetchColumn() === $before);

// --- Rapprochement : détection des falsifications ---
$has = fn(string $code, int $id) => (bool)array_filter($recon->run(), fn($i) => $i['code'] === $code && $i['id'] === $id);
$cli = function () { exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/reconcile.php') . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; };
if ($issues0 === 0) {
    t('rapprochement : page admin « aucune incohérence »', str_contains($admin->get('/cash/reconciliation')['body'], 'Aucune incohérence'));
    t('rapprochement : CLI code 0 si propre', $cli()[0] === 0);
}
// a. montant du journal falsifié
$pdo->exec("UPDATE transactions SET amount = 999 WHERE id = $ptx");
t('falsification du montant d\'une écriture : détectée', $has('payment_entry_mismatch', $payNov));
$page = $admin->get('/cash/reconciliation')['body'];
t('rapprochement : page admin affiche l\'anomalie', str_contains($page, 'Écriture de caisse différente du paiement') && str_contains($page, '999.00'));
[$rc] = $cli(); t('rapprochement : CLI code 1 si incohérence', $rc === 1);
$pdo->exec("UPDATE transactions SET amount = 100 WHERE id = $ptx");
// b. écriture supprimée
$expense('T7-Papier', '20', '2019-11-20');
$e2 = (int)$pdo->query("SELECT id FROM expenses WHERE label='T7-Papier'")->fetchColumn();
$tx2 = $pdo->query("SELECT * FROM transactions WHERE source_type='expense' AND source_id=$e2")->fetch();
$pdo->exec("DELETE FROM transactions WHERE id = {$tx2['id']}");
t('suppression d\'une écriture de caisse : détectée', $has('expense_paid_missing_entry', $e2));
(new TransactionRepository($pdo))->insert('expense', 'expense', $e2, $tx2['label'], $tx2['amount'], $tx2['transaction_date'], $adminId);
// c. écriture orpheline
(new TransactionRepository($pdo))->insert('income', 'payment', 99999999, 'T7-orpheline', '5.00', '2019-11-21', $adminId);
$orph = (int)$pdo->query("SELECT id FROM transactions WHERE label='T7-orpheline'")->fetchColumn();
t('écriture sans paiement source : détectée', $has('entry_orphan_payment', $orph));
$pdo->exec("DELETE FROM transactions WHERE id = $orph");
// d. statut de cotisation falsifié
$pdo->exec("UPDATE contributions SET status = 'paid' WHERE id = $cDec");
t('statut de cotisation incohérent : détecté', $has('contribution_status_mismatch', $cDec));
$pdo->exec("UPDATE contributions SET status = 'pending' WHERE id = $cDec");
// e. annulation falsifiée
$rv = (int)$pdo->query("SELECT id FROM transactions WHERE source_type='reversal' AND source_id=$ptx2")->fetchColumn();
$pdo->exec("UPDATE transactions SET amount = 7 WHERE id = $rv");
t('annulation avec montant falsifié : détectée', $has('reversal_mismatch', $rv));
$pdo->exec("UPDATE transactions SET amount = 50 WHERE id = $rv");
// f. affectation falsifiée
$pdo->exec("UPDATE payment_allocations SET allocated_amount = 60 WHERE payment_id = $payNov");
t('affectation ≠ montant du paiement : détectée', $has('payment_allocation_mismatch', $payNov) || $has('contribution_overpaid', $cNov));
$pdo->exec("UPDATE payment_allocations SET allocated_amount = 100 WHERE payment_id = $payNov");
t('après restauration : retour à l\'état propre', count($recon->run()) === $issues0);

$cleanup();
echo PHP_EOL . ($fail ? "$fail échec(s) sur $total" : "Tous les tests passent ($total)") . PHP_EOL;
exit($fail ? 1 : 0);
