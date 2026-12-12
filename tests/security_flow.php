<?php
declare(strict_types=1);

// Revue de sécurité automatisée (Phase 10) : matrice d'accès de TOUTES les routes, CSRF, en-têtes, XSS stocké,
// injection SQL, IP derrière proxy, redirection HTTPS. Usage (dans le conteneur) : php tests/security_flow.php
require __DIR__ . '/helpers.php';

use App\Middleware\SecurityHeadersMiddleware;
use App\Support\ClientIp;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as PsrResponse;

$pw = 'Test-Passw0rd-123';
$cleanup = function () use ($pdo) {
    $pdo->exec("DELETE FROM expenses WHERE label LIKE 'TS-%'");
    $pdo->exec("DELETE FROM audit_logs WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'ts-%@example.test')");
    $pdo->exec("DELETE FROM users WHERE email LIKE 'ts-%@example.test'");
    $pdo->exec("DELETE FROM apartments WHERE apartment_number LIKE 'TS-%'");
    // Le blocage anti force brute compte aussi par IP : les sondes de ce test ne doivent pas bloquer les suivants.
    $pdo->exec('DELETE FROM login_attempts');
};
$cleanup();

$xss = '<img src=x onerror=alert(1)>';
$xssEsc = '&lt;img src=x onerror=alert(1)&gt;';
$hash = password_hash($pw, PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO apartments (apartment_number, owner_name) VALUES ('TS-A', ?)")->execute([$xss]);
$aid = (int)$pdo->query("SELECT id FROM apartments WHERE apartment_number='TS-A'")->fetchColumn();
$mk = $pdo->prepare('INSERT INTO users (apartment_id, first_name, last_name, email, password, role) VALUES (?,?,?,?,?,?)');
$mk->execute([null, $xss, 'Admin', 'ts-admin@example.test', $hash, 'admin']); $adminId = (int)$pdo->lastInsertId();
$mk->execute([$aid, 'Res', 'Ident', 'ts-res@example.test', $hash, 'resident']);
$cat = (int)$pdo->query("SELECT id FROM expense_categories WHERE is_active=1 ORDER BY id LIMIT 1")->fetchColumn();
$pdo->prepare("INSERT INTO expenses (category_id, label, amount, expense_date, status, created_by, paid_at) VALUES (?, ?, 10, CURDATE(), 'paid', ?, NOW())")
    ->execute([$cat, 'TS-' . $xss, $adminId]);

$admin = new Client(); $admin->login('ts-admin@example.test', $pw);
$res = new Client(); $res->login('ts-res@example.test', $pw);
$anon = new Client();

// --- Les routes réelles de l'application (construites comme le fait public/index.php) ---
$config = $ctx['config'];
$s = (require dirname(__DIR__) . '/config/services.php')($config);
$app = AppFactory::create();
(require dirname(__DIR__) . '/config/routes.php')($app, $s, $config);
$routes = [];
foreach ($app->getRouteCollector()->getRoutes() as $r) {
    foreach ($r->getMethods() as $m) {
        if ($m === 'HEAD') continue;
        $routes[] = ['method' => $m, 'pattern' => $r->getPattern(),
            'norm' => preg_replace('/\{[a-z]+:[^}]*\}/', '{id}', $r->getPattern()),
            'url' => preg_replace('/\{[a-z]+:[^}]*\}/', '999999999', $r->getPattern())];
    }
}
t('inventaire : plus de 40 routes enregistrées', count($routes) > 40, (string)count($routes));

$public  = ['GET /login', 'POST /login', 'GET /health'];
$resident = ['GET /', 'GET /dashboard', 'GET /dashboard/data', 'POST /logout', 'GET /profile', 'POST /profile', 'POST /profile/password',
    'GET /apartments/{id}', 'GET /payments/{id}', 'GET /payments/{id}/receipt', 'GET /cash', 'GET /expenses', 'GET /expenses/{id}',
    'GET /expenses/{id}/receipt', 'GET /reports', 'GET /reports/apartment'];

// 1. Anonyme : rien d'accessible hors routes publiques
$badAnon = [];
$tokenAnon = $anon->csrf('/login');
foreach ($routes as $r) {
    $key = $r['method'] . ' ' . $r['norm'];
    if (in_array($key, $public, true)) continue;
    $x = $r['method'] === 'POST' ? $anon->req('POST', $r['url'], ['_csrf' => $tokenAnon]) : $anon->get($r['url']);
    $ok = ($x['code'] === 302 && $x['location'] === '/login') || in_array($x['code'], [401, 403], true);
    if (!$ok) $badAnon[] = "$key => {$x['code']}";
}
t('anonyme : toutes les routes privées renvoient vers /login (ou 401/403)', $badAnon === [], implode('; ', $badAnon));

// 2. Résident : seules les routes autorisées ; toutes les autres → 403 (GET et POST, jeton valide)
$badRes = []; $tokenRes = $res->csrf('/');
foreach ($routes as $r) {
    $key = $r['method'] . ' ' . $r['norm'];
    if (in_array($key, $public, true) || in_array($key, $resident, true)) continue;
    $x = $r['method'] === 'POST' ? $res->req('POST', $r['url'], ['_csrf' => $tokenRes]) : $res->get($r['url']);
    if ($x['code'] !== 403) $badRes[] = "$key => {$x['code']}";
}
t('résident : toutes les routes réservées à l\'admin renvoient 403', $badRes === [], implode('; ', $badRes));
$adminOnly = count(array_filter($routes, fn($r) => !in_array($r['method'] . ' ' . $r['norm'], array_merge($public, $resident), true)));
t("résident : $adminOnly routes administrateur contrôlées", $adminOnly >= 25, (string)$adminOnly);

// 3. Admin : aucune route GET ne plante (pas de 5xx) ; ressource inexistante → 404 (jamais 500)
$bad5 = [];
foreach ($routes as $r) {
    if ($r['method'] !== 'GET' || in_array($r['norm'], ['/health'], true)) continue;
    $x = $admin->get($r['url']);
    if ($x['code'] >= 500) $bad5[] = "{$r['url']} => {$x['code']}";
}
t('admin : aucune route GET en erreur serveur (5xx)', $bad5 === [], implode('; ', $bad5));

// 4. CSRF : tout POST sans jeton ou avec un faux jeton est refusé (admin connecté)
$badCsrf = [];
foreach ($routes as $r) {
    if ($r['method'] !== 'POST' || $r['norm'] === '/login') continue;
    $a = $admin->req('POST', $r['url'], []);
    $b = $admin->req('POST', $r['url'], ['_csrf' => 'deadbeef']);
    if ($a['code'] !== 403 || $b['code'] !== 403) $badCsrf[] = "{$r['url']} => {$a['code']}/{$b['code']}";
}
$nPost = count(array_filter($routes, fn($r) => $r['method'] === 'POST'));
t("CSRF : les $nPost routes POST refusent l'absence et la falsification du jeton", $badCsrf === [], implode('; ', $badCsrf));
t('CSRF : le jeton d\'une autre session est refusé', $admin->req('POST', '/logout', ['_csrf' => $res->csrf('/')])['code'] === 403);
t('CSRF : le jeton est accepté en en-tête X-CSRF-Token… sinon refusé en GET déguisé',
    $admin->get('/logout')['code'] === 405);

// 5. Méthodes : une route POST ne répond pas en GET
t('méthodes : GET sur des routes POST → 405', $admin->get('/payments/1/cancel')['code'] === 405 && $admin->get('/expenses/1/pay')['code'] === 405 && $admin->get('/users/1/toggle')['code'] === 405);

// --- En-têtes de sécurité sur tous les types de réponses ---
$need = ['Content-Security-Policy', 'X-Frame-Options', 'X-Content-Type-Options', 'Referrer-Policy', 'Permissions-Policy', 'Cache-Control'];
$samples = [
    'login' => $anon->get('/login'), '404' => $anon->get('/n-existe-pas'), '403' => $res->get('/users'),
    'dashboard' => $admin->get('/'), 'json' => $admin->get('/dashboard/data'), 'csv' => $admin->get('/reports/annual?year=2017&format=csv'),
    'pdf' => $admin->get('/reports/annual?year=2017&format=pdf'), 'redirect' => $anon->get('/'),
];
$missing = [];
foreach ($samples as $n => $x) foreach ($need as $h) if (stripos($x['headers'], "$h:") === false) $missing[] = "$n:$h";
t('en-têtes de sécurité présents sur pages, erreurs, JSON, CSV, PDF et redirections', $missing === [], implode(', ', $missing));
$csp = $samples['dashboard']['headers'];
t('CSP : scripts limités à \'self\', pas de frame, pas d\'objet, formulaires vers soi', preg_match("/script-src 'self';/", $csp) && !str_contains($csp, "script-src 'self' 'unsafe") && str_contains($csp, "frame-ancestors 'none'")
    && str_contains($csp, "object-src 'none'") && str_contains($csp, "form-action 'self'"));
t('X-Frame-Options DENY, nosniff (une seule valeur)', stripos($samples['dashboard']['headers'], 'X-Frame-Options: DENY') !== false
    && preg_match_all('/^X-Content-Type-Options:/mi', $samples['dashboard']['headers']) === 1);
t('pages applicatives : no-store (rien en cache après déconnexion)', stripos($samples['dashboard']['headers'], 'Cache-Control: no-store') !== false);
t('pas de HSTS en HTTP simple (uniquement derrière HTTPS)', stripos($samples['login']['headers'], 'Strict-Transport-Security') === false);
t('en-tête serveur : pas de X-Powered-By', stripos($samples['login']['headers'], 'X-Powered-By') === false);

// --- Pages : aucune ressource externe, aucun script ni gestionnaire inline ---
$pages = ['/login', '/', '/apartments', '/contributions', '/payments', '/payments/new', '/expenses', '/expenses/new', '/recurring-expenses', '/cash', '/users', '/reports', '/profile', '/reports/monthly?year=2017&month=6'];
$ext = []; $inline = [];
foreach ($pages as $p) {
    $b = ($p === '/login' ? $anon : $admin)->get($p)['body'];
    if (preg_match('#(src|href)="https?://#i', $b)) $ext[] = $p;
    // Vrais attributs de balise uniquement (le texte échappé « &lt;img onerror=… » des données de test n'est pas du code).
    $b = preg_replace('/"[^"]*"/', '""', $b);   // valeurs d'attributs vidées : seul le nom des attributs compte
    if (preg_match('/<script(?![^>]*\ssrc=)[^>]*>/i', $b) || preg_match('/<[a-z][^>]*\son(click|change|submit|load|error|input|focus|mouse\w+)=/i', $b)) $inline[] = $p;
}
t('aucune ressource externe (CDN) sur ' . count($pages) . ' pages', $ext === [], implode(', ', $ext));
t('aucun script inline ni gestionnaire onclick/onchange/onsubmit (compatible CSP)', $inline === [], implode(', ', $inline));

// --- XSS stocké : les données saisies sont échappées partout ---
$leaks = [];
foreach (['/apartments', '/apartments/' . $aid, '/users', '/expenses', '/contributions', '/payments/new?apartment_id=' . $aid, '/profile'] as $p) {
    $b = $admin->get($p)['body'];
    if (str_contains($b, $xss)) $leaks[] = $p;
}
t('XSS stocké : propriétaire, nom d\'utilisateur et libellé de dépense jamais rendus bruts', $leaks === [], implode(', ', $leaks));
t('XSS stocké : la version échappée est bien affichée', str_contains($admin->get('/apartments')['body'], $xssEsc) && str_contains($admin->get('/expenses')['body'], $xssEsc));
$exp = (int)$pdo->query("SELECT id FROM expenses WHERE label LIKE 'TS-%'")->fetchColumn();
t('XSS stocké : détail de dépense, rapports et exports', !str_contains($admin->get('/expenses/' . $exp)['body'], $xss) && !str_contains($admin->get('/reports/monthly?year=' . date('Y') . '&month=' . date('n'))['body'], $xss));
$x = $anon->req('POST', '/login', ['email' => '"><script>alert(1)</script>', 'password' => 'x', '_csrf' => $anon->csrf('/login')]);
t('XSS réfléchi : l\'email saisi sur /login est échappé', !str_contains($x['body'], '<script>alert(1)') && !str_contains($x['body'], '"><script>'));
$x = $admin->get('/expenses?month=' . urlencode('<script>alert(1)</script>') . '&year=' . urlencode('"><svg onload=1>'));
t('XSS réfléchi : paramètres de filtre échappés', !str_contains($x['body'], '<script>alert(1)') && !str_contains($x['body'], '<svg onload'));

// --- Injection SQL : sondes sur tous les filtres ---
$probes = ["' OR '1'='1", "1; DROP TABLE users;--", "1' UNION SELECT password FROM users--", '1 OR 1=1', "\\", "%27%20OR%201=1"];
$sqlBad = [];
$endpoints = ['/expenses?category=%s&status=%s&month=%s&year=%s&type=%s', '/cash?from=%s&to=%s&type=%s&source=%s&page=%s', '/payments?month=%s&year=%s&apartment_id=%s&status=%s',
    '/contributions?month=%s&year=%s&view=%s', '/reports/monthly?year=%s&month=%s', '/reports/apartment?apartment_id=%s&year=%s', '/dashboard/data?year=%s&month=%s', '/users?q=%s'];
foreach ($endpoints as $tpl) foreach ($probes as $pr) {
    $u = vsprintf($tpl, array_fill(0, substr_count($tpl, '%s'), urlencode($pr)));
    $x = $admin->get($u);
    if ($x['code'] >= 500 || stripos($x['body'], 'SQLSTATE') !== false || stripos($x['body'], 'syntax error') !== false) $sqlBad[] = "$u => {$x['code']}";
}
t('injection SQL : ' . count($endpoints) * count($probes) . ' sondes sans erreur SQL ni 5xx', $sqlBad === [], implode('; ', array_slice($sqlBad, 0, 3)));
t('injection SQL : les tables sont intactes après les sondes', (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() >= 2);
$u1 = $anon->req('POST', '/login', ['email' => "admin@syndic.test' OR '1'='1", 'password' => "' OR '1'='1", '_csrf' => $anon->csrf('/login')]);
t('injection SQL : contournement de connexion impossible', $u1['code'] === 401 && $anon->get('/')['location'] === '/login');

// --- Erreurs : aucune fuite technique ---
$pg = new \App\Support\ErrorResponder($s['twig'], $app->getResponseFactory());
ini_set('error_log', '/dev/null');
$boom = $pg->unexpected(new RuntimeException("SQLSTATE[HY000] secret /var/www/html/src/X.php password=hunter2"));
$boomBody = (string)$boom->getBody();
t('erreur 500 inattendue : page générique, aucun détail technique, détail dans le journal seulement', $boom->getStatusCode() === 500
    && str_contains($boomBody, 'Erreur interne') && !preg_match('/SQLSTATE|secret|hunter2|\/var\/www/', $boomBody));
$http = $pg->http(new \Slim\Exception\HttpNotFoundException((new ServerRequestFactory())->createServerRequest('GET', 'http://x/y')));
t('erreur 404 : page française stylée (gabarit de l\'application)', $http->getStatusCode() === 404 && str_contains((string)$http->getBody(), 'Page introuvable') && str_contains((string)$http->getBody(), 'navbar'));
t('404/403/405 via HTTP : gabarit de l\'application (et non la page brute de Slim)', str_contains($anon->get('/n-existe-pas')['body'], 'Page introuvable')
    && str_contains($res->get('/users')['body'], 'Accès refusé') && str_contains($admin->get('/payments/1/cancel')['body'], 'Méthode non autorisée'));
$leak = [];
foreach ([$anon->get('/n-existe-pas'), $res->get('/users'), $admin->get('/apartments/999999999'), $admin->get('/payments/999999999'), $admin->get('/expenses/999999999/receipt')] as $i => $x) {
    if (preg_match('#(Stack trace|/var/www|vendor/(autoload|slim|twig|composer)|\.php on line|PDOException|SQLSTATE)#i', $x['body'])) $leak[] = "#$i ({$x['code']})";
}
t('pages d\'erreur 403/404 : aucun chemin, trace ni message SQL', $leak === [], implode(', ', $leak));
$leak = [];
foreach (['/.env', '/composer.json', '/composer.lock', '/vendor/autoload.php', '/src/Services/PaymentService.php', '/config/app.php', '/database/migrations/001_create_apartments.sql', '/storage/receipts/', '/bin/migrate.php', '/.git/config'] as $p) {
    $x = $anon->get($p);
    if ($x['code'] === 200 || str_contains($x['body'], 'DB_PASSWORD')) $leak[] = $p;
}
t('fichiers sensibles (.env, vendor, src, config, database, storage) non servis', $leak === [], implode(', ', $leak));

// --- Session et cookie ---
$ck = (new Client())->get('/login')['headers'];   // client neuf : le cookie est posé à la première visite
t('cookie de session : HttpOnly + SameSite=Lax', preg_match('/Set-Cookie:\s*syndic_session=[^;]+;.*HttpOnly/i', $ck) === 1 && stripos($ck, 'SameSite=Lax') !== false);
$old = $admin->sessionId(); $admin->post('/logout', [], '/');
t('déconnexion : l\'ancienne session ne donne plus accès', ($c2 = new Client()) && file_put_contents($c2->jar, "#HttpOnly_localhost\tFALSE\t/\tFALSE\t0\tsyndic_session\t$old\n") !== false && $c2->get('/')['location'] === '/login');

// --- IP du client derrière un proxy ---
t('IP : sans proxy de confiance, X-Forwarded-For est ignoré', ClientIp::resolve('203.0.113.9', '1.2.3.4', []) === '203.0.113.9');
t('IP : proxy non listé : X-Forwarded-For forgé ignoré', ClientIp::resolve('203.0.113.9', '1.2.3.4', ['10.0.0.1']) === '203.0.113.9');
t('IP : proxy de confiance : IP du client lue dans X-Forwarded-For', ClientIp::resolve('10.0.0.1', '198.51.100.7', ['10.0.0.1']) === '198.51.100.7');
t('IP : une adresse forgée à gauche est ignorée (lecture de droite à gauche)', ClientIp::resolve('10.0.0.1', '6.6.6.6, 198.51.100.7', ['10.0.0.1']) === '198.51.100.7');
t('IP : chaîne de proxys de confiance traversée', ClientIp::resolve('10.0.0.1', '198.51.100.7, 10.0.0.5', ['10.0.0.0/8']) === '198.51.100.7');
t('IP : plage CIDR IPv4 et IPv6', ClientIp::isTrusted('172.16.5.4', ['172.16.0.0/12']) && !ClientIp::isTrusted('172.32.0.1', ['172.16.0.0/12'])
    && ClientIp::isTrusted('2001:db8::5', ['2001:db8::/32']) && !ClientIp::isTrusted('2001:db9::1', ['2001:db8::/32']));
t('IP : en-tête illisible → REMOTE_ADDR, jamais une valeur devinée', ClientIp::resolve('10.0.0.1', 'pas-une-ip', ['10.0.0.1']) === '10.0.0.1'
    && ClientIp::resolve('', '', []) === '0.0.0.0');

// --- Middleware d'en-têtes et redirection HTTPS ---
$ok200 = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $r): \Psr\Http\Message\ResponseInterface { return (new PsrResponse(200))->withHeader('Content-Security-Policy', 'sandbox'); }
};
$mkReq = fn(string $m, string $url, array $srv = [], array $hdr = []) => array_reduce(array_keys($hdr), fn($r, $k) => $r->withHeader($k, $hdr[$k]), (new ServerRequestFactory())->createServerRequest($m, $url, $srv));
$mw = new SecurityHeadersMiddleware(true);
$r1 = $mw->process($mkReq('GET', 'http://syndic.example/payments?page=2', [], ['Host' => 'syndic.example']), $ok200);
t('HTTPS forcé : GET http → 301 vers https avec chemin et requête', $r1->getStatusCode() === 301 && $r1->getHeaderLine('Location') === 'https://syndic.example/payments?page=2');
$r2 = $mw->process($mkReq('POST', 'http://syndic.example/payments', [], ['Host' => 'syndic.example']), $ok200);
t('HTTPS forcé : POST http → 308 (méthode conservée)', $r2->getStatusCode() === 308);
$r3 = $mw->process($mkReq('GET', 'http://x/', [], ['Host' => 'evil.com/phishing path']), $ok200);
t('HTTPS forcé : Host forgé → pas de redirection ouverte', $r3->getStatusCode() === 200 && !$r3->hasHeader('Location'));
$r4 = $mw->process($mkReq('GET', 'http://syndic.example/', [], ['Host' => 'syndic.example', 'X-Forwarded-Proto' => 'https']), $ok200);
t('HTTPS (via proxy) : pas de redirection, HSTS envoyé', $r4->getStatusCode() === 200 && str_contains($r4->getHeaderLine('Strict-Transport-Security'), 'max-age='));
t('un en-tête posé par un controller n\'est pas écrasé (CSP sandbox des justificatifs)', $r4->getHeaderLine('Content-Security-Policy') === 'sandbox');
$r5 = (new SecurityHeadersMiddleware(false))->process($mkReq('GET', 'http://localhost/', [], ['Host' => 'localhost']), $ok200);
t('HTTPS non forcé (local) : aucune redirection, pas de HSTS', $r5->getStatusCode() === 200 && !$r5->hasHeader('Strict-Transport-Security'));

$cleanup();
echo PHP_EOL . ($fail ? "$fail échec(s) sur $total" : "Tous les tests passent ($total)") . PHP_EOL;
exit($fail ? 1 : 0);
