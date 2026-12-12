<?php
declare(strict_types=1);

// Test financier : 300 opérations aléatoires (graine fixe, donc reproductible) sur une année isolée (2014),
// avec un modèle INDÉPENDANT du solde. Après chaque série, les invariants comptables doivent tenir.
// Usage (dans le conteneur) : php tests/financial_invariants.php [URL de base] [graine]   (ex. : … http://localhost 7)
require __DIR__ . '/helpers.php';

use App\Repositories\{ApartmentRepository, AuditLogRepository, CashRepository, ContributionRepository, ExpenseCategoryRepository,
    ExpenseRepository, PaymentRepository, ReconciliationRepository, TransactionRepository};
use App\Services\{CashService, ExpenseService, PaymentService, ReconciliationService};
use App\Support\{Money, ReceiptStorage};

$seed = (int)($argv[2] ?? 20260101);
mt_srand($seed);
$pw = 'Test-Passw0rd-123';
$cleanup = function () use ($pdo) {
    $a = "(SELECT id FROM users WHERE email LIKE 'tf-%@example.test')";
    $pdo->exec("DELETE FROM transactions WHERE created_by IN $a");
    $pdo->exec("DELETE FROM payment_allocations WHERE payment_id IN (SELECT id FROM payments WHERE created_by IN $a)");
    $pdo->exec("DELETE FROM payments WHERE created_by IN $a");
    $pdo->exec("DELETE FROM contributions WHERE apartment_id IN (SELECT id FROM apartments WHERE apartment_number LIKE 'TF-%')");
    $pdo->exec("DELETE FROM expenses WHERE created_by IN $a");
    $pdo->exec("DELETE FROM audit_logs WHERE user_id IN $a");
    $pdo->exec("DELETE FROM users WHERE email LIKE 'tf-%@example.test'");
    $pdo->exec("DELETE FROM apartments WHERE apartment_number LIKE 'TF-%'");
    $pdo->exec('DELETE FROM login_attempts');
};
$cleanup();
$pre = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE transaction_date BETWEEN '2013-01-01' AND '2014-12-31'")->fetchColumn()
     + (int)$pdo->query("SELECT COUNT(*) FROM contributions WHERE period_year IN (2013, 2014)")->fetchColumn();
if ($pre > 0) { fwrite(STDERR, "2013-2014 contient déjà des données : test non fiable.\n"); exit(2); }

// --- Jeu de départ ---
$hash = password_hash($pw, PASSWORD_DEFAULT);
for ($i = 1; $i <= 5; $i++) $pdo->exec("INSERT INTO apartments (apartment_number, owner_name) VALUES ('TF-$i', 'Propriétaire $i')");
$apts = $pdo->query("SELECT id FROM apartments WHERE apartment_number LIKE 'TF-%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$pdo->prepare('INSERT INTO users (apartment_id, first_name, last_name, email, password, role) VALUES (NULL,?,?,?,?,?)')->execute(['Ad', 'Min', 'tf-admin@example.test', $hash, 'admin']);
$adminId = (int)$pdo->lastInsertId();
foreach ($apts as $a) for ($m = 1; $m <= 12; $m++) $pdo->exec("INSERT INTO contributions (apartment_id, period_month, period_year, amount) VALUES ($a, $m, 2014, 100)");

$cashRepo = new CashRepository($pdo);
$audit = new AuditLogRepository($pdo); $tx = new TransactionRepository($pdo);
$payments = new PaymentService($pdo, new PaymentRepository($pdo), new ContributionRepository($pdo), $tx, new ApartmentRepository($pdo), $audit);
$expenses = new ExpenseService($pdo, new ExpenseRepository($pdo), new ExpenseCategoryRepository($pdo), $tx, $audit, new ReceiptStorage($ctx['config']['paths']['receipts']));
$cash = new CashService($pdo, $cashRepo, $tx, $audit);
$recon = new ReconciliationService(new ReconciliationRepository($pdo));
$cats = $pdo->query('SELECT id FROM expense_categories WHERE is_active=1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

$startBalance = Money::fromDb($cashRepo->totals()['balance']);
$model = ['opening' => 0, 'openingVersions' => 0, 'openingReversals' => 0];
$cnt = ['pay' => 0, 'payRefused' => 0, 'cancelPay' => 0, 'doubleCancelRefused' => 0, 'exp' => 0, 'pending' => 0, 'paidLater' => 0, 'cancelExp' => 0, 'opening' => 0];
$date = fn() => sprintf('2014-%02d-%02d', mt_rand(1, 12), mt_rand(1, 28));
$money = fn(int $c) => Money::toDb($c);
$pendingIds = [];

$remaining = function (int $apt) use ($pdo) {
    return $pdo->query("SELECT c.id, c.amount - COALESCE((SELECT SUM(pa.allocated_amount) FROM payment_allocations pa JOIN payments p ON p.id=pa.payment_id AND p.status='valid' WHERE pa.contribution_id=c.id),0) AS rem
        FROM contributions c WHERE c.apartment_id=$apt AND c.period_year=2014 ORDER BY c.period_month")->fetchAll();
};

$check = function (string $when) use (&$model, $pdo, $cashRepo, $recon, $startBalance, $adminId) {
    $out = [];
    // 1. Rapprochement global du journal
    $issues = $recon->run();
    if ($issues) $out[] = 'rapprochement: ' . count($issues) . ' anomalie(s) ' . json_encode($issues[0], JSON_UNESCAPED_UNICODE);
    // 2. Solde réel = solde de départ + modèle indépendant (solde initial + paiements valides − dépenses payées)
    $validPay = Money::fromDb($pdo->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE created_by=$adminId AND status='valid'")->fetchColumn());
    $paidExp  = Money::fromDb($pdo->query("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE created_by=$adminId AND status='paid'")->fetchColumn());
    $expected = $startBalance + $model['opening'] + $validPay - $paidExp;
    $actual = Money::fromDb($cashRepo->totals()['balance']);
    if ($actual !== $expected) $out[] = "solde: attendu $expected, réel $actual (écart " . ($actual - $expected) . ')';
    // 3. Cotisations : statut cohérent, jamais sur-payées
    foreach ($pdo->query("SELECT c.id, c.amount, c.status, COALESCE((SELECT SUM(pa.allocated_amount) FROM payment_allocations pa JOIN payments p ON p.id=pa.payment_id AND p.status='valid' WHERE pa.contribution_id=c.id),0) AS paid
        FROM contributions c JOIN apartments a ON a.id=c.apartment_id WHERE a.apartment_number LIKE 'TF-%'") as $c) {
        $paid = Money::fromDb($c['paid']); $due = Money::fromDb($c['amount']);
        $want = $paid >= $due ? 'paid' : ($paid > 0 ? 'partial' : 'pending');
        if ($paid > $due) $out[] = "cotisation {$c['id']} sur-payée ($paid > $due)";
        if ($c['status'] !== $want) $out[] = "cotisation {$c['id']} statut {$c['status']} ≠ $want";
    }
    // 4. Une annulation = exactement une écriture inverse ; jamais deux
    $dup = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT source_id FROM transactions WHERE source_type='reversal' AND created_by=$adminId GROUP BY source_id HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dup) $out[] = "$dup écriture(s) annulée(s) plusieurs fois";
    // 5. Nombre d'écritures = événements comptables (paiements, annulations de paiement, dépenses payées, annulations, soldes initiaux)
    $nPay = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE created_by=$adminId")->fetchColumn();
    $nPayCx = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE created_by=$adminId AND status='cancelled'")->fetchColumn();
    $nExpPaid = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE created_by=$adminId AND source_type='expense'")->fetchColumn();
    $nExpCx = (int)$pdo->query("SELECT COUNT(*) FROM expenses WHERE created_by=$adminId AND status='cancelled' AND paid_at IS NOT NULL")->fetchColumn();
    $expectedTx = $nPay + $nPayCx + $nExpPaid + $nExpCx + $model['openingVersions'] + $model['openingReversals'];
    $nTx = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE created_by=$adminId")->fetchColumn();
    if ($nTx !== $expectedTx) $out[] = "écritures: attendu $expectedTx, réel $nTx";
    // 6. Journal immuable : montants strictement positifs
    if ((int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE created_by=$adminId AND amount <= 0")->fetchColumn()) $out[] = 'écriture de montant ≤ 0';
    return $out;
};

$problems = [];
$ops = 300;   // (ne pas nommer $total : c'est le compteur global de t())
for ($i = 1; $i <= $ops; $i++) {
    $op = mt_rand(1, 100);
    try {
        if ($op <= 42) {                                   // paiement (partiel/multi-périodes), toujours valide
            $apt = $apts[array_rand($apts)];
            $open = array_values(array_filter($remaining($apt), fn($r) => Money::fromDb($r['rem']) > 0));
            if (!$open) continue;
            $k = min(count($open), mt_rand(1, 3)); $alloc = []; $sum = 0;
            for ($j = 0; $j < $k; $j++) {
                $rem = Money::fromDb($open[$j]['rem']);
                $c = mt_rand(1, 10) > 4 ? $rem : mt_rand(1, $rem);   // souvent solde complet, parfois partiel
                $alloc[(int)$open[$j]['id']] = $money($c); $sum += $c;
            }
            $r = $payments->record(['apartment_id' => $apt, 'payment_date' => $date(), 'amount' => $money($sum), 'payment_method' => 'cash', 'alloc' => $alloc], $adminId);
            $r['errors'] ? $problems[] = "op $i: paiement valide refusé " . json_encode($r['errors']) : $cnt['pay']++;
        } elseif ($op <= 50) {                              // sur-affectation : doit être refusée sans aucun effet
            $apt = $apts[array_rand($apts)];
            $open = array_values(array_filter($remaining($apt), fn($r) => Money::fromDb($r['rem']) > 0));
            if (!$open) continue;
            $rem = Money::fromDb($open[0]['rem']); $before = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE created_by=$adminId")->fetchColumn();
            $r = $payments->record(['apartment_id' => $apt, 'payment_date' => $date(), 'amount' => $money($rem + 1), 'payment_method' => 'cash', 'alloc' => [(int)$open[0]['id'] => $money($rem + 1)]], $adminId);
            $after = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE created_by=$adminId")->fetchColumn();
            ($r['errors'] && $before === $after) ? $cnt['payRefused']++ : $problems[] = "op $i: sur-affectation acceptée ou effet de bord";
        } elseif ($op <= 62) {                              // annulation d'un paiement valide (+ tentative de double annulation)
            $ids = $pdo->query("SELECT id FROM payments WHERE created_by=$adminId AND status='valid' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
            if (!$ids) continue;
            $id = $ids[mt_rand(0, count($ids) - 1)];   // choix piloté par la graine (RAND() SQL ne l'est pas)
            $err = $payments->cancel((int)$id, 'Annulation test', $adminId);
            if ($err !== null) { $problems[] = "op $i: annulation refusée ($err)"; continue; }
            $cnt['cancelPay']++;
            $again = $payments->cancel((int)$id, 'Double', $adminId);
            $again !== null ? $cnt['doubleCancelRefused']++ : $problems[] = "op $i: double annulation acceptée";
        } elseif ($op <= 80) {                              // dépense payée
            $c = mt_rand(1, 50000);
            $payNow = mt_rand(1, 10) > 3;
            $id = $expenses->create(['category_id' => $cats[array_rand($cats)], 'label' => "TF-dépense $i", 'description' => null, 'purchased_by' => null, 'amount' => $money($c), 'expense_date' => $date()], null, null, $payNow, $adminId);
            if ($payNow) $cnt['exp']++; else { $cnt['pending']++; $pendingIds[] = $id; }
        } elseif ($op <= 88) {                              // paiement d'une dépense en attente
            if (!$pendingIds) continue;
            $id = array_splice($pendingIds, array_rand($pendingIds), 1)[0];
            $err = $expenses->markPaid((int)$id, $date(), $adminId);
            $err === null ? $cnt['paidLater']++ : $problems[] = "op $i: paiement dépense refusé ($err)";
        } elseif ($op <= 95) {                              // annulation d'une dépense payée
            $ids = $pdo->query("SELECT id FROM expenses WHERE created_by=$adminId AND status='paid' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
            if (!$ids) continue;
            $id = $ids[mt_rand(0, count($ids) - 1)];
            $err = $expenses->cancel((int)$id, 'Annulation test', $adminId);
            $err === null ? $cnt['cancelExp']++ : $problems[] = "op $i: annulation dépense refusée ($err)";
        } else {                                            // solde initial (création puis corrections, négatif possible)
            $new = mt_rand(-20000, 90000);
            $r = $cash->setOpeningBalance($new, '2014-01-01', $adminId);
            if (isset($r['error'])) continue;                // « déjà celui-ci » / « montant nul sans solde » : refus normal
            $cnt['opening']++;
            if ($model['openingVersions'] > 0 && $model['opening'] !== 0) $model['openingReversals']++;   // l'ancienne version est annulée
            elseif ($model['openingVersions'] > 0) { /* version précédente nulle : pas d'écriture à annuler ? voir plus bas */ }
            if ($new !== 0) $model['openingVersions']++;
            $model['opening'] = $new;
        }
    } catch (Throwable $e) {
        $problems[] = "op $i: exception " . get_class($e) . ' ' . $e->getMessage();
    }
    if ($i % 50 === 0) {
        foreach ($check("après $i opérations") as $p) $problems[] = "après $i opérations → $p";
    }
}
foreach ($check('final') as $p) $problems[] = "final → $p";

echo 'Opérations réussies : ' . json_encode($cnt) . ' (graine ' . $seed . ')' . PHP_EOL;
t('assez d\'opérations de chaque type pour que le test soit significatif', $cnt['pay'] > 40 && $cnt['payRefused'] > 5 && $cnt['cancelPay'] > 10 && $cnt['exp'] > 20 && $cnt['cancelExp'] > 3 && $cnt['opening'] >= 2, json_encode($cnt));
t('toute sur-affectation est refusée sans effet de bord', $cnt['payRefused'] > 0 && !preg_grep('/sur-affectation/', $problems), implode(' | ', preg_grep('/sur-affectation/', $problems)));
t('toute double annulation est refusée (une annulation = une écriture inverse)', $cnt['doubleCancelRefused'] === $cnt['cancelPay'], json_encode($cnt));
t('aucune exception ni refus inattendu pendant les 300 opérations', !preg_grep('/exception|refusé|refusée/', $problems), implode(' | ', array_slice(preg_grep('/exception|refusé|refusée/', $problems), 0, 3)));
t('invariants (solde = modèle indépendant, statuts, écritures, rapprochement) tenus après chaque série et à la fin', $problems === [], implode(' | ', array_slice($problems, 0, 4)));

// --- Cohérence des rapports sur cette année dense ---
$admin = new Client(); $admin->login('tf-admin@example.test', $pw);
$csv = ltrim($admin->get('/reports/annual?year=2014&format=csv')['body'], "\xEF\xBB\xBF");
$toC = fn($s) => Money::fromDb(str_replace(',', '.', $s));
$rows = []; $in = false;
foreach (explode("\r\n", $csv) as $l) {
    $c = str_getcsv($l, ';', '"', '');
    if ($c[0] === 'Évolution mensuelle de la caisse') { $in = 'title'; continue; }
    if ($in === 'title') { $in = 'rows'; continue; }
    if ($in === 'rows') { if ($l === '') break; $rows[] = $c; }
}
$chain = count($rows) === 13; $prev = Money::fromDb($cashRepo->balanceBefore('2014-01-01'));
for ($m = 0; $m < 12 && $chain; $m++) {
    $r = $rows[$m];
    if ($toC($r[1]) !== $prev || $toC($r[1]) + $toC($r[2]) - $toC($r[3]) + $toC($r[4]) !== $toC($r[5])) $chain = false;
    $prev = $toC($r[5]);
}
t('rapport annuel 2014 : chaîne ouverture → clôture exacte sur les 12 mois', $chain);
t('rapport annuel 2014 : clôture de décembre = solde du journal au 31/12', $prev === Money::fromDb($cashRepo->balanceBefore('2015-01-01')));
$dash = json_decode($admin->get('/dashboard/data?year=2014&month=12')['body'], true);
$sumInc = array_sum($dash['charts']['flows']['income']); $sumExp = array_sum($dash['charts']['flows']['expense']);
$tot = end($rows);
t('tableau de bord = rapport annuel (recettes et dépenses de l\'année)', abs($sumInc - $toC($tot[2]) / 100) < 0.005 && abs($sumExp - $toC($tot[3]) / 100) < 0.005, "$sumInc/$sumExp vs {$tot[2]}/{$tot[3]}");

$cleanup();
echo PHP_EOL . ($fail ? "$fail échec(s) sur $total" : "Tous les tests passent ($total)") . PHP_EOL;
exit($fail ? 1 : 0);
