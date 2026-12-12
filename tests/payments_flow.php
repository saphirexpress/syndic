<?php
declare(strict_types=1);

// Test d'intégration de la Phase 5 (cotisations, paiements, annulations, reçus).
// Usage (dans le conteneur) : php tests/payments_flow.php
require __DIR__ . '/helpers.php';

use App\Repositories\{ApartmentRepository, AuditLogRepository, ContributionRepository, PaymentRepository, TransactionRepository};
use App\Services\PaymentService;
use App\Support\Money;

$pw = 'Test-Passw0rd-123';
$Y = 2098;

$cleanup = function () use ($pdo, $Y) {
    $apt = "(SELECT id FROM apartments WHERE apartment_number LIKE 'T5-%')";
    $pay = "(SELECT id FROM payments WHERE apartment_id IN $apt)";
    $pdo->exec("DELETE FROM transactions WHERE source_type = 'reversal' AND source_id IN (SELECT id FROM (SELECT id FROM transactions WHERE source_type = 'payment' AND source_id IN $pay) x)");
    $pdo->exec("DELETE FROM transactions WHERE source_type = 'payment' AND (source_id IN $pay OR label = 'T5-BLOCKER')");
    $pdo->exec("DELETE FROM payment_allocations WHERE payment_id IN $pay");
    $pdo->exec("DELETE FROM payments WHERE apartment_id IN $apt");
    $pdo->exec("DELETE FROM contributions WHERE period_year IN ($Y, 2020) AND apartment_id IN $apt");
    $pdo->exec("DELETE FROM contributions WHERE period_year = $Y");
    $pdo->exec("DELETE FROM audit_logs WHERE user_id IN (SELECT id FROM users WHERE email LIKE 't5-%@example.test')");
    $pdo->exec("DELETE FROM users WHERE email LIKE 't5-%@example.test'");
    $pdo->exec("DELETE FROM audit_logs WHERE action = 'contributions_generated' AND JSON_EXTRACT(details, '$.year') = $Y");
    $pdo->exec("DELETE FROM apartments WHERE apartment_number LIKE 'T5-%'");
    $pdo->exec("DELETE FROM login_attempts WHERE email LIKE 't5-%'");
};
$cleanup();

// --- Montants (centimes) ---
t('Money::parse "100,5" = 10050', Money::parse('100,5') === 10050);
t('Money::parse "1 000.25" = 100025', Money::parse('1 000.25') === 100025);
t('Money::parse refuse négatif / 3 décimales / texte', Money::parse('-5') === null && Money::parse('1.234') === null && Money::parse('abc') === null);
t('Money::toDb / fromDb', Money::toDb(10005) === '100.05' && Money::fromDb('100.05') === 10005);

// --- Préparation ---
$hash = password_hash($pw, PASSWORD_DEFAULT);
$pdo->exec("INSERT INTO apartments (apartment_number, owner_name) VALUES ('T5-A', 'Test A'), ('T5-B', 'Test B')");
$aptA = (int)$pdo->query("SELECT id FROM apartments WHERE apartment_number='T5-A'")->fetchColumn();
$aptB = (int)$pdo->query("SELECT id FROM apartments WHERE apartment_number='T5-B'")->fetchColumn();
$mk = $pdo->prepare('INSERT INTO users (apartment_id, first_name, last_name, email, password, role) VALUES (?,?,?,?,?,?)');
$mk->execute([null, 'Ad', 'Min', 't5-admin@example.test', $hash, 'admin']); $adminId = (int)$pdo->lastInsertId();
$mk->execute([$aptA, 'Res', 'A', 't5-resa@example.test', $hash, 'resident']);
$mk->execute([$aptB, 'Res', 'B', 't5-resb@example.test', $hash, 'resident']);
$active = (int)$pdo->query('SELECT COUNT(*) FROM apartments WHERE is_active = 1')->fetchColumn();

$admin = new Client(); $admin->login('t5-admin@example.test', $pw);
$ra = new Client(); $ra->login('t5-resa@example.test', $pw);
$rb = new Client(); $rb->login('t5-resb@example.test', $pw);

$contribId = fn(int $apt, int $y, int $m) => (int)$pdo->query("SELECT id FROM contributions WHERE apartment_id=$apt AND period_year=$y AND period_month=$m")->fetchColumn();
$cStatus   = fn(int $id) => $pdo->query("SELECT status FROM contributions WHERE id=$id")->fetchColumn();

/** Ouvre le formulaire (CSRF + jeton unique) puis envoie le paiement. */
$pay = function (Client $c, int $apt, array $data, array $alloc, ?array &$tokens = null) {
    $page = $c->get("/payments/new?apartment_id=$apt")['body'];
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page, $m1);
    preg_match('/name="form_token" value="([a-f0-9]+)"/', $page, $m2);
    $tokens = ['_csrf' => $m1[1] ?? '', 'form_token' => $m2[1] ?? ''];
    return $c->req('POST', '/payments', $tokens + $data + ['apartment_id' => $apt, 'alloc' => $alloc]);
};
$std = ['payment_date' => date('Y-m-d'), 'payment_method' => 'cash', 'notes' => ''];

// --- Génération des cotisations ---
$r = $ra->post('/contributions/generate', ['year' => $Y, 'month' => 3], '/profile');
t('résident : génération interdite (403)', $r['code'] === 403);
t('résident : /contributions et /payments interdits', $ra->get('/contributions')['code'] === 403 && $ra->get('/payments')['code'] === 403 && $ra->get('/payments/new')['code'] === 403);
$r = $admin->post('/contributions/generate', ['year' => $Y, 'month' => 3], '/contributions');
$n3 = (int)$pdo->query("SELECT COUNT(*) FROM contributions WHERE period_year=$Y AND period_month=3")->fetchColumn();
t("génération : une cotisation par appartement actif ($active)", $r['code'] === 302 && $n3 === $active, "$n3 / $active");
t('génération : 100,00 DH chacune', (int)$pdo->query("SELECT COUNT(*) FROM contributions WHERE period_year=$Y AND period_month=3 AND amount=100.00")->fetchColumn() === $n3);
$admin->post('/contributions/generate', ['year' => $Y, 'month' => 3], '/contributions');
t('génération idempotente : relancer ne crée aucun doublon', (int)$pdo->query("SELECT COUNT(*) FROM contributions WHERE period_year=$Y AND period_month=3")->fetchColumn() === $n3);
$admin->post('/contributions/generate', ['year' => $Y, 'month' => 13], '/contributions');
t('génération : mois invalide refusé', (int)$pdo->query("SELECT COUNT(*) FROM contributions WHERE period_year=$Y AND period_month=13")->fetchColumn() === 0);
$admin->post('/contributions/generate', ['year' => $Y, 'month' => 4], '/contributions');
$admin->post('/contributions/generate', ['year' => $Y, 'month' => 5], '/contributions');
$page = $admin->get("/contributions?year=$Y&month=3")['body'];
t('vue mensuelle : total attendu = ' . number_format($active * 100, 2, ',', ' ') . ' DH', str_contains($page, number_format($active * 100, 2, ',', ' ') . ' DH'));
t('vue mensuelle : encaissé 0,00 au départ', str_contains($page, '0,00 DH'));

$cA3 = $contribId($aptA, $Y, 3); $cA4 = $contribId($aptA, $Y, 4); $cA5 = $contribId($aptA, $Y, 5);
$cB3 = $contribId($aptB, $Y, 3); $cB4 = $contribId($aptB, $Y, 4); $cB5 = $contribId($aptB, $Y, 5);

// --- Paiement complet ---
t('formulaire : affiche les cotisations de l\'appartement', str_contains($admin->get("/payments/new?apartment_id=$aptA")['body'], 'Mars 2098'));
$r = $pay($admin, $aptA, ['amount' => '100'] + $std, [$cA3 => '100']);
t('paiement 100 DH : enregistré', $r['code'] === 302 && preg_match('#^/payments/(\d+)$#', (string)$r['location'], $m) === 1, (string)$r['code'] . ' ' . substr($r['body'], 0, 200));
$p1 = (int)($m[1] ?? 0);
t('paiement : référence REC-AAAA-NNNNN', preg_match('/^REC-\d{4}-\d{5}$/', (string)$pdo->query("SELECT payment_reference FROM payments WHERE id=$p1")->fetchColumn()) === 1);
t('cotisation soldée => statut paid', $cStatus($cA3) === 'paid');
$tx = $pdo->query("SELECT transaction_type, amount, source_type FROM transactions WHERE source_id=$p1 AND source_type='payment'")->fetchAll();
t('caisse : une écriture "income" de 100,00', count($tx) === 1 && $tx[0]['transaction_type'] === 'income' && $tx[0]['amount'] === '100.00');
t('audit : payment_recorded tracé', (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='payment_recorded' AND entity_id=$p1")->fetchColumn() === 1);

// --- Paiements partiels ---
$r = $pay($admin, $aptA, ['amount' => '50'] + $std, [$cA4 => '50']);
t('partiel 50/100 : statut partial', $r['code'] === 302 && $cStatus($cA4) === 'partial');
t('partiel : n\'est pas encore une recette complète (50 en caisse)', $pdo->query("SELECT SUM(t.amount) FROM transactions t JOIN payments p ON p.id=t.source_id AND t.source_type='payment' WHERE p.apartment_id=$aptA AND t.source_id<>$p1")->fetchColumn() === '50.00');
$page = $admin->get('/contributions?view=partial')['body'];
t('liste des paiements partiels : contient l\'appartement', str_contains($page, 'T5-A') && str_contains($page, 'Avril 2098'));
$r = $pay($admin, $aptA, ['amount' => '50'] + $std, [$cA4 => '50']);
t('2e paiement de 50 : statut paid', $r['code'] === 302 && $cStatus($cA4) === 'paid');

// --- Refus de paiements incohérents ---
$count = fn() => (int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn();
$before = $count();
$r = $pay($admin, $aptB, ['amount' => '150'] + $std, [$cB3 => '150']);
t('affectation > reste dû refusée (422)', $r['code'] === 422 && str_contains($r['body'], 'supérieure au reste dû'));
$r = $pay($admin, $aptB, ['amount' => '100'] + $std, [$cB3 => '90']);
t('total réparti ≠ montant refusé (422)', $r['code'] === 422 && str_contains($r['body'], 'doit être égal'));
$r = $pay($admin, $aptB, ['amount' => '100'] + $std, [$cA5 => '100']);
t('cotisation d\'un autre appartement refusée (422)', $r['code'] === 422 && str_contains($r['body'], 'appartient pas à cet appartement'));
$r = $pay($admin, $aptB, ['amount' => '100'] + $std, []);
t('aucune répartition refusée (422)', $r['code'] === 422);
$r = $pay($admin, $aptB, ['amount' => 'abc'] + $std, [$cB3 => '100']);
t('montant invalide refusé (422)', $r['code'] === 422);
$r = $pay($admin, $aptB, ['amount' => '100', 'payment_date' => date('Y-m-d', strtotime('+3 days'))] + $std, [$cB3 => '100']);
t('date future refusée (422)', $r['code'] === 422);
$r = $pay($admin, $aptB, ['amount' => '100', 'payment_method' => 'bitcoin'] + $std, [$cB3 => '100']);
t('mode de paiement invalide refusé (422)', $r['code'] === 422);
t('aucun paiement créé par les cas refusés', $count() === $before);
t('cotisation B mars toujours en attente', $cStatus($cB3) === 'pending');

// --- Paiement anticipé couvrant plusieurs mois ---
$r = $pay($admin, $aptB, ['amount' => '250,00'] + $std, [$cB3 => '100', $cB4 => '100', $cB5 => '50']);
preg_match('#^/payments/(\d+)$#', (string)$r['location'], $m); $p2 = (int)($m[1] ?? 0);
t('paiement anticipé 250 DH sur 3 mois : enregistré', $r['code'] === 302 && $p2 > 0, (string)$r['code']);
t('anticipé : mars et avril soldés, mai partiel', $cStatus($cB3) === 'paid' && $cStatus($cB4) === 'paid' && $cStatus($cB5) === 'partial');
t('anticipé : 3 affectations, une seule écriture de caisse de 250,00',
    (int)$pdo->query("SELECT COUNT(*) FROM payment_allocations WHERE payment_id=$p2")->fetchColumn() === 3
    && $pdo->query("SELECT CONCAT(COUNT(*),'|',SUM(amount)) FROM transactions WHERE source_type='payment' AND source_id=$p2")->fetchColumn() === '1|250.00');
t('anticipé : aucun double comptage (somme affectée = montant)', $pdo->query("SELECT SUM(allocated_amount) FROM payment_allocations WHERE payment_id=$p2")->fetchColumn() === '250.00');

// --- Double envoi du même formulaire ---
$data = ['amount' => '20', 'notes' => 'dbl'] + $std;
$r1 = $pay($admin, $aptA, $data, [$cA5 => '20'], $tok);
$r2 = $admin->req('POST', '/payments', $tok + $data + ['apartment_id' => $aptA, 'alloc' => [$cA5 => '20']]);
t('double envoi : 1er accepté, 2e rejeté (redirige vers /payments)', $r1['code'] === 302 && $r2['code'] === 302 && $r2['location'] === '/payments');
t('double envoi : un seul paiement créé', (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE notes='dbl' AND apartment_id=$aptA")->fetchColumn() === 1);
t('double envoi : cotisation créditée une seule fois (20 sur 100)', $pdo->query("SELECT SUM(allocated_amount) FROM payment_allocations WHERE contribution_id=$cA5")->fetchColumn() === '20.00');

// --- Annulation ---
$r = $rb->post("/payments/$p2/cancel", ['reason' => 'x'], '/profile');
t('résident : annulation interdite (403)', $r['code'] === 403 && $pdo->query("SELECT status FROM payments WHERE id=$p2")->fetchColumn() === 'valid');
$admin->post("/payments/$p2/cancel", ['reason' => ''], "/payments/$p2");
t('annulation sans motif refusée', $pdo->query("SELECT status FROM payments WHERE id=$p2")->fetchColumn() === 'valid');
$r = $admin->post("/payments/$p2/cancel", ['reason' => 'Erreur de saisie'], "/payments/$p2");
t('annulation : paiement marqué cancelled (motif + auteur)', $r['code'] === 302 && $pdo->query("SELECT CONCAT(status,'|',cancel_reason,'|',cancelled_by)  FROM payments WHERE id=$p2")->fetchColumn() === "cancelled|Erreur de saisie|$adminId");
t('annulation : cotisations redeviennent dues (pending)', $cStatus($cB3) === 'pending' && $cStatus($cB4) === 'pending' && $cStatus($cB5) === 'pending');
t('annulation : l\'historique des affectations est conservé', (int)$pdo->query("SELECT COUNT(*) FROM payment_allocations WHERE payment_id=$p2")->fetchColumn() === 3);
$origTx = (int)$pdo->query("SELECT id FROM transactions WHERE source_type='payment' AND source_id=$p2")->fetchColumn();
$rev = $pdo->query("SELECT transaction_type, amount FROM transactions WHERE source_type='reversal' AND source_id=$origTx")->fetchAll();
t('annulation : écriture inverse "expense" de 250,00 en caisse', count($rev) === 1 && $rev[0]['transaction_type'] === 'expense' && $rev[0]['amount'] === '250.00');
t('annulation : effet net sur la caisse = 0', $pdo->query("SELECT SUM(IF(transaction_type='income',amount,-amount)) FROM transactions WHERE (source_type='payment' AND source_id=$p2) OR (source_type='reversal' AND source_id=$origTx)")->fetchColumn() === '0.00');
t('annulation : tracée dans l\'audit', (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='payment_cancelled' AND entity_id=$p2")->fetchColumn() === 1);
$admin->post("/payments/$p2/cancel", ['reason' => 'Encore'], "/payments/$p2");
t('annulation : impossible deux fois (une seule écriture inverse)', (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE source_type='reversal' AND source_id=$origTx")->fetchColumn() === 1);
$r = $pay($admin, $aptB, ['amount' => '100'] + $std, [$cB3 => '100']);
t('après annulation : la cotisation peut être payée à nouveau', $r['code'] === 302 && $cStatus($cB3) === 'paid');

// --- Cohérence journal / paiements ---
$sumPay = $pdo->query("SELECT SUM(amount) FROM payments WHERE apartment_id IN ($aptA,$aptB) AND status='valid'")->fetchColumn();
$sumTx  = $pdo->query("SELECT SUM(IF(t.transaction_type='income',t.amount,-t.amount)) FROM transactions t WHERE (t.source_type='payment' AND t.source_id IN (SELECT id FROM payments WHERE apartment_id IN ($aptA,$aptB)))
                       OR (t.source_type='reversal' AND t.source_id IN (SELECT id FROM (SELECT id FROM transactions WHERE source_type='payment' AND source_id IN (SELECT id FROM payments WHERE apartment_id IN ($aptA,$aptB))) x))")->fetchColumn();
t("cohérence : solde du journal ($sumTx) = somme des paiements valides ($sumPay)", $sumPay === $sumTx);

// --- Reçus PDF ---
$r = $admin->get("/payments/$p1/receipt");
t('reçu PDF (admin) : 200, application/pdf, signature %PDF', $r['code'] === 200 && stripos($r['headers'], 'Content-Type: application/pdf') !== false && str_starts_with($r['body'], '%PDF'), (string)$r['code'] . substr($r['body'], 0, 300));
t('reçu PDF (résident A, son paiement)', str_starts_with($ra->get("/payments/$p1/receipt")['body'], '%PDF'));
t('reçu : résident B ne peut pas lire le paiement de A (403)', $rb->get("/payments/$p1/receipt")['code'] === 403 && $rb->get("/payments/$p1")['code'] === 403);
t('reçu : anonyme redirigé vers /login', (new Client())->get("/payments/$p1/receipt")['location'] === '/login');
t('reçu : paiement inexistant => 404 (admin)', $admin->get('/payments/99999999/receipt')['code'] === 404);
t('reçu d\'un paiement annulé : généré (mention ANNULÉ)', str_starts_with($admin->get("/payments/$p2/receipt")['body'], '%PDF'));
$show = $ra->get("/payments/$p1");
t('détail du paiement (résident, le sien) : période affichée', $show['code'] === 200 && str_contains($show['body'], 'Mars 2098') && !str_contains($show['body'], 'Annuler ce paiement'));

// --- Listes et historiques ---
$page = $admin->get('/payments')['body'];
t('liste des paiements : références affichées', str_contains($page, (string)$pdo->query("SELECT payment_reference FROM payments WHERE id=$p1")->fetchColumn()));
$page = $admin->get("/payments?status=cancelled&apartment_id=$aptB")['body'];
t('filtre : paiements annulés de B', str_contains($page, (string)$pdo->query("SELECT payment_reference FROM payments WHERE id=$p2")->fetchColumn()) && !str_contains($page, (string)$pdo->query("SELECT payment_reference FROM payments WHERE id=$p1")->fetchColumn()));
$page = $admin->get("/apartments/$aptB")['body'];
t('historique par appartement : paiements + reçu', str_contains($page, 'Annulé') && str_contains($page, "/payments/$p2/receipt"));

// Impayés / partiels (périodes échues)
$pdo->exec("INSERT INTO contributions (apartment_id, period_month, period_year, amount) VALUES ($aptA, 1, 2020, 100), ($aptB, 2, 2020, 100)");
$cB2020 = $contribId($aptB, 2020, 2);
$pay($admin, $aptB, ['amount' => '40'] + $std, [$cB2020 => '40']);
$unpaid = $admin->get('/contributions?view=unpaid')['body'];
$partial = $admin->get('/contributions?view=partial')['body'];
t('impayés : cotisation échue sans paiement listée', str_contains($unpaid, 'Janvier 2020'));
t('impayés : cotisations futures et partielles exclues', !str_contains($unpaid, 'Mars 2098') && !str_contains($unpaid, 'Février 2020'));
t('partiels : Février 2020 (40/100) listé, pas Janvier', str_contains($partial, 'Février 2020') && !str_contains($partial, 'Janvier 2020'));
t('partiels : reste à percevoir 60,00 DH affiché', str_contains($partial, '60,00'));

// --- Atomicité : un échec en fin de transaction annule TOUT ---
$pdo->exec('SET SESSION information_schema_stats_expiry = 0');
$nextId = (int)$pdo->query("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments'")->fetchColumn();
$pdo->prepare("INSERT INTO transactions (transaction_type, source_type, source_id, label, amount, transaction_date, created_by) VALUES ('income','payment',?,'T5-BLOCKER',1,CURDATE(),?)")->execute([$nextId, $adminId]);
$svc = new PaymentService($pdo, new PaymentRepository($pdo), new ContributionRepository($pdo), new TransactionRepository($pdo), new ApartmentRepository($pdo), new AuditLogRepository($pdo));
$cA2020 = $contribId($aptA, 2020, 1);
$pBefore = $count(); $aBefore = (int)$pdo->query('SELECT COUNT(*) FROM payment_allocations')->fetchColumn();
$threw = false;
try { $svc->record(['apartment_id' => $aptA, 'payment_date' => date('Y-m-d'), 'amount' => '30', 'payment_method' => 'cash', 'notes' => 'atomic', 'alloc' => [$cA2020 => '30']], $adminId); }
catch (Throwable) { $threw = true; }
t('atomicité : l\'échec de l\'écriture de caisse lève une erreur', $threw);
t('atomicité : aucun paiement ni affectation conservé', $count() === $pBefore && (int)$pdo->query('SELECT COUNT(*) FROM payment_allocations')->fetchColumn() === $aBefore);
t('atomicité : statut de la cotisation inchangé', $cStatus($cA2020) === 'pending' && !$pdo->inTransaction());

$cleanup();
echo PHP_EOL . ($fail ? "$fail échec(s) sur $total" : "Tous les tests passent ($total)") . PHP_EOL;
exit($fail ? 1 : 0);
