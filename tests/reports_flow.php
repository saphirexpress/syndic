<?php
declare(strict_types=1);

// Test d'intégration de la Phase 9 (rapports et exports). Jeu de données isolé en 2017, attendus calculés à la main.
// Usage (dans le conteneur) : php tests/reports_flow.php
require __DIR__ . '/helpers.php';

use App\Repositories\{ApartmentRepository, AuditLogRepository, CashRepository, ContributionRepository, ExpenseCategoryRepository,
    ExpenseRepository, PaymentRepository, TransactionRepository};
use App\Services\{ExpenseService, PaymentService};
use App\Support\{Money, ReceiptStorage};

$pw = 'Test-Passw0rd-123';
$cleanup = function () use ($pdo) {
    $a = "(SELECT id FROM users WHERE email LIKE 't9-%@example.test')";
    $pdo->exec("DELETE FROM transactions WHERE created_by IN $a");
    $pdo->exec("DELETE FROM payment_allocations WHERE payment_id IN (SELECT id FROM payments WHERE created_by IN $a)");
    $pdo->exec("DELETE FROM payments WHERE created_by IN $a");
    $pdo->exec("DELETE FROM contributions WHERE apartment_id IN (SELECT id FROM apartments WHERE apartment_number LIKE 'T9-%')");
    $pdo->exec("DELETE FROM expenses WHERE created_by IN $a");
    $pdo->exec("DELETE FROM audit_logs WHERE user_id IN $a");
    $pdo->exec("DELETE FROM users WHERE email LIKE 't9-%@example.test'");
    $pdo->exec("DELETE FROM apartments WHERE apartment_number LIKE 'T9-%'");
    $pdo->exec("DELETE FROM login_attempts WHERE email LIKE 't9-%'");
};
$cleanup();

$pre = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE transaction_date BETWEEN '2017-01-01' AND '2017-12-31'")->fetchColumn()
     + (int)$pdo->query("SELECT COUNT(*) FROM contributions WHERE period_year IN (2016, 2017)")->fetchColumn();
if ($pre > 0) { fwrite(STDERR, "L'année 2017 contient déjà des données : test non fiable.\n"); exit(2); }

// --- Jeu de données ---
$hash = password_hash($pw, PASSWORD_DEFAULT);
$pdo->exec("INSERT INTO apartments (apartment_number, owner_name) VALUES ('T9-A', 'Prop A'), ('T9-B', 'Prop B'), ('T9-C', 'Sans résident')");
$aA = (int)$pdo->query("SELECT id FROM apartments WHERE apartment_number='T9-A'")->fetchColumn();
$aB = (int)$pdo->query("SELECT id FROM apartments WHERE apartment_number='T9-B'")->fetchColumn();
$mk = $pdo->prepare('INSERT INTO users (apartment_id, first_name, last_name, email, password, role) VALUES (?,?,?,?,?,?)');
$mk->execute([null, 'Ad', 'Min', 't9-admin@example.test', $hash, 'admin']); $adminId = (int)$pdo->lastInsertId();
$mk->execute([$aA, 'Res', 'A', 't9-resa@example.test', $hash, 'resident']);
$mk->execute([$aB, 'Res', 'B', 't9-resb@example.test', $hash, 'resident']);

$pdo->exec("INSERT INTO contributions (apartment_id, period_month, period_year, amount) VALUES
    ($aA,12,2016,100), ($aA,5,2017,100), ($aA,6,2017,100), ($aB,5,2017,100), ($aB,6,2017,100)");
$cid = fn(int $a, int $y, int $m) => (int)$pdo->query("SELECT id FROM contributions WHERE apartment_id=$a AND period_year=$y AND period_month=$m")->fetchColumn();

$payments = new PaymentService($pdo, new PaymentRepository($pdo), new ContributionRepository($pdo), new TransactionRepository($pdo), new ApartmentRepository($pdo), new AuditLogRepository($pdo));
$storage  = new ReceiptStorage($pdo);
$expenses = new ExpenseService($pdo, new ExpenseRepository($pdo), new ExpenseCategoryRepository($pdo), new TransactionRepository($pdo), new AuditLogRepository($pdo), $storage);
$fixedCat = (int)$pdo->query("SELECT id FROM expense_categories WHERE type='fixed' AND is_active=1 ORDER BY id LIMIT 1")->fetchColumn();
$varCat   = (int)$pdo->query("SELECT id FROM expense_categories WHERE type='variable' AND is_active=1 ORDER BY id LIMIT 1")->fetchColumn();
$fixedName = (string)$pdo->query("SELECT name FROM expense_categories WHERE id=$fixedCat")->fetchColumn();
$varName   = (string)$pdo->query("SELECT name FROM expense_categories WHERE id=$varCat")->fetchColumn();

$pay = function (int $apt, string $date, int $amount, int $contrib) use ($payments, $adminId) {
    $r = $payments->record(['apartment_id' => $apt, 'payment_date' => $date, 'amount' => (string)$amount, 'payment_method' => 'cash', 'alloc' => [$contrib => (string)$amount]], $adminId);
    if ($r['errors']) throw new RuntimeException(json_encode($r['errors']));
    return $r['id'];
};
$exp = function (string $label, int $cat, string $amount, string $date, bool $paid) use ($expenses, $adminId) {
    return $expenses->create(['category_id' => $cat, 'label' => $label, 'description' => null, 'purchased_by' => null, 'amount' => $amount, 'expense_date' => $date], null, null, $paid, $adminId);
};

$pay($aA, '2017-05-10', 100, $cid($aA, 2017, 5));
$pay($aA, '2017-06-05', 100, $cid($aA, 2017, 6));
$pay($aB, '2017-06-07', 50, $cid($aB, 2017, 5));
$p10 = $pay($aB, '2017-06-15', 10, $cid($aB, 2017, 6));
$payments->cancel($p10, 'Test annulation', $adminId);
$exp('T9-Fixe-mai', $fixedCat, '120.00', '2017-05-03', true);
$exp('T9-Fixe-juin', $fixedCat, '300.00', '2017-06-02', true);
$exp('T9-Var-juin', $varCat, '80.00', '2017-06-10', true);
$e25 = $exp('T9-Var-annulée', $varCat, '25.00', '2017-06-12', true);
$expenses->cancel($e25, 'Test annulation', $adminId);
$exp('T9-Attente', $varCat, '40.00', '2017-06-15', false);
$pdo->exec("UPDATE transactions SET transaction_date='2017-06-22' WHERE source_type='reversal' AND created_by=$adminId");

$admin = new Client(); $admin->login('t9-admin@example.test', $pw);
$ra = new Client(); $ra->login('t9-resa@example.test', $pw);
$rb = new Client(); $rb->login('t9-resb@example.test', $pw);

// --- Sauvegarde téléchargeable (admin seulement, POST + CSRF, journalisée) ---
$bk = $admin->req('POST', '/backup/download', ['_csrf' => $admin->csrf('/reports')]);
t('sauvegarde web : admin → 200, gzip, pièce jointe, contenu SQL valide', $bk['code'] === 200 && stripos($bk['headers'], 'application/gzip') !== false
    && stripos($bk['headers'], 'attachment') !== false && str_contains((string)gzdecode($bk['body']), '-- rows:receipt_files='));
t('sauvegarde web : téléchargement journalisé', (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='backup_downloaded' AND user_id=$adminId")->fetchColumn() === 1);
t('sauvegarde web : sans jeton CSRF → refusé', $admin->req('POST', '/backup/download', [])['code'] === 403);
t('sauvegarde web : résident → 403', $ra->req('POST', '/backup/download', ['_csrf' => $ra->csrf('/reports')])['code'] === 403);
t('sauvegarde web : GET non autorisé', in_array($admin->get('/backup/download')['code'], [404, 405], true));
t('sauvegarde web : anonyme → pas de téléchargement', (new Client())->req('POST', '/backup/download', [])['code'] !== 200);

// --- Utilitaires de lecture des exports ---
$fmt = fn(int $c) => ($c < 0 ? '-' : '') . intdiv(abs($c), 100) . ',' . sprintf('%02d', abs($c) % 100);
$cashRepo = new CashRepository($pdo);
$bal = fn(string $d) => Money::fromDb($cashRepo->balanceBefore($d));
/** CSV → ['_head' => lignes d'en-tête, 'Titre du bloc' => ['header' => [...], 'rows' => [[...]]]] */
$parseCsv = function (string $body): array {
    $body = ltrim($body, "\xEF\xBB\xBF");
    $out = [];
    foreach (preg_split('/\r\n\r\n/', trim($body)) as $i => $chunk) {
        $lines = array_map(fn($l) => str_getcsv($l, ';', '"', ''), explode("\r\n", trim($chunk)));
        if ($i === 0) { $out['_head'] = $lines; continue; }
        $title = $lines[0][0];
        $out[$title] = ['header' => $lines[1] ?? [], 'rows' => array_slice($lines, 2)];
    }
    return $out;
};
$row = function (array $block, string $first): ?array { foreach ($block['rows'] as $r) if ($r[0] === $first) return $r; return null; };
$hdr = fn($r, $name) => stripos($r['headers'], $name . ':') !== false;
$unzip = function (string $z): array {
    $eocd = strrpos($z, "PK\x05\x06");
    $e = unpack('vdisk/vcd/ventries/vtotal/Vsize/Voff/vcl', substr($z, $eocd + 4, 18));
    $files = []; $p = $e['off'];
    for ($i = 0; $i < $e['total']; $i++) {
        $h = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnl/vel/vcl/vdisk/vint/Vext/Voff', substr($z, $p, 46));
        $name = substr($z, $p + 46, $h['nl']);
        $off = $h['off'];
        $l = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcs/Vus/vnl/vel', substr($z, $off, 30));
        $data = substr($z, $off + 30 + $l['nl'] + $l['el'], $h['csize']);
        $files[$name] = ['data' => $data, 'crc_ok' => $h['crc'] === crc32($data) && $h['usize'] === strlen($data)];
        $p += 46 + $h['nl'] + $h['el'] + $h['cl'];
    }
    return $files;
};

// --- Accès ---
$anon = new Client();
t('anonyme : /reports et exports redirigent vers /login', $anon->get('/reports')['location'] === '/login'
    && $anon->get('/reports/monthly?year=2017&month=6&format=csv')['location'] === '/login'
    && $anon->get('/reports/apartment?apartment_id=' . $aA)['location'] === '/login');
t('résident : /reports/monthly et /reports/annual interdits (403)', $ra->get('/reports/monthly?year=2017&month=6')['code'] === 403 && $ra->get('/reports/annual?year=2017&format=csv')['code'] === 403);
$idx = $admin->get('/reports');
t('admin : page /reports avec les 3 rapports', $idx['code'] === 200 && str_contains($idx['body'], '/reports/monthly') && str_contains($idx['body'], '/reports/annual') && str_contains($idx['body'], '/reports/apartment'));
$ri = $ra->get('/reports')['body'];
t('résident : /reports ne propose que son relevé', str_contains($ri, '/reports/apartment') && !str_contains($ri, '/reports/monthly') && !str_contains($ri, '/reports/annual') && !str_contains($ri, 'T9-B'));
t('menu : lien Rapports présent', str_contains($idx['body'], 'href="/reports"') && str_contains($ri, 'href="/reports"'));

// --- Rapport mensuel juin 2017 : page HTML ---
$h = $admin->get('/reports/monthly?year=2017&month=6');
t('mensuel HTML : 200, titre, boutons d\'export', $h['code'] === 200 && str_contains($h['body'], 'Rapport mensuel — Juin 2017')
    && str_contains($h['body'], 'format=pdf') && str_contains($h['body'], 'format=xlsx') && str_contains($h['body'], 'format=csv'));
t('mensuel HTML : montants affichés (150,00 / 380,00)', str_contains($h['body'], '150,00') && str_contains($h['body'], '380,00'));
t('mensuel HTML : pas de cache (no-store)', $hdr($h, 'Cache-Control') && stripos($h['headers'], 'no-store') !== false);
t('mensuel : période invalide → mois courant', str_contains($admin->get('/reports/monthly?year=abc&month=99')['body'], 'Rapport mensuel — ' . \App\Services\DashboardService::MONTHS_LONG[(int)date('n')] . ' ' . date('Y')));
t('format inconnu → page HTML', ($x = $admin->get('/reports/monthly?year=2017&month=6&format=exe'))['code'] === 200 && stripos($x['headers'], 'text/html') !== false);

// --- Rapport mensuel juin 2017 : CSV et cohérence des chiffres ---
$r = $admin->get('/reports/monthly?year=2017&month=6&format=csv');
t('CSV : 200, text/csv, pièce jointe nommée, nosniff, no-store', $r['code'] === 200 && stripos($r['headers'], 'text/csv') !== false
    && str_contains($r['headers'], 'filename="rapport-mensuel-2017-06.csv"') && stripos($r['headers'], 'nosniff') !== false && stripos($r['headers'], 'no-store') !== false);
t('CSV : BOM UTF-8 (ouverture correcte dans Excel)', str_starts_with($r['body'], "\xEF\xBB\xBF"));
$c = $parseCsv($r['body']);
$open = $bal('2017-06-01'); $close = $bal('2017-07-01');
$syn = $c['Synthèse de caisse'];
t('CSV synthèse : ouverture = solde du journal au 01/06', $row($syn, 'Solde d\'ouverture')[1] === $fmt($open), json_encode($row($syn, 'Solde d\'ouverture')));
t('CSV synthèse : clôture = solde du journal au 30/06', $row($syn, 'Solde de clôture')[1] === $fmt($close));
t('CSV synthèse : ouverture + recettes − dépenses = clôture', $open + 15000 - 38000 === $close && $row($syn, 'Solde initial / correction') === null);
t('CSV recettes : total 150,00 (100 + 50 + 10 − 10)', $row($c['Recettes du mois'], 'Total des recettes')[3] === '150,00');
$recRows = $c['Recettes du mois']['rows'];
$labels = array_column($recRows, 1);
t('CSV recettes : paiement annulé et son annulation (−10,00) présents', count(array_filter($labels, fn($l) => str_starts_with($l, 'Annulation paiement'))) === 1
    && in_array('-10,00', array_column($recRows, 3), true) && in_array('10,00', array_column($recRows, 3), true));
t('CSV recettes : appartement indiqué', in_array('Appt T9-A', array_column($recRows, 2), true) && in_array('Appt T9-B', array_column($recRows, 2), true));
t('CSV dépenses : total 380,00 (300 + 80 + 25 − 25) ; la dépense en attente est exclue', $row($c['Dépenses du mois'], 'Total des dépenses')[4] === '380,00'
    && !str_contains($r['body'], 'T9-Attente') && !str_contains($r['body'], 'T9-Fixe-mai'));
t('CSV dépenses : annulation en négatif (−25,00)', in_array('-25,00', array_column($c['Dépenses du mois']['rows'], 4), true));
t('CSV catégories : fixe 300,00 / variable 80,00 (net), total 380,00',
    $row($c['Dépenses par catégorie'], $fixedName)[2] === '300,00' && $row($c['Dépenses par catégorie'], $varName)[2] === '80,00' && $row($c['Dépenses par catégorie'], 'Total')[2] === '380,00');
$cb = $c['Cotisations du mois par appartement'];
t('CSV cotisations : T9-A payé, T9-B impayé', $row($cb, 'Appt T9-A') === ['Appt T9-A', 'Prop A', '100,00', '100,00', '0,00', 'Payée']
    && $row($cb, 'Appt T9-B') === ['Appt T9-B', 'Prop B', '100,00', '0,00', '100,00', 'Impayée']);
t('CSV cotisations : total 200 / 100 / 100', $row($cb, 'Total') === ['Total', '', '200,00', '100,00', '100,00', '']);
$may = $parseCsv($admin->get('/reports/monthly?year=2017&month=5&format=csv')['body']);
t('mai 2017 : recettes 100, dépenses 120 ; B partielle (50 encaissés)', $row($may['Recettes du mois'], 'Total des recettes')[3] === '100,00'
    && $row($may['Dépenses du mois'], 'Total des dépenses')[4] === '120,00' && $row($may['Cotisations du mois par appartement'], 'Appt T9-B')[5] === 'Partielle');
$empty = $admin->get('/reports/monthly?year=2017&month=3');
t('mois vide : rapport valide avec messages « aucune »', $empty['code'] === 200 && str_contains($empty['body'], 'Aucune recette') && str_contains($empty['body'], 'Aucune dépense'));

// --- Rapport annuel 2017 ---
$ra17 = $admin->get('/reports/annual?year=2017&format=csv');
t('annuel CSV : 200 et nom de fichier', $ra17['code'] === 200 && str_contains($ra17['headers'], 'rapport-annuel-2017.csv'));
$a = $parseCsv($ra17['body']);
$ev = $a['Évolution mensuelle de la caisse'];
t('annuel : 12 mois + ligne de total', count($ev['rows']) === 13);
$ok = true; $prev = $bal('2017-01-01');
for ($i = 0; $i < 12; $i++) {
    $rw = $ev['rows'][$i];
    $m = str_replace(',', '.', '');
    $toC = fn($s) => Money::fromDb(str_replace(',', '.', $s));
    if ($toC($rw[1]) !== $prev) $ok = false;                                                  // ouverture = clôture précédente
    if ($toC($rw[1]) + $toC($rw[2]) - $toC($rw[3]) + $toC($rw[4]) !== $toC($rw[5])) $ok = false; // équation de caisse
    $prev = $toC($rw[5]);
}
t('annuel : chaque mois — ouverture = clôture précédente et ouverture + recettes − dépenses (+ correction) = clôture', $ok);
t('annuel : clôture de décembre = solde du journal au 31/12', $prev === $bal('2018-01-01'));
$tot = $ev['rows'][12];
t('annuel : totaux 250,00 recettes / 500,00 dépenses', $tot[0] === 'Année 2017' && $tot[2] === '250,00' && $tot[3] === '500,00', json_encode($tot));
t('annuel : mai 100/120, juin 150/380', $row($ev, 'Mai')[2] === '100,00' && $row($ev, 'Mai')[3] === '120,00' && $row($ev, 'Juin')[2] === '150,00' && $row($ev, 'Juin')[3] === '380,00');
t('annuel : catégories fixe 420,00 / variable 80,00', $row($a['Dépenses par catégorie'], $fixedName)[2] === '420,00' && $row($a['Dépenses par catégorie'], $varName)[2] === '80,00');
$mx = $a['Cotisations par appartement'];
t('annuel : matrice A (mai 100, juin 100, attendu 200, reste 0)', $row($mx, 'Appt T9-A')[5] === '100,00' && $row($mx, 'Appt T9-A')[6] === '100,00'
    && array_slice($row($mx, 'Appt T9-A'), 13) === ['200,00', '200,00', '0,00']);
t('annuel : matrice B (mai 50, juin 0, attendu 200, encaissé 50, reste 150)', $row($mx, 'Appt T9-B')[5] === '50,00' && $row($mx, 'Appt T9-B')[6] === '0,00'
    && array_slice($row($mx, 'Appt T9-B'), 13) === ['200,00', '50,00', '150,00']);
t('annuel : total 400 / 250 / 150 et taux de recouvrement 63 %', array_slice($row($mx, 'Total'), 13) === ['400,00', '250,00', '150,00']
    && $row($a['Recouvrement'], 'Taux de recouvrement des cotisations')[1] === '63 %');
t('annuel : l\'année 2016 ne mélange pas 2017 (cotisation de déc. 2016 hors matrice 2017)',
    count($mx['rows']) === 3);
$ah = $admin->get('/reports/annual?year=2017');
t('annuel HTML : 200 avec titre et exports', $ah['code'] === 200 && str_contains($ah['body'], 'Rapport annuel — 2017') && str_contains($ah['body'], 'format=xlsx'));

// --- Relevé d'appartement ---
$sa = $parseCsv($admin->get('/reports/apartment?apartment_id=' . $aA . '&year=2017&format=csv')['body']);
t('relevé A : arriérés 2016 = 100, total dû = 100 (cotisation de déc. 2016 impayée)', $row($sa['Situation'], 'Arriérés avant 2017')[1] === '100,00' && $row($sa['Situation'], 'Total dû (arriérés inclus)')[1] === '100,00'
    && $row($sa['Situation'], 'Encaissé sur 2017')[1] === '200,00');
t('relevé A : cotisations mai et juin payées, 2 paiements = 200,00', $row($sa['Cotisations de l\'année'], 'Mai')[4] === 'Payée' && $row($sa['Cotisations de l\'année'], 'Juin')[4] === 'Payée'
    && count($sa['Paiements de l\'année']['rows']) === 3 && $row($sa['Paiements de l\'année'], 'Total des paiements valides')[3] === '200,00');
$sb = $parseCsv($admin->get('/reports/apartment?apartment_id=' . $aB . '&year=2017&format=csv')['body']);
t('relevé B : reste dû 150,00 ; paiement annulé listé mais non compté (valides = 50,00)', $row($sb['Situation'], 'Total dû (arriérés inclus)')[1] === '150,00'
    && $row($sb['Paiements de l\'année'], 'Total des paiements valides')[3] === '50,00'
    && count(array_filter($sb['Paiements de l\'année']['rows'], fn($x) => ($x[4] ?? '') === 'Annulé')) === 1);
t('relevé : le mois de juin de B est « Impayée », mai « Partielle »', $row($sb['Cotisations de l\'année'], 'Juin')[4] === 'Impayée' && $row($sb['Cotisations de l\'année'], 'Mai')[4] === 'Partielle');
t('relevé admin : appartement inconnu / absent → 404', $admin->get('/reports/apartment?apartment_id=99999999&year=2017')['code'] === 404 && $admin->get('/reports/apartment?year=2017')['code'] === 404);

// --- Relevé : droits du résident ---
$own = $ra->get('/reports/apartment?year=2017');
t('résident A : son relevé sans paramètre (200)', $own['code'] === 200 && str_contains($own['body'], 'T9-A') && !str_contains($own['body'], 'T9-B'));
t('résident A : son relevé avec son identifiant (200)', $ra->get('/reports/apartment?apartment_id=' . $aA . '&year=2017')['code'] === 200);
t('résident A : relevé de B refusé (403), exports compris', $ra->get('/reports/apartment?apartment_id=' . $aB . '&year=2017')['code'] === 403
    && $ra->get('/reports/apartment?apartment_id=' . $aB . '&year=2017&format=csv')['code'] === 403 && $ra->get('/reports/apartment?apartment_id=' . $aB . '&format=pdf')['code'] === 403);
$rcsv = $ra->get('/reports/apartment?year=2017&format=csv')['body'];
t('résident A : son export CSV ne contient rien sur B', str_contains($rcsv, 'T9-A') && !str_contains($rcsv, 'T9-B') && !str_contains($rcsv, 'Prop B'));
t('résident B : voit sa situation (150,00 dû)', str_contains($rb->get('/reports/apartment?year=2017')['body'], '150,00'));

// --- Excel ---
$x = $admin->get('/reports/monthly?year=2017&month=6&format=xlsx');
t('XLSX : 200, type MIME OOXML, pièce jointe .xlsx', $x['code'] === 200 && stripos($x['headers'], 'spreadsheetml.sheet') !== false && str_contains($x['headers'], 'filename="rapport-mensuel-2017-06.xlsx"'));
$files = $unzip($x['body']);
t('XLSX : archive ZIP valide (signature PK, CRC corrects)', str_starts_with($x['body'], 'PK') && count($files) === 6 && !array_filter($files, fn($f) => !$f['crc_ok']));
t('XLSX : parties obligatoires présentes', !array_diff(['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/worksheets/sheet1.xml'], array_keys($files)));
$wellFormed = true;
foreach ($files as $f) if (simplexml_load_string($f['data']) === false) $wellFormed = false;
t('XLSX : tous les XML sont bien formés', $wellFormed);
$sheet = $files['xl/worksheets/sheet1.xml']['data'];
t('XLSX : montants numériques (150.00 / 380.00) et texte du rapport', str_contains($sheet, '<v>150.00</v>') && str_contains($sheet, '<v>380.00</v>') && str_contains($sheet, 'Rapport mensuel — Juin 2017'));
$sx = simplexml_load_string($sheet);
$numeric = 0; foreach ($sx->sheetData->row as $rw) foreach ($rw->c as $cell) if (!isset($cell['t']) && isset($cell->v)) $numeric++;
t('XLSX : cellules numériques réelles (pas du texte)', $numeric >= 10, (string)$numeric);

// --- Anti-injection : libellés dangereux (juillet 2017, hors des totaux de juin) ---
$exp('=SUM(1+1)', $varCat, '5.00', '2017-07-03', true);
$exp('<script>alert(1)</script>', $varCat, '6.00', '2017-07-04', true);
$jc = $admin->get('/reports/monthly?year=2017&month=7&format=csv')['body'];
t('CSV : une formule est neutralisée (préfixe apostrophe)', str_contains($jc, '"\'=SUM(1+1)"') && !str_contains($jc, ';"=SUM'));
$jx = $unzip($admin->get('/reports/monthly?year=2017&month=7&format=xlsx')['body']);
$jsheet = $jx['xl/worksheets/sheet1.xml']['data'];
t('XLSX : la formule reste du texte (inlineStr, aucun <f>)', str_contains($jsheet, '=SUM(1+1)') && !str_contains($jsheet, '<f>') && simplexml_load_string($jsheet) !== false);
$jh = $admin->get('/reports/monthly?year=2017&month=7')['body'];
t('HTML : le libellé est échappé (pas de <script> injecté)', !str_contains($jh, '<script>alert(1)') && str_contains($jh, '&lt;script&gt;alert(1)'));
$jp = $admin->get('/reports/monthly?year=2017&month=7&format=pdf');
t('PDF avec libellés spéciaux : généré sans erreur', $jp['code'] === 200 && str_starts_with($jp['body'], '%PDF'));
t('XLSX avec libellé contenant < > : XML valide', simplexml_load_string($jsheet) !== false && !str_contains($jsheet, '<script>'));

// --- PDF ---
$p = $admin->get('/reports/monthly?year=2017&month=6&format=pdf');
t('PDF mensuel : 200, application/pdf, nom de fichier, %PDF', $p['code'] === 200 && stripos($p['headers'], 'application/pdf') !== false
    && str_contains($p['headers'], 'filename="rapport-mensuel-2017-06.pdf"') && str_starts_with($p['body'], '%PDF') && strlen($p['body']) > 1500);
$pa = $admin->get('/reports/annual?year=2017&format=pdf');
t('PDF annuel (paysage) : généré', $pa['code'] === 200 && str_starts_with($pa['body'], '%PDF') && preg_match('/MediaBox\s*\[\s*0(\.0+)?\s+0(\.0+)?\s+841\.\d+\s+595\./', $pa['body']) === 1
    && preg_match('/MediaBox\s*\[\s*0(\.0+)?\s+0(\.0+)?\s+595\.\d+\s+841\./', $p['body']) === 1);
$pr = $ra->get('/reports/apartment?year=2017&format=pdf');
t('PDF relevé du résident : généré', $pr['code'] === 200 && str_starts_with($pr['body'], '%PDF'));

// --- Journal d'audit ---
$n = (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='report_exported' AND user_id=$adminId")->fetchColumn();
t('audit : les exports de l\'admin sont tracés (report_exported)', $n >= 8, (string)$n);
$d = json_decode((string)$pdo->query("SELECT details FROM audit_logs WHERE action='report_exported' AND user_id=$adminId ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
t('audit : détail = rapport + format', isset($d['report'], $d['format']));
t('audit : une consultation HTML n\'est pas tracée comme export', (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='report_exported' AND user_id=$adminId AND details LIKE '%\"html\"%'")->fetchColumn() === 0);

// --- Cohérence avec le tableau de bord ---
$dash = json_decode($admin->get('/dashboard/data?year=2017&month=6')['body'], true)['kpis'];
t('cohérence : recettes/dépenses du rapport = tableau de bord', abs($dash['income'] - 150) < .001 && abs($dash['expense'] - 380) < .001);

$cleanup();
echo PHP_EOL . ($fail ? "$fail échec(s) sur $total" : "Tous les tests passent ($total)") . PHP_EOL;
exit($fail ? 1 : 0);
