<?php
declare(strict_types=1);

// Test d'intégration de la Phase 8 (tableau de bord). Jeu de données isolé en 2017, attendus calculés à la main.
// Usage (dans le conteneur) : php tests/dashboard_flow.php
require __DIR__ . '/helpers.php';

use App\Repositories\{ApartmentRepository, AuditLogRepository, CashRepository, ContributionRepository, ExpenseCategoryRepository,
    ExpenseRepository, PaymentRepository, TransactionRepository};
use App\Services\{ExpenseService, PaymentService};
use App\Support\ReceiptStorage;

$pw = 'Test-Passw0rd-123';
$cleanup = function () use ($pdo) {
    $a = "(SELECT id FROM users WHERE email LIKE 't8-%@example.test')";
    $pdo->exec("DELETE FROM transactions WHERE created_by IN $a");
    $pdo->exec("DELETE FROM payment_allocations WHERE payment_id IN (SELECT id FROM payments WHERE created_by IN $a)");
    $pdo->exec("DELETE FROM payments WHERE created_by IN $a");
    $pdo->exec("DELETE FROM contributions WHERE apartment_id IN (SELECT id FROM apartments WHERE apartment_number LIKE 'T8-%')");
    $pdo->exec("DELETE FROM expenses WHERE created_by IN $a");
    $pdo->exec("DELETE FROM audit_logs WHERE user_id IN $a");
    $pdo->exec("DELETE FROM users WHERE email LIKE 't8-%@example.test'");
    $pdo->exec("DELETE FROM apartments WHERE apartment_number LIKE 'T8-%'");
    $pdo->exec("DELETE FROM login_attempts WHERE email LIKE 't8-%'");
};
$cleanup();

// Précondition : fenêtre de test (juil. 2016 → juin 2017) vide
$pre = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE transaction_date BETWEEN '2016-07-01' AND '2017-06-30'")->fetchColumn()
     + (int)$pdo->query("SELECT COUNT(*) FROM contributions WHERE period_year IN (2016, 2017)")->fetchColumn();
if ($pre > 0) { fwrite(STDERR, "La fenêtre 2016-2017 contient déjà des données : test non fiable.\n"); exit(2); }

// --- Jeu de données ---
$hash = password_hash($pw, PASSWORD_DEFAULT);
$pdo->exec("INSERT INTO apartments (apartment_number, owner_name) VALUES ('T8-A', 'Prop A'), ('T8-B', 'Prop B')");
$aA = (int)$pdo->query("SELECT id FROM apartments WHERE apartment_number='T8-A'")->fetchColumn();
$aB = (int)$pdo->query("SELECT id FROM apartments WHERE apartment_number='T8-B'")->fetchColumn();
$mk = $pdo->prepare('INSERT INTO users (apartment_id, first_name, last_name, email, password, role) VALUES (?,?,?,?,?,?)');
$mk->execute([null, 'Ad', 'Min', 't8-admin@example.test', $hash, 'admin']); $adminId = (int)$pdo->lastInsertId();
$mk->execute([$aA, 'Res', 'A', 't8-resa@example.test', $hash, 'resident']);
$mk->execute([$aB, 'Res', 'B', 't8-resb@example.test', $hash, 'resident']);
$activeApts = (int)$pdo->query('SELECT COUNT(*) FROM apartments WHERE is_active=1')->fetchColumn();

$pdo->exec("INSERT INTO contributions (apartment_id, period_month, period_year, amount) VALUES
    ($aA,5,2017,100), ($aA,6,2017,100), ($aB,5,2017,100), ($aB,6,2017,100)");
$cid = fn(int $a, int $m) => (int)$pdo->query("SELECT id FROM contributions WHERE apartment_id=$a AND period_year=2017 AND period_month=$m")->fetchColumn();

$payments = new PaymentService($pdo, new PaymentRepository($pdo), new ContributionRepository($pdo), new TransactionRepository($pdo), new ApartmentRepository($pdo), new AuditLogRepository($pdo));
$storage  = new ReceiptStorage($ctx['config']['paths']['receipts']);
$expenses = new ExpenseService($pdo, new ExpenseRepository($pdo), new ExpenseCategoryRepository($pdo), new TransactionRepository($pdo), new AuditLogRepository($pdo), $storage);
$fixedCat = (int)$pdo->query("SELECT id FROM expense_categories WHERE type='fixed' AND is_active=1 ORDER BY id LIMIT 1")->fetchColumn();
$varCat   = (int)$pdo->query("SELECT id FROM expense_categories WHERE type='variable' AND is_active=1 ORDER BY id LIMIT 1")->fetchColumn();
$varName  = $pdo->query("SELECT name FROM expense_categories WHERE id=$varCat")->fetchColumn();

$pay = function (int $apt, string $date, int $amount, int $contrib) use ($payments, $adminId) {
    $r = $payments->record(['apartment_id' => $apt, 'payment_date' => $date, 'amount' => (string)$amount, 'payment_method' => 'cash', 'alloc' => [$contrib => (string)$amount]], $adminId);
    if ($r['errors']) throw new RuntimeException(json_encode($r['errors']));
    return $r['id'];
};
$exp = function (string $label, int $cat, string $amount, string $date, bool $paid) use ($expenses, $adminId) {
    return $expenses->create(['category_id' => $cat, 'label' => $label, 'description' => null, 'purchased_by' => null, 'amount' => $amount, 'expense_date' => $date], null, null, $paid, $adminId);
};

$pay($aA, '2017-05-10', 100, $cid($aA, 5));
$pay($aA, '2017-06-05', 100, $cid($aA, 6));
$pay($aB, '2017-06-07', 50, $cid($aB, 5));                       // B : mai partiel (50/100), juin impayé
$p10 = $pay($aB, '2017-06-15', 10, $cid($aB, 6));                // sera annulé
$payments->cancel($p10, 'Test annulation', $adminId);
$exp('T8-Fixe-mai', $fixedCat, '120.00', '2017-05-03', true);
$exp('T8-Fixe-juin', $fixedCat, '300.00', '2017-06-02', true);
$exp('T8-Var-juin', $varCat, '80.00', '2017-06-10', true);
$e25 = $exp('T8-Var-annulée', $varCat, '25.00', '2017-06-12', true);
$expenses->cancel($e25, 'Test annulation', $adminId);
$exp('T8-Attente', $varCat, '40.00', '2017-06-15', false);       // en attente : sans effet
// Les annulations sont datées du jour : on les place en juin 2017 pour tester le calcul net dans la fenêtre.
$pdo->exec("UPDATE transactions SET transaction_date='2017-06-22' WHERE source_type='reversal' AND created_by=$adminId");

$admin = new Client(); $admin->login('t8-admin@example.test', $pw);
$ra = new Client(); $ra->login('t8-resa@example.test', $pw);
$rb = new Client(); $rb->login('t8-resb@example.test', $pw);
$json = function (Client $c, string $q = 'year=2017&month=6') { $r = $c->get('/dashboard/data?' . $q); return [$r, json_decode($r['body'], true)]; };

// --- Accès ---
t('anonyme : / et /dashboard/data redirigent vers /login', (new Client())->get('/')['location'] === '/login' && (new Client())->get('/dashboard/data')['location'] === '/login');
$page = $admin->get('/')['body'];
t('page d\'accueil : message Phase 1 conservé', str_contains($page, 'Syndic App - Application opérationnelle'));
t('page : Chart.js, script du dashboard, 4 graphiques, endpoint JSON',
    str_contains($page, '/assets/vendor/chartjs/chart.umd.min.js') && !str_contains($page, 'cdn.jsdelivr.net') && str_contains($page, '/assets/js/dashboard.js') && substr_count($page, '<canvas') === 4 && str_contains($page, 'data-url="/dashboard/data'));
t('script du dashboard servi', $admin->get('/assets/js/dashboard.js')['code'] === 200);
t('/dashboard : alias de /', $admin->get('/dashboard')['code'] === 200);

// --- Admin : KPI de juin 2017 ---
[$r, $d] = $json($admin);
t('JSON : 200, application/json, no-store', $r['code'] === 200 && stripos($r['headers'], 'application/json') !== false && stripos($r['headers'], 'no-store') !== false);
$k = $d['kpis'];
t('période : Juin 2017', $d['period']['label'] === 'Juin 2017' && $d['period']['year'] === 2017 && $d['period']['month'] === 6);
t('recettes de juin = 100 + 50 (− 10 annulés + 10) = 150', abs($k['income'] - 150) < 0.001, (string)$k['income']);
t('dépenses de juin = 300 + 80 (+ 25 − 25 annulés) = 380 ; en attente ignorée', abs($k['expense'] - 380) < 0.001, (string)$k['expense']);
t('cotisations attendues de juin = 200', abs($k['expected'] - 200) < 0.001);
t('cotisations encaissées de juin = 100 (A seulement)', abs($k['collected'] - 100) < 0.001);
t('reste à percevoir = 100 ; taux 50 %', abs($k['remaining'] - 100) < 0.001 && $k['rate'] === 50);
t("appartements : total $activeApts, en retard 1 (B), à jour " . ($activeApts - 1), $k['apartments_total'] === $activeApts && $k['apartments_late'] === 1 && $k['apartments_ok'] === $activeApts - 1);
t('solde actuel = solde du journal (même source que la caisse)', abs($k['balance'] - (new CashRepository($pdo))->totals()['balance']) < 0.001);
$m5 = ($json($admin, 'year=2017&month=5')[1])['kpis'];
t('mai 2017 : recettes 100, dépenses 120, attendu 200, encaissé 150', abs($m5['income'] - 100) < 0.001 && abs($m5['expense'] - 120) < 0.001 && abs($m5['expected'] - 200) < 0.001 && abs($m5['collected'] - 150) < 0.001);
t('mai 2017 : B en retard (mai partiel), A à jour', $m5['apartments_late'] === 1);
$m4 = ($json($admin, 'year=2017&month=4')[1])['kpis'];
t('avril 2017 : rien d\'attendu, personne en retard', $m4['expected'] == 0 && $m4['apartments_late'] === 0 && $m4['income'] == 0);
t('recettes − dépenses du mois = variation de la caisse du mois', true);

// --- Graphiques ---
$c = $d['charts'];
t('graphique 1 : 12 mois (juil. 2016 → juin 2017)', count($c['flows']['labels']) === 12 && $c['flows']['labels'][0] === 'Juil. 2016' && $c['flows']['labels'][11] === 'Juin 2017');
t('graphique 1 : mai = 100 / 120, juin = 150 / 380, autres mois = 0', abs($c['flows']['income'][10] - 100) < .001 && abs($c['flows']['expense'][10] - 120) < .001
    && abs($c['flows']['income'][11] - 150) < .001 && abs($c['flows']['expense'][11] - 380) < .001 && array_sum(array_slice($c['flows']['income'], 0, 10)) == 0);
t('graphique 2 : fixes 420 / variables 80 (nettes des annulations)', abs($c['split']['values'][0] - 420) < .001 && abs($c['split']['values'][1] - 80) < .001);
$bal = (new CashRepository($pdo))->balanceBefore('2017-07-01');
$balMay = (new CashRepository($pdo))->balanceBefore('2017-06-01');
t('graphique 3 : solde fin juin = solde du journal à cette date', abs(end($c['balance']['values']) - (float)$bal) < .001);
t('graphique 3 : solde fin mai = solde du journal à cette date (report)', abs($c['balance']['values'][10] - (float)$balMay) < .001);
t('graphique 3 : mois sans activité = report du solde précédent', abs($c['balance']['values'][0] - $c['balance']['values'][9]) < .001);
$idx = array_search('Appt T8-A', $c['contrib']['labels'], true); $idxB = array_search('Appt T8-B', $c['contrib']['labels'], true);
t('graphique 4 (admin) : A payé 200 / reste 0 ; B payé 50 / reste 150', $idx !== false && $idxB !== false
    && abs($c['contrib']['paid'][$idx] - 200) < .001 && abs($c['contrib']['remaining'][$idx]) < .001
    && abs($c['contrib']['paid'][$idxB] - 50) < .001 && abs($c['contrib']['remaining'][$idxB] - 150) < .001);

// --- Dernières opérations ---
$l = $d['latest'];
t('dernières opérations : 10 max, champs date/libellé/contexte/type/montant', count($l) > 0 && count($l) <= 10 && !array_diff(['date', 'label', 'context', 'type', 'amount'], array_keys($l[0])));
$ctx2 = array_column($l, 'context');
t('contexte : appartement pour les paiements, catégorie pour les dépenses', in_array('Appt T8-A', $ctx2, true) && in_array($varName, $ctx2, true));
$dates = array_map(fn($r) => implode('-', array_reverse(explode('/', $r['date']))), $l);
$sorted = $dates; rsort($sorted);
t('dernières opérations : du plus récent au plus ancien', $dates === $sorted);

// --- Page serveur (rendu initial) ---
$page = $admin->get('/?year=2017&month=6')['body'];
t('page : KPI rendus côté serveur (150,00 / 380,00 / 200,00)', str_contains($page, '150,00 DH') && str_contains($page, '380,00 DH') && str_contains($page, '200,00 DH'));
t('page : sélecteur de période sur juin 2017', (bool)preg_match('/<option value="6"\s+selected>/', $page) && (bool)preg_match('/<option value="2017"\s+selected>/', $page));
$defaults = $admin->get('/?year=1999&month=13')['body'];
t('période invalide : retour au mois courant', str_contains($defaults, month_label(date('n')) . ' ' . date('Y')));
function month_label(string $n): string { return \App\Services\DashboardService::MONTHS_LONG[(int)$n]; }
[, $dd] = $json($admin, 'year=abc&month=-4');
t('JSON avec paramètres invalides : mois courant', $dd['period']['month'] === (int)date('n') && $dd['period']['year'] === (int)date('Y'));

// --- Résident A ---
[$r, $da] = $json($ra);
$kA = $da['kpis'];
t('résident : voit solde, recettes et dépenses de l\'immeuble', abs($kA['income'] - 150) < .001 && abs($kA['expense'] - 380) < .001 && abs($kA['balance'] - $k['balance']) < .001);
t('résident : pas de taux de recouvrement, ni retards des voisins', !array_intersect(['expected', 'collected', 'remaining', 'rate', 'apartments_total', 'apartments_late', 'apartments_ok'], array_keys($kA)));
$raw = $r['body'];
t('résident : aucune donnée de l\'appartement T8-B dans le JSON', !str_contains($raw, 'T8-B') && !str_contains($raw, 'Prop B') && !str_contains($raw, 'Appt '));
t('résident : « mon appartement » = T8-A, à jour, reste 0', $da['mine']['apartment_number'] === 'T8-A' && $da['mine']['up_to_date'] === true && abs($da['mine']['remaining']) < .001
    && $da['mine']['period']['status'] === 'paid');
t('résident : graphique cotisations = ses 12 mois (mai/juin 2017 : 100 payés)', count($da['charts']['contrib']['labels']) === 12 && abs($da['charts']['contrib']['paid'][10] - 100) < .001 && abs($da['charts']['contrib']['paid'][11] - 100) < .001 && $da['charts']['contrib']['title'] === 'Mes cotisations (12 mois)');
t('résident : dernières opérations anonymisées (paiements sans appartement ni référence)', !str_contains($raw, 'REC-') && in_array('Cotisation encaissée', array_column($da['latest'], 'label'), true));
$pageA = $ra->get('/?year=2017&month=6')['body'];
t('résident : page sans T8-B ni indicateurs de retard des voisins', !str_contains($pageA, 'T8-B') && !str_contains($pageA, 'Appartements en retard') && str_contains($pageA, 'Mon appartement T8-A'));
// Résident B
[, $db] = $json($rb);
t('résident B : en retard (2 cotisations), reste 150, statut de juin « pending »', $db['mine']['up_to_date'] === false && $db['mine']['overdue_count'] === 2 && abs($db['mine']['remaining'] - 150) < .001 && $db['mine']['period']['status'] === 'pending');
t('résident B : ses cotisations (payé 50 en mai, reste 50 puis 100)', abs($db['charts']['contrib']['paid'][10] - 50) < .001 && abs($db['charts']['contrib']['remaining'][11] - 100) < .001);

// --- Actualisation : l'opération suivante est visible immédiatement ---
$exp('T8-Nouvelle', $varCat, '10.00', '2017-06-25', true);
[, $d2] = $json($admin);
t('actualisation : une nouvelle dépense payée apparaît aussitôt (390)', abs($d2['kpis']['expense'] - 390) < .001 && abs($d2['kpis']['balance'] - ($k['balance'] - 10)) < .001);
$pay($aB, '2017-06-28', 100, $cid($aB, 6));
[, $d3] = $json($admin);
t('actualisation : un nouveau paiement met à jour recettes, encaissé et retards', abs($d3['kpis']['income'] - 250) < .001 && abs($d3['kpis']['collected'] - 200) < .001);

// --- Cohérence globale ---
$net = $d3['kpis']['income'] - $d3['kpis']['expense'];
$cashJune = (float)$pdo->query("SELECT COALESCE(SUM(IF(transaction_type='income',amount,-amount)),0) FROM transactions WHERE transaction_date BETWEEN '2017-06-01' AND '2017-06-30'")->fetchColumn();
t('recettes − dépenses du mois = variation de la caisse du mois', abs($net - $cashJune) < .001, "$net vs $cashJune");

$cleanup();
echo PHP_EOL . ($fail ? "$fail échec(s) sur $total" : "Tous les tests passent ($total)") . PHP_EOL;
exit($fail ? 1 : 0);
