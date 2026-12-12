<?php
declare(strict_types=1);

// Test d'intégration HTTP de la Phase 4 (appartements).
// Usage (dans le conteneur) : php tests/apartments_flow.php
require __DIR__ . '/helpers.php';

$pw = 'Test-Passw0rd-123';
$cleanup = function () use ($pdo) {
    $pdo->exec("DELETE pa FROM payment_allocations pa JOIN payments p ON p.id = pa.payment_id JOIN apartments a ON a.id = p.apartment_id WHERE a.apartment_number LIKE 'T4-%'");
    $pdo->exec("DELETE p FROM payments p JOIN apartments a ON a.id = p.apartment_id WHERE a.apartment_number LIKE 'T4-%'");
    $pdo->exec("DELETE c FROM contributions c JOIN apartments a ON a.id = c.apartment_id WHERE a.apartment_number LIKE 'T4-%'");
    $pdo->exec("DELETE FROM audit_logs WHERE user_id IN (SELECT id FROM users WHERE email LIKE 't4-%@example.test')");
    $pdo->exec("DELETE FROM users WHERE email LIKE 't4-%@example.test'");
    $pdo->exec("DELETE FROM audit_logs WHERE entity_type = 'apartment' AND entity_id IN (SELECT id FROM apartments WHERE apartment_number LIKE 'T4-%')");
    $pdo->exec("DELETE FROM apartments WHERE apartment_number LIKE 'T4-%'");
    $pdo->exec("DELETE FROM login_attempts WHERE email LIKE 't4-%'");
};
$cleanup();

$hash = password_hash($pw, PASSWORD_DEFAULT);
$pdo->exec("INSERT INTO apartments (apartment_number, owner_name) VALUES ('T4-X', 'Autre')");
$otherApt = (int)$pdo->lastInsertId();
$mk = $pdo->prepare('INSERT INTO users (apartment_id, first_name, last_name, email, password, role) VALUES (?,?,?,?,?,?)');
$mk->execute([null, 'Ad', 'Min', 't4-admin@example.test', $hash, 'admin']);
$adminId = (int)$pdo->lastInsertId();

$admin = new Client(); $admin->login('t4-admin@example.test', $pw);

// --- Contrôle d'accès ---
$anon = new Client();
t('anonyme : /apartments redirige vers /login', $anon->get('/apartments')['location'] === '/login');

// --- Création / validation ---
t('admin : liste accessible', $admin->get('/apartments')['code'] === 200);
t('admin : formulaire d\'ajout accessible', $admin->get('/apartments/new')['code'] === 200);
$ok = ['apartment_number' => 'T4-1', 'owner_name' => 'Propriétaire Test', 'resident_name' => 'Locataire Test', 'phone' => '0600112233', 'email' => 't4@example.test'];
$r = $admin->post('/apartments', ['apartment_number' => '', 'owner_name' => ''] , '/apartments/new');
t('création : numéro et propriétaire obligatoires (422)', $r['code'] === 422 && str_contains($r['body'], 'obligatoire'));
$r = $admin->post('/apartments', ['email' => 'pas-un-email', 'phone' => 'abc'] + $ok, '/apartments/new');
t('création : email et téléphone invalides (422)', $r['code'] === 422);
$r = $admin->post('/apartments', $ok, '/apartments/new');
t('création valide : redirection vers la fiche', $r['code'] === 302 && preg_match('#^/apartments/\d+$#', (string)$r['location']) === 1, (string)$r['code']);
$aptId = (int)$pdo->query("SELECT id FROM apartments WHERE apartment_number='T4-1'")->fetchColumn();
t('création : propriétaire et résident différents enregistrés', $pdo->query("SELECT CONCAT(owner_name,'|',resident_name) FROM apartments WHERE id=$aptId")->fetchColumn() === 'Propriétaire Test|Locataire Test');
t('création : actif par défaut', (int)$pdo->query("SELECT is_active FROM apartments WHERE id=$aptId")->fetchColumn() === 1);
t('audit : apartment_created tracé', (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='apartment_created' AND entity_id=$aptId")->fetchColumn() === 1);
$r = $admin->post('/apartments', $ok, '/apartments/new');
t('numéro en doublon refusé (422)', $r['code'] === 422 && str_contains($r['body'], 'existe déjà'));

// --- Modification ---
t('formulaire de modification pré-rempli', str_contains($admin->get("/apartments/$aptId/edit")['body'], 'value="Propriétaire Test"'));
$r = $admin->post("/apartments/$aptId", ['owner_name' => 'Nouveau Proprio', 'resident_name' => ''] + $ok, "/apartments/$aptId/edit");
t('modification : accepté', $r['code'] === 302, (string)$r['code']);
t('modification : données mises à jour (résident vidé = NULL)', $pdo->query("SELECT CONCAT(owner_name,'|',IFNULL(resident_name,'NULL')) FROM apartments WHERE id=$aptId")->fetchColumn() === 'Nouveau Proprio|NULL');
$r = $admin->post("/apartments/$aptId", ['apartment_number' => 'T4-X'] + $ok, "/apartments/$aptId/edit");
t('modification : numéro déjà pris refusé (422)', $r['code'] === 422);
t('modification : conserver son propre numéro autorisé', $admin->post("/apartments/$aptId", $ok, "/apartments/$aptId/edit")['code'] === 302);
t('modification : appartement inexistant => 404', $admin->get('/apartments/999999/edit')['code'] === 404);

// --- Fiche détaillée + historique financier réel ---
$ins = $pdo->prepare('INSERT INTO contributions (apartment_id, period_month, period_year, amount, status) VALUES (?,?,?,?,?)');
$ins->execute([$aptId, 1, 2020, 100, 'partial']);   // ancienne, en retard, 40 payés
$c1 = (int)$pdo->lastInsertId();
$ins->execute([$aptId, 2, 2020, 100, 'paid']);      // 100 payés
$c2 = (int)$pdo->lastInsertId();
$ins->execute([$aptId, 12, 2099, 100, 'pending']);  // future : pas en retard
$pdo->exec("INSERT INTO payments (payment_reference, payment_date, amount, apartment_id, created_by) VALUES ('T4-REF-1', '2020-02-05', 140, $aptId, $adminId)");
$p1 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO payment_allocations (payment_id, contribution_id, allocated_amount) VALUES ($p1, $c1, 40), ($p1, $c2, 100)");

$r = $admin->get("/apartments/$aptId");
t('fiche : détails affichés', $r['code'] === 200 && str_contains($r['body'], 'Propriétaire Test'));
t('fiche : historique des cotisations (mois en français)', str_contains($r['body'], 'Janvier 2020') && str_contains($r['body'], 'Décembre 2099'));
t('fiche : historique des paiements', str_contains($r['body'], 'T4-REF-1'));
t('fiche : totaux dû 300 / payé 140 / reste 160', str_contains($r['body'], '300,00 DH') && str_contains($r['body'], '140,00 DH') && str_contains($r['body'], '160,00 DH'));
t('fiche : indicateur « en retard » (1 cotisation, la future est exclue)', str_contains($r['body'], '1 cotisation(s) en retard'));
t('fiche : mention « ne peut pas être supprimé » (opérations financières)', str_contains($r['body'], 'ne peut pas être supprimé'));
$pdo->exec("UPDATE payments SET status='cancelled', cancelled_at=NOW() WHERE id=$p1");
t('fiche : un paiement annulé n\'est plus compté comme payé', str_contains($admin->get("/apartments/$aptId")['body'], '300,00 DH')
    && !str_contains($admin->get("/apartments/$aptId")['body'], '160,00 DH'));
$pdo->exec("UPDATE payments SET status='valid', cancelled_at=NULL WHERE id=$p1");

// --- Liste : reste dû ---
t('liste : reste dû de l\'appartement affiché', str_contains($admin->get('/apartments')['body'], '160,00 DH'));

// --- Pas de suppression ---
t('aucune route de suppression (POST /delete => 404/405)', in_array($admin->post("/apartments/$aptId/delete", [], '/apartments')['code'], [404, 405], true));
$blocked = false;
try { $pdo->exec("DELETE FROM apartments WHERE id=$aptId"); } catch (PDOException) { $blocked = true; }
t('base : suppression d\'un appartement avec opérations bloquée', $blocked);

// --- Désactivation / réactivation ---
$mk->execute([$aptId, 'Res', 'Test', 't4-res@example.test', $hash, 'resident']);
$r = $admin->post("/apartments/$aptId/toggle", [], "/apartments/$aptId");
t('désactivation refusée tant qu\'un compte actif y est rattaché', (int)$pdo->query("SELECT is_active FROM apartments WHERE id=$aptId")->fetchColumn() === 1);
$pdo->exec("UPDATE users SET is_active = 0 WHERE email='t4-res@example.test'");
$admin->post("/apartments/$aptId/toggle", [], "/apartments/$aptId");
t('désactivation acceptée sans compte actif', (int)$pdo->query("SELECT is_active FROM apartments WHERE id=$aptId")->fetchColumn() === 0);
t('audit : apartment_deactivated tracé', (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='apartment_deactivated' AND entity_id=$aptId")->fetchColumn() === 1);
t('appartement désactivé toujours consultable (historique conservé)', str_contains($admin->get("/apartments/$aptId")['body'], 'Désactivé'));
$r = $admin->post('/users', ['first_name' => 'A', 'last_name' => 'B', 'email' => 't4-new@example.test', 'role' => 'resident', 'apartment_id' => $aptId, 'password' => 'Abcdefghij1'], '/users/new');
t('un résident ne peut pas être rattaché à un appartement désactivé', $r['code'] === 422);
$admin->post("/apartments/$aptId/toggle", [], "/apartments/$aptId");
t('réactivation', (int)$pdo->query("SELECT is_active FROM apartments WHERE id=$aptId")->fetchColumn() === 1);

// --- Résident ---
$pdo->exec("UPDATE users SET is_active = 1 WHERE email='t4-res@example.test'");
$res = new Client(); $res->login('t4-res@example.test', $pw);
$r = $res->get("/apartments/$aptId");
t('résident : voit son appartement et ses cotisations', $r['code'] === 200 && str_contains($r['body'], 'Janvier 2020'));
t('résident : pas de boutons de gestion', !str_contains($r['body'], '/edit') && !str_contains($r['body'], '/toggle'));
t('résident : pas de liste des comptes', !str_contains($r['body'], 'Comptes'));
t('résident : autre appartement interdit (403)', $res->get("/apartments/$otherApt")['code'] === 403);
t('résident : /apartments (liste) interdit (403)', $res->get('/apartments')['code'] === 403);
t('résident : /apartments/new interdit (403)', $res->get('/apartments/new')['code'] === 403);
t('résident : modification interdite (403)', $res->get("/apartments/$aptId/edit")['code'] === 403);
$r = $res->post("/apartments/$aptId", ['owner_name' => 'Piraté'] + $ok, '/profile');
t('résident : POST de modification interdit (403, CSRF valide)', $r['code'] === 403
    && $pdo->query("SELECT owner_name FROM apartments WHERE id=$aptId")->fetchColumn() === 'Propriétaire Test');
$res->post("/apartments/$aptId/toggle", [], '/profile');
t('résident : désactivation interdite', (int)$pdo->query("SELECT is_active FROM apartments WHERE id=$aptId")->fetchColumn() === 1);
t('résident : lien « Mon appartement » dans le menu', str_contains($res->get('/')['body'], "/apartments/$aptId"));

// --- Échappement XSS dans la fiche ---
$admin->post("/apartments/$aptId", ['owner_name' => '<script>alert(1)</script>'] + $ok, "/apartments/$aptId/edit");
$body = $admin->get("/apartments/$aptId")['body'];
t('XSS : le nom du propriétaire est échappé', !str_contains($body, '<script>alert(1)</script>') && str_contains($body, '&lt;script&gt;'));

$cleanup();
echo PHP_EOL . ($fail ? "$fail échec(s) sur $total" : "Tous les tests passent ($total)") . PHP_EOL;
exit($fail ? 1 : 0);
