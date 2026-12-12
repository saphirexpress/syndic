<?php
declare(strict_types=1);

// Test d'intégration HTTP de la Phase 3.
// Usage (dans le conteneur) : php tests/auth_flow.php [http://localhost]
// Crée des utilisateurs *@example.test, puis les supprime.
require __DIR__ . '/helpers.php';

// --- Préparation ---
$pw = 'Test-Passw0rd-123';
$apts = $pdo->query('SELECT id FROM apartments ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
if (count($apts) < 2) { fwrite(STDERR, "Lancer bin/seed.php (appartements de démo requis)\n"); exit(2); }
[$aptA, $aptB] = $apts;
$pdo->exec("DELETE FROM users WHERE email LIKE '%@example.test' AND email LIKE 't-%'");
$mk = $pdo->prepare('INSERT INTO users (apartment_id, first_name, last_name, email, password, role) VALUES (?,?,?,?,?,?)');
$hash = password_hash($pw, PASSWORD_DEFAULT);
$mk->execute([null, 'Ad', 'Min', 't-admin@example.test', $hash, 'admin']);
$mk->execute([$aptA, 'Res', 'A', 't-resa@example.test', $hash, 'resident']);
$mk->execute([$aptB, 'Res', 'B', 't-resb@example.test', $hash, 'resident']);
$mk->execute([$aptA, 'Res', 'Lock', 't-lock@example.test', $hash, 'resident']);
$pdo->exec("DELETE FROM login_attempts WHERE email LIKE 't-%'");

// --- Accès anonyme ---
$c = new Client();
$r = $c->get('/');
t('anonyme : / redirige vers /login', $r['code'] === 302 && $r['location'] === '/login', (string)$r['code']);
t('anonyme : /users redirige vers /login', $c->get('/users')['location'] === '/login');
t('anonyme : /apartments/1 redirige vers /login', $c->get('/apartments/1')['location'] === '/login');
$h = $c->get('/health');
t('/health public : PHP + MySQL OK', $h['code'] === 200 && str_contains($h['body'], '"status":"ok"'), $h['body']);
t('page de login accessible', $c->get('/login')['code'] === 200);

// --- Connexion ---
$r = $c->login('t-admin@example.test', 'mauvais-mot-de-passe');
t('mot de passe incorrect : refusé (401)', $r['code'] === 401 && str_contains($r['body'], 'incorrect'), (string)$r['code']);
t('mot de passe incorrect : toujours anonyme', $c->get('/')['location'] === '/login');
$r = $c->login('inconnu@example.test', 'x');
t('email inconnu : même message générique', $r['code'] === 401 && str_contains($r['body'], 'Email ou mot de passe incorrect'));

$c->get('/login'); $before = $c->sessionId();
$r = $c->login('t-admin@example.test', $pw);
$loginHeaders = $r['headers'];
t('connexion valide : redirection vers /', $r['code'] === 302 && $r['location'] === '/', (string)$r['code']);
$after = $c->sessionId();
t('identifiant de session régénéré après connexion', $before && $after && $before !== $after);
$r = $c->get('/');
t('page d\'accueil authentifiée', $r['code'] === 200 && str_contains($r['body'], 'Application opérationnelle'));
t('cookie de session HttpOnly + SameSite=Lax', (bool)preg_match('/Set-Cookie: syndic_session=[^
]*HttpOnly/i', $loginHeaders) && (bool)preg_match('/Set-Cookie: syndic_session=[^
]*SameSite=Lax/i', $loginHeaders), $loginHeaders);
$stored = $pdo->query("SELECT password FROM users WHERE email='t-admin@example.test'")->fetchColumn();
t('mot de passe stocké haché (password_hash)', !str_contains($stored, $pw) && password_verify($pw, $stored));

// --- CSRF ---
$r = $c->req('POST', '/logout', []);
t('CSRF : POST sans jeton refusé (403)', $r['code'] === 403, (string)$r['code']);
$r = $c->req('POST', '/logout', ['_csrf' => 'faux']);
t('CSRF : jeton invalide refusé (403)', $r['code'] === 403);

// --- Admin ---
t('admin : /users accessible', $c->get('/users')['code'] === 200);
t('admin : peut voir un appartement', $c->get("/apartments/$aptB")['code'] === 200);

// Création d'utilisateur : validations
$r = $c->post('/users', ['first_name' => 'X', 'last_name' => 'Y', 'email' => 't-new@example.test', 'role' => 'resident', 'password' => 'Abcdefghij1'], '/users/new');
t('création résident sans appartement refusée (422)', $r['code'] === 422 && str_contains($r['body'], 'rattaché'), (string)$r['code']);
$r = $c->post('/users', ['first_name' => 'X', 'last_name' => 'Y', 'email' => 't-new@example.test', 'role' => 'admin', 'password' => 'court1'], '/users/new');
t('mot de passe trop court refusé (422)', $r['code'] === 422);
$r = $c->post('/users', ['first_name' => 'X', 'last_name' => 'Y', 'email' => 't-resa@example.test', 'role' => 'admin', 'password' => 'Abcdefghij1'], '/users/new');
t('email en doublon refusé (422)', $r['code'] === 422 && str_contains($r['body'], 'déjà utilisée'));
$r = $c->post('/users', ['first_name' => 'X', 'last_name' => 'Y', 'email' => 't-new@example.test', 'role' => 'resident', 'apartment_id' => $aptA, 'password' => 'Abcdefghij1', 'is_active' => '1'], '/users/new');
t('création d\'un résident valide', $r['code'] === 302 && $r['location'] === '/users', (string)$r['code']);
$newId = (int)$pdo->query("SELECT id FROM users WHERE email='t-new@example.test'")->fetchColumn();
t('audit : user_created tracé', (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action='user_created' AND entity_id=$newId")->fetchColumn() === 1);
$adminId = (int)$pdo->query("SELECT id FROM users WHERE email='t-admin@example.test'")->fetchColumn();
$r = $c->post("/users/$adminId/toggle", [], '/users');
t('admin ne peut pas se désactiver', (int)$pdo->query("SELECT is_active FROM users WHERE id=$adminId")->fetchColumn() === 1);

// --- Résident ---
$ra = new Client(); $ra->login('t-resa@example.test', $pw);
t('résident : connecté', $ra->get('/')['code'] === 200);
t('résident : /users interdit (403)', $ra->get('/users')['code'] === 403);
t('résident : /users/new interdit (403)', $ra->get('/users/new')['code'] === 403);
$r = $ra->post('/users', ['first_name' => 'H', 'last_name' => 'K', 'email' => 't-hack@example.test', 'role' => 'admin', 'password' => 'Abcdefghij1'], '/profile');
t('résident : création d\'utilisateur interdite (403, même avec CSRF valide)', $r['code'] === 403, (string)$r['code']);
t('résident : aucun utilisateur créé', (int)$pdo->query("SELECT COUNT(*) FROM users WHERE email='t-hack@example.test'")->fetchColumn() === 0);
t('résident : son appartement accessible', $ra->get("/apartments/$aptA")['code'] === 200);
t('résident : appartement d\'un autre interdit (403)', $ra->get("/apartments/$aptB")['code'] === 403);
t('résident : appartement inexistant => 403 (pas de fuite)', $ra->get('/apartments/999999')['code'] === 403);
$r = $ra->post("/users/$adminId/toggle", [], '/profile');
t('résident : désactivation d\'un admin interdite', $r['code'] === 403 && (int)$pdo->query("SELECT is_active FROM users WHERE id=$adminId")->fetchColumn() === 1);

// --- Profil / mot de passe ---
$r = $ra->post('/profile/password', ['current_password' => 'faux', 'new_password' => 'NouveauPass123', 'confirm_password' => 'NouveauPass123'], '/profile');
t('changement de mot de passe : ancien incorrect refusé', $r['code'] === 422 && str_contains($r['body'], 'actuel est incorrect'));
$r = $ra->post('/profile/password', ['current_password' => $pw, 'new_password' => 'NouveauPass123', 'confirm_password' => 'autre'], '/profile');
t('changement de mot de passe : confirmation différente refusée', $r['code'] === 422);
$r = $ra->post('/profile/password', ['current_password' => $pw, 'new_password' => 'NouveauPass123', 'confirm_password' => 'NouveauPass123'], '/profile');
t('changement de mot de passe : accepté', $r['code'] === 302, (string)$r['code']);
t('session toujours valide après changement', $ra->get('/profile')['code'] === 200);
$n = new Client();
t('ancien mot de passe ne fonctionne plus', $n->login('t-resa@example.test', $pw)['code'] === 401);
t('nouveau mot de passe fonctionne', $n->login('t-resa@example.test', 'NouveauPass123')['code'] === 302);
$r = $ra->post('/profile', ['first_name' => 'Rés', 'last_name' => 'A2', 'phone' => '0612345678'], '/profile');
t('mise à jour du profil', $r['code'] === 302 && $pdo->query("SELECT last_name FROM users WHERE email='t-resa@example.test'")->fetchColumn() === 'A2');

// --- Déconnexion ---
$r = $ra->post('/logout', [], '/profile');
t('déconnexion : redirection vers /login', $r['code'] === 302 && $r['location'] === '/login');
t('déconnexion : accès privé refusé ensuite', $ra->get('/')['location'] === '/login');

// --- Compte désactivé pendant une session ---
$rb = new Client(); $rb->login('t-resb@example.test', $pw);
t('résident B connecté', $rb->get('/')['code'] === 200);
$resbId = (int)$pdo->query("SELECT id FROM users WHERE email='t-resb@example.test'")->fetchColumn();
$c->post("/users/$resbId/toggle", [], '/users');
t('compte désactivé : session invalidée immédiatement', $rb->get('/')['location'] === '/login');
t('compte désactivé : connexion refusée', (new Client())->login('t-resb@example.test', $pw)['code'] === 401);

// --- Expiration de session ---
$e = new Client(); $e->login('t-admin@example.test', $pw);
t('session : active avant expiration', $e->get('/users')['code'] === 200);
$file = rtrim(ini_get('session.save_path') ?: sys_get_temp_dir(), '/\\') . '/sess_' . $e->sessionId();
if (is_file($file)) {
    $s = file_get_contents($file);
    $s = preg_replace('/last_activity\|i:\d+;/', 'last_activity|i:' . (time() - 7200) . ';', $s);
    file_put_contents($file, $s);
    $r = $e->get('/users');
    t('expiration (inactivité) : redirigé vers /login', $r['code'] === 302 && $r['location'] === '/login', (string)$r['code']);
    t('expiration : message affiché sur /login', str_contains($e->get('/login')['body'], 'expiré'));
    t('expiration : accès privé toujours refusé', $e->get('/users')['location'] === '/login');
} else {
    t('expiration : fichier de session introuvable ' . $file, false);
}

// --- Limitation des tentatives ---
$l = new Client();
for ($i = 0; $i < AuthLimit(); $i++) $l->login('t-lock@example.test', 'faux' . $i);
$r = $l->login('t-lock@example.test', $pw);
t('anti brute-force : bon mot de passe refusé après 5 échecs (429)', $r['code'] === 429, (string)$r['code']);
t('anti brute-force : message explicite', str_contains($r['body'], 'Trop de tentatives'));
function AuthLimit(): int { return App\Services\AuthService::MAX_FAILURES_PER_EMAIL; }

// --- Nettoyage ---
$pdo->exec("DELETE FROM login_attempts WHERE email LIKE 't-%' OR email = 'inconnu@example.test'");
$pdo->exec("DELETE FROM audit_logs WHERE user_id IN (SELECT id FROM users WHERE email LIKE 't-%@example.test') OR entity_id IN (SELECT id FROM users WHERE email LIKE 't-%@example.test')");
$pdo->exec("DELETE FROM users WHERE email LIKE 't-%@example.test'");

echo PHP_EOL . ($fail ? "$fail échec(s) sur $total" : "Tous les tests passent ($total)") . PHP_EOL;
exit($fail ? 1 : 0);
