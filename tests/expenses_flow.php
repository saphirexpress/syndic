<?php
declare(strict_types=1);

// Test d'intégration de la Phase 6 (dépenses, récurrences, justificatifs).
// Usage (dans le conteneur) : php tests/expenses_flow.php
require __DIR__ . '/helpers.php';

use App\Repositories\{AuditLogRepository, ExpenseCategoryRepository, ExpenseRepository, TransactionRepository};
use App\Services\ExpenseService;
use App\Support\ReceiptStorage;

$pw  = 'Test-Passw0rd-123';
$storage = new ReceiptStorage($pdo);

$cleanup = function () use ($pdo, $storage) {
    $ids = "(SELECT id FROM expenses WHERE label LIKE 'T6-%')";
    foreach ($pdo->query("SELECT receipt_path FROM expenses WHERE label LIKE 'T6-%' AND receipt_path IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $f) $storage->delete($f);
    $pdo->exec("DELETE FROM transactions WHERE source_type = 'reversal' AND source_id IN (SELECT id FROM (SELECT id FROM transactions WHERE source_type = 'expense' AND source_id IN $ids) x)");
    $pdo->exec("DELETE FROM transactions WHERE source_type = 'expense' AND (source_id IN $ids OR label = 'T6-BLOCKER')");
    $pdo->exec("DELETE FROM expenses WHERE label LIKE 'T6-%'");
    $pdo->exec("DELETE FROM recurring_expenses WHERE label LIKE 'T6-%'");
    $pdo->exec("DELETE FROM audit_logs WHERE user_id IN (SELECT id FROM users WHERE email LIKE 't6-%@example.test')");
    $pdo->exec("DELETE FROM users WHERE email LIKE 't6-%@example.test'");
    $pdo->exec("DELETE FROM apartments WHERE apartment_number LIKE 'T6-%'");
    $pdo->exec("DELETE FROM login_attempts WHERE email LIKE 't6-%'");
};
$cleanup();

// --- Fichiers de test ---
$tmp = sys_get_temp_dir() . '/t6_' . bin2hex(random_bytes(4)); mkdir($tmp);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$jpg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');
$pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
file_put_contents("$tmp/ok.png", $png); file_put_contents("$tmp/ok.jpg", $jpg); file_put_contents("$tmp/ok.pdf", $pdf);
file_put_contents("$tmp/evil.png", "MZ\x90\x00\x03\x00\x00\x00" . str_repeat("\0", 200));          // exécutable déguisé
file_put_contents("$tmp/fake.pdf", "ceci est du texte, pas un PDF");                                 // texte déguisé
file_put_contents("$tmp/mismatch.jpg", $png);                                                         // PNG nommé .jpg
file_put_contents("$tmp/shell.php", $png);                                                            // extension interdite
file_put_contents("$tmp/big.pdf", $pdf . str_repeat('A', 5 * 1024 * 1024 + 10));                     // > 5 Mo
file_put_contents("$tmp/empty.pdf", '');
$up = fn(string $f, string $mime, ?string $as = null) => new CURLFile("$tmp/$f", $mime, $as ?? $f);

// --- Préparation ---
$hash = password_hash($pw, PASSWORD_DEFAULT);
$pdo->exec("INSERT INTO apartments (apartment_number, owner_name) VALUES ('T6-A', 'Test')");
$aptId = (int)$pdo->lastInsertId();
$mk = $pdo->prepare('INSERT INTO users (apartment_id, first_name, last_name, email, password, role) VALUES (?,?,?,?,?,?)');
$mk->execute([null, 'Ad', 'Min', 't6-admin@example.test', $hash, 'admin']); $adminId = (int)$pdo->lastInsertId();
$mk->execute([$aptId, 'Res', 'T6', 't6-res@example.test', $hash, 'resident']);
$fixedCat = (int)$pdo->query("SELECT id FROM expense_categories WHERE type='fixed' AND is_active=1 ORDER BY id LIMIT 1")->fetchColumn();
$varCat   = (int)$pdo->query("SELECT id FROM expense_categories WHERE type='variable' AND is_active=1 ORDER BY id LIMIT 1")->fetchColumn();
if (!$fixedCat || !$varCat) { fwrite(STDERR, "Lancer bin/seed.php (catégories requises)\n"); exit(2); }

$admin = new Client(); $admin->login('t6-admin@example.test', $pw);
$res   = new Client(); $res->login('t6-res@example.test', $pw);
$today = date('Y-m-d');
$nFiles = fn() => (int)$pdo->query('SELECT COUNT(*) FROM receipt_files')->fetchColumn();
$eid   = fn(string $label) => (int)$pdo->query('SELECT id FROM expenses WHERE label = ' . $pdo->quote($label))->fetchColumn();
$row   = fn(int $id) => $pdo->query("SELECT * FROM expenses WHERE id=$id")->fetch();
$txs   = fn(int $id) => $pdo->query("SELECT transaction_type t, amount a, transaction_date d FROM transactions WHERE source_type='expense' AND source_id=$id")->fetchAll();
/** POST multipart d'une dépense. */
$save = function (Client $c, array $f, ?CURLFile $file = null, string $page = '/expenses/new', string $action = '/expenses') {
    return $c->req('POST', $action, ['_csrf' => $c->csrf($page)] + $f + ($file ? ['receipt' => $file] : []));
};
$std = ['category_id' => $varCat, 'amount' => '80', 'expense_date' => $today, 'purchased_by' => 'Ahmed', 'description' => 'Achat'];

// --- Contrôle d'accès ---
t('anonyme : /expenses redirige vers /login', (new Client())->get('/expenses')['location'] === '/login');
t('résident : peut consulter /expenses', $res->get('/expenses')['code'] === 200);
t('résident : /expenses/new interdit (403)', $res->get('/expenses/new')['code'] === 403);
t('résident : /recurring-expenses interdit (403)', $res->get('/recurring-expenses')['code'] === 403 && $res->get('/recurring-expenses/generate')['code'] === 403);
$r = $res->req('POST', '/expenses', ['_csrf' => $res->csrf('/profile'), 'label' => 'T6-Hack'] + $std);
t('résident : création de dépense interdite (403, CSRF valide)', $r['code'] === 403 && !$eid('T6-Hack'));

// --- Validation ---
$n0 = (int)$pdo->query('SELECT COUNT(*) FROM expenses')->fetchColumn();
$bad = [
    'libellé vide'           => ['label' => ''] + $std,
    'montant invalide'       => ['label' => 'T6-X', 'amount' => 'abc'] + $std,
    'montant nul'            => ['label' => 'T6-X', 'amount' => '0'] + $std,
    'date future'            => ['label' => 'T6-X', 'expense_date' => date('Y-m-d', strtotime('+2 days'))] + $std,
    'catégorie manquante'    => ['label' => 'T6-X', 'category_id' => 0] + $std,
];
foreach ($bad as $name => $f) {
    $r = $save($admin, $f);
    t("validation : $name refusé (422)", $r['code'] === 422, (string)$r['code']);
}
t('validation : aucune dépense créée', (int)$pdo->query('SELECT COUNT(*) FROM expenses')->fetchColumn() === $n0);

// --- Sécurité des uploads ---
$f0 = $nFiles();
$cases = [
    'exécutable renommé .png' => $up('evil.png', 'image/png'),
    'texte renommé .pdf'      => $up('fake.pdf', 'application/pdf'),
    'PNG renommé .jpg'        => $up('mismatch.jpg', 'image/jpeg'),
    'extension .php'          => $up('shell.php', 'image/png'),
    'fichier > 5 Mo'          => $up('big.pdf', 'application/pdf'),
    'fichier vide'            => $up('empty.pdf', 'application/pdf'),
];
foreach ($cases as $name => $file) {
    $r = $save($admin, ['label' => 'T6-Upload'] + $std, $file);
    t("upload refusé : $name (422)", $r['code'] === 422 && str_contains($r['body'], 'invalid-feedback'), (string)$r['code']);
}
t('uploads refusés : aucune dépense ni fichier stocké', !$eid('T6-Upload') && $nFiles() === $f0);

// --- Dépense variable payée avec justificatif PNG ---
$r = $save($admin, ['label' => 'T6-Détergent', 'pay_now' => '1'] + $std, $up('ok.png', 'image/png', '../../etc/passwd.png'));
$id1 = $eid('T6-Détergent');
t('dépense payée + justificatif : créée', $r['code'] === 302 && $r['location'] === "/expenses/$id1", (string)$r['code']);
$x = $row($id1);
t('dépense : statut paid, paid_at = date, montant 80.00', $x['status'] === 'paid' && $x['paid_at'] === $today && $x['amount'] === '80.00');
t('caisse : une sortie "expense" de 80,00 (seule la dépense payée alimente la caisse)', $txs($id1) === [['t' => 'expense', 'a' => '80.00', 'd' => $today]]);
t('justificatif : renommé en 32 hex + ext (nom d\'origine jamais utilisé)', preg_match('/^[a-f0-9]{32}\.png$/', (string)$x['receipt_path']) === 1);
$full = $storage->read((string)$x['receipt_path']);
t('justificatif : stocké en base (contenu identique, aucun fichier sur disque)', $full === $png && !is_file(dirname(__DIR__) . '/storage/receipts/' . $x['receipt_path']));
t('justificatif : aucune copie accessible via le web', (new Client())->get('/storage/receipts/' . $x['receipt_path'])['code'] !== 200 && (new Client())->get('/' . $x['receipt_path'])['code'] !== 200);
$r = $admin->get("/expenses/$id1/receipt");
t('justificatif : téléchargement admin (200, image/png, contenu identique)', $r['code'] === 200 && stripos($r['headers'], 'Content-Type: image/png') !== false && $r['body'] === $png);
t('justificatif : en-têtes de sécurité (nosniff + CSP)', stripos($r['headers'], 'X-Content-Type-Options: nosniff') !== false && stripos($r['headers'], 'Content-Security-Policy') !== false);
t('justificatif : résident autorisé pour une dépense payée', $res->get("/expenses/$id1/receipt")['code'] === 200);
t('justificatif : anonyme redirigé vers /login', (new Client())->get("/expenses/$id1/receipt")['location'] === '/login');

// --- Dépense en attente (ne touche pas la caisse) ---
$r = $save($admin, ['label' => 'T6-Attente', 'amount' => '50'] + $std, $up('ok.pdf', 'application/pdf'));
$id2 = $eid('T6-Attente');
t('dépense en attente : créée', $r['code'] === 302 && $row($id2)['status'] === 'pending');
t('en attente : aucune écriture de caisse', $txs($id2) === []);
$old = $row($id2)['receipt_path'];
t('résident : dépense en attente invisible (403)', $res->get("/expenses/$id2")['code'] === 403 && $res->get("/expenses/$id2/receipt")['code'] === 403);
$list = $res->get('/expenses')['body'];
t('résident : liste = dépenses payées seulement', str_contains($list, 'T6-D') && !str_contains($list, 'T6-Attente'));
t('résident : pas de colonne statut ni totaux en attente', !str_contains($list, 'En attente'));
t('résident : filtre status=pending ignoré', !str_contains($res->get('/expenses?status=pending')['body'], 'T6-Attente'));

// --- Modification (en attente seulement) ---
$r = $save($admin, ['label' => 'T6-Attente', 'amount' => '60'] + $std, $up('ok.jpg', 'image/jpeg'), "/expenses/$id2/edit", "/expenses/$id2");
$x = $row($id2);
t('modification : montant mis à jour', $r['code'] === 302 && $x['amount'] === '60.00');
t('modification : justificatif remplacé, ancien fichier supprimé', $x['receipt_path'] !== $old && str_ends_with($x['receipt_path'], '.jpg') && $storage->read($old) === null && $storage->read($x['receipt_path']) !== null);
$admin->req('POST', "/expenses/$id1", ['_csrf' => $admin->csrf("/expenses/$id2/edit"), 'label' => 'T6-Détergent', 'amount' => '1'] + $std);
t('dépense payée : modification refusée (immuable)', $row($id1)['amount'] === '80.00');
t('dépense payée : formulaire d\'édition redirige', $admin->get("/expenses/$id1/edit")['code'] === 302);

// --- Paiement d'une dépense en attente ---
$r = $admin->post("/expenses/$id2/pay", ['paid_at' => 'pas-une-date'], "/expenses/$id2");
t('paiement : date invalide refusée', $row($id2)['status'] === 'pending' && $txs($id2) === []);
$admin->post("/expenses/$id2/pay", ['paid_at' => date('Y-m-d', strtotime('+1 day'))], "/expenses/$id2");
t('paiement : date future refusée', $row($id2)['status'] === 'pending');
$res->post("/expenses/$id2/pay", ['paid_at' => $today], '/profile');
t('paiement : résident interdit', $row($id2)['status'] === 'pending' && $txs($id2) === []);
$admin->post("/expenses/$id2/pay", ['paid_at' => $today], "/expenses/$id2");
t('paiement : statut paid + sortie de caisse 60,00', $row($id2)['status'] === 'paid' && $txs($id2) === [['t' => 'expense', 'a' => '60.00', 'd' => $today]]);
$admin->post("/expenses/$id2/pay", ['paid_at' => $today], "/expenses/$id2");
t('paiement : impossible deux fois (une seule écriture)', count($txs($id2)) === 1);
t('audit : expense_paid tracé', (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='expense_paid' AND entity_id=$id2")->fetchColumn() === 1);
t('résident : dépense désormais payée => visible', $res->get("/expenses/$id2")['code'] === 200);

// --- Annulations ---
$save($admin, ['label' => 'T6-Annulable', 'amount' => '30'] + $std);
$id3 = $eid('T6-Annulable');
$admin->post("/expenses/$id3/cancel", ['reason' => ''], "/expenses/$id3");
t('annulation : motif obligatoire', $row($id3)['status'] === 'pending');
$res->post("/expenses/$id3/cancel", ['reason' => 'x'], '/profile');
t('annulation : résident interdit', $row($id3)['status'] === 'pending');
$admin->post("/expenses/$id3/cancel", ['reason' => 'Doublon'], "/expenses/$id3");
$x = $row($id3);
t('annulation (en attente) : cancelled + motif + auteur, sans effet de caisse', $x['status'] === 'cancelled' && $x['cancel_reason'] === 'Doublon' && (int)$x['cancelled_by'] === $adminId && $txs($id3) === []
    && (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE source_type='reversal' AND label LIKE '%T6-Annulable%'")->fetchColumn() === 0);
$admin->post("/expenses/$id1/cancel", ['reason' => 'Erreur de facture'], "/expenses/$id1");
$orig = (int)$pdo->query("SELECT id FROM transactions WHERE source_type='expense' AND source_id=$id1")->fetchColumn();
$rev = $pdo->query("SELECT transaction_type t, amount a FROM transactions WHERE source_type='reversal' AND source_id=$orig")->fetchAll();
t('annulation (payée) : statut cancelled', $row($id1)['status'] === 'cancelled');
t('annulation (payée) : écriture inverse "income" de 80,00', $rev === [['t' => 'income', 'a' => '80.00']]);
t('annulation (payée) : effet net sur la caisse = 0', $pdo->query("SELECT SUM(IF(transaction_type='income',amount,-amount)) FROM transactions WHERE (source_type='expense' AND source_id=$id1) OR (source_type='reversal' AND source_id=$orig)")->fetchColumn() === '0.00');
$admin->post("/expenses/$id1/cancel", ['reason' => 'Encore'], "/expenses/$id1");
t('annulation : impossible deux fois (une seule écriture inverse)', (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE source_type='reversal' AND source_id=$orig")->fetchColumn() === 1);
$admin->post("/expenses/$id3/pay", ['paid_at' => $today], "/expenses/$id3");
t('dépense annulée : ne peut plus être payée', $row($id3)['status'] === 'cancelled' && $txs($id3) === []);
t('audit : expense_cancelled tracé', (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='expense_cancelled' AND entity_id=$id1")->fetchColumn() === 1);
t('résident : dépense annulée invisible (403)', $res->get("/expenses/$id1")['code'] === 403);
t('admin : dépense annulée consultable avec le motif', str_contains($admin->get("/expenses/$id1")['body'], 'Erreur de facture'));

// --- Filtres, totaux, XSS ---
$save($admin, ['label' => 'T6-Fixe', 'category_id' => $fixedCat, 'amount' => '120', 'pay_now' => '1'] + $std);
$save($admin, ['label' => 'T6-<script>alert(1)</script>', 'amount' => '10'] + $std);
$idF = $eid('T6-Fixe');
$page = $admin->get('/expenses?type=fixed')['body'];
t('filtre type=fixe : dépense fixe seulement', str_contains($page, 'T6-Fixe') && !str_contains($page, 'T6-Attente'));
$page = $admin->get("/expenses?category_id=$varCat&status=paid")['body'];
t('filtre catégorie + statut', str_contains($page, 'T6-Attente') && !str_contains($page, 'T6-Fixe'));
$page = $admin->get('/expenses?status=cancelled')['body'];
t('filtre statut annulé', str_contains($page, 'T6-Détergent') && !str_contains($page, 'T6-Fixe'));
$page = $admin->get('/expenses?year=' . date('Y') . '&month=' . date('n'))['body'];
$paidTotal = $pdo->query("SELECT SUM(amount) FROM expenses WHERE status='paid' AND YEAR(expense_date)=" . date('Y') . ' AND MONTH(expense_date)=' . date('n'))->fetchColumn();
t('total mensuel payé (60 + 120 = ' . $paidTotal . ') affiché', str_contains($page, number_format((float)$paidTotal, 2, ',', ' ') . ' DH'));
t('total mensuel : l\'annulée et l\'en attente ne sont pas comptées dans le payé', $paidTotal === '180.00');
t('XSS : libellé échappé', !str_contains($page, '<script>alert(1)</script>') && str_contains($page, '&lt;script&gt;'));
$mine = $res->get('/expenses')['body'];
t('résident : totaux mensuels visibles, sans colonne « En attente »', str_contains($mine, 'Totaux mensuels') && !str_contains($mine, '>En attente<'));

// --- Dépenses récurrentes ---
$tpl = fn(array $o) => $admin->req('POST', '/recurring-expenses', ['_csrf' => $admin->csrf('/recurring-expenses/new')] + $o + ['category_id' => $fixedCat, 'frequency' => 'monthly', 'is_active' => '1']);
$tid = fn(string $l) => (int)$pdo->query('SELECT id FROM recurring_expenses WHERE label = ' . $pdo->quote($l))->fetchColumn();
t('récurrent : création refusée si fin < début', $tpl(['label' => 'T6-Mauvais', 'amount' => '10', 'start_date' => '2098-05-01', 'end_date' => '2098-01-01'])['code'] === 422);
t('récurrent : montant nul / fréquence invalide refusés', $tpl(['label' => 'T6-Mauvais', 'amount' => '0', 'start_date' => '2098-01-01'])['code'] === 422 && $tpl(['label' => 'T6-Mauvais', 'amount' => '5', 'start_date' => '2098-01-01', 'frequency' => 'daily'])['code'] === 422);
$res->req('POST', '/recurring-expenses', ['_csrf' => $res->csrf('/profile'), 'label' => 'T6-Hack', 'amount' => '5', 'start_date' => '2098-01-01'] + ['category_id' => $fixedCat, 'frequency' => 'monthly']);
t('récurrent : résident ne peut rien créer', !$tid('T6-Hack') && !$tid('T6-Mauvais'));
$tpl(['label' => 'T6-Ménage', 'amount' => '1500', 'start_date' => '2098-01-01']);
$tpl(['label' => 'T6-Trim', 'amount' => '300', 'start_date' => '2098-01-15', 'frequency' => 'quarterly']);
$tpl(['label' => 'T6-An', 'amount' => '600', 'start_date' => '2098-03-10', 'frequency' => 'yearly']);
$tpl(['label' => 'T6-Fini', 'amount' => '70', 'start_date' => '2098-01-01', 'end_date' => '2098-02-28']);
$tpl(['label' => 'T6-Futur', 'amount' => '80', 'start_date' => '2098-06-01']);
$tpl(['label' => 'T6-Inactif', 'amount' => '90', 'start_date' => '2098-01-01', 'is_active' => '']);
[$tM, $tT, $tA] = [$tid('T6-Ménage'), $tid('T6-Trim'), $tid('T6-An')];
t('récurrent : 6 modèles créés', $tM && $tT && $tA && $tid('T6-Fini') && $tid('T6-Futur') && $tid('T6-Inactif'));

$page = $admin->get('/recurring-expenses/generate?year=2098&month=3')['body'];
t('mars 2098 : dus = mensuel + annuel', str_contains($page, 'T6-Ménage') && str_contains($page, 'T6-An'));
t('mars 2098 : ni trimestriel, ni terminé, ni futur, ni inactif', !str_contains($page, 'T6-Trim') && !str_contains($page, 'T6-Fini') && !str_contains($page, 'T6-Futur') && !str_contains($page, 'T6-Inactif'));
t('avril 2098 : trimestriel dû (3 mois après janvier)', str_contains($admin->get('/recurring-expenses/generate?year=2098&month=4')['body'], 'T6-Trim'));
t('février 2098 : modèle encore actif (fin 28/02) dû', str_contains($admin->get('/recurring-expenses/generate?year=2098&month=2')['body'], 'T6-Fini'));
t('mars 2099 : annuel dû à nouveau (12 mois)', str_contains($admin->get('/recurring-expenses/generate?year=2099&month=3')['body'], 'T6-An'));

$gen = fn(array $ids, int $m = 3) => $admin->req('POST', '/recurring-expenses/generate', ['_csrf' => $admin->csrf('/recurring-expenses/generate'), 'year' => 2098, 'month' => $m, 'ids' => $ids]);
$cnt = fn() => (int)$pdo->query("SELECT COUNT(*) FROM expenses WHERE period = '2098-03-01'")->fetchColumn();
$r = $gen([$tM, $tA, $tT]);   // $tT n'est pas dû en mars : ignoré
t('génération mars 2098 : 2 dépenses créées (le non-dû est ignoré)', $r['code'] === 302 && $cnt() === 2, (string)$cnt());
$gm = $pdo->query("SELECT status, amount, expense_date, period FROM expenses WHERE recurring_expense_id=$tM AND period='2098-03-01'")->fetch();
$ga = $pdo->query("SELECT expense_date FROM expenses WHERE recurring_expense_id=$tA AND period='2098-03-01'")->fetchColumn();
t('générée : en attente, montant du modèle, date du mois', $gm && $gm['status'] === 'pending' && $gm['amount'] === '1500.00' && $gm['expense_date'] === '2098-03-01' && $ga === '2098-03-10');
t('générée : aucune écriture de caisse (en attente)', (int)$pdo->query("SELECT COUNT(*) FROM transactions t JOIN expenses e ON e.id=t.source_id AND t.source_type='expense' WHERE e.period='2098-03-01'")->fetchColumn() === 0);
$gen([$tM, $tA]);
t('génération idempotente : relancer ne crée aucun doublon', $cnt() === 2);
$blocked = false;
try { $pdo->exec("INSERT INTO expenses (category_id, recurring_expense_id, period, label, amount, expense_date, created_by) VALUES ($fixedCat, $tM, '2098-03-01', 'T6-Dup', 1, '2098-03-01', $adminId)"); } catch (PDOException) { $blocked = true; }
t('base : doublon (modèle + période) bloqué par contrainte unique', $blocked);
t('page de génération : « déjà générée » affiché', str_contains($admin->get('/recurring-expenses/generate?year=2098&month=3')['body'], 'déjà générée'));
$gen([$tM, $tT], 4);
t('génération avril 2098 : mensuel + trimestriel', (int)$pdo->query("SELECT COUNT(*) FROM expenses WHERE period='2098-04-01'")->fetchColumn() === 2);

$admin->post("/recurring-expenses/$tM", ['label' => 'T6-Ménage', 'category_id' => $fixedCat, 'amount' => '1800', 'frequency' => 'monthly', 'start_date' => '2098-01-01', 'is_active' => '1'], "/recurring-expenses/$tM/edit");
t('modification du modèle : montant changé, dépense déjà générée inchangée', $pdo->query("SELECT amount FROM recurring_expenses WHERE id=$tM")->fetchColumn() === '1800.00'
    && $pdo->query("SELECT amount FROM expenses WHERE recurring_expense_id=$tM AND period='2098-03-01'")->fetchColumn() === '1500.00');
$admin->post("/recurring-expenses/$tM/toggle", [], '/recurring-expenses');
t('désactivation du modèle : plus dû en mai', !str_contains($admin->get('/recurring-expenses/generate?year=2098&month=5')['body'], 'T6-Ménage'));
$gid = (int)$pdo->query("SELECT id FROM expenses WHERE recurring_expense_id=$tA AND period='2098-03-01'")->fetchColumn();
$admin->post("/expenses/$gid/pay", ['paid_at' => $today], "/expenses/$gid");
t('dépense générée : une fois payée => sortie de caisse 600,00', $txs($gid) === [['t' => 'expense', 'a' => '600.00', 'd' => $today]]);
t('dépense récurrente : badge « récurrente » dans la liste', str_contains($admin->get('/expenses?year=2098&month=3')['body'], 'récurrente'));

// --- Atomicité : échec de l'écriture de caisse => tout est annulé ---
$gid2 = (int)$pdo->query("SELECT id FROM expenses WHERE recurring_expense_id=$tM AND period='2098-03-01'")->fetchColumn();
$pdo->prepare("INSERT INTO transactions (transaction_type, source_type, source_id, label, amount, transaction_date, created_by) VALUES ('expense','expense',?,'T6-BLOCKER',1,CURDATE(),?)")->execute([$gid2, $adminId]);
$svc = new ExpenseService($pdo, new ExpenseRepository($pdo), new ExpenseCategoryRepository($pdo), new TransactionRepository($pdo), new AuditLogRepository($pdo), $storage);
$threw = false;
try { $svc->markPaid($gid2, $today, $adminId); } catch (Throwable) { $threw = true; }
t('atomicité : échec de l\'écriture de caisse => erreur levée', $threw);
t('atomicité : la dépense reste en attente (aucun statut payé orphelin)', $row($gid2)['status'] === 'pending' && $row($gid2)['paid_at'] === null && !$pdo->inTransaction());

$cleanup();
array_map('unlink', glob("$tmp/*") ?: []); @rmdir($tmp);
t('nettoyage : aucun justificatif de test restant', $nFiles() === $f0);

echo PHP_EOL . ($fail ? "$fail échec(s) sur $total" : "Tous les tests passent ($total)") . PHP_EOL;
exit($fail ? 1 : 0);
