<?php
declare(strict_types=1);

use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return static function (App $app, array $s, array $config): void {
    $c = $s['ctl'];
    $m = $s['mw'];

    // Public
    $app->get('/login', [$c['auth'], 'showLogin']);
    $app->post('/login', [$c['auth'], 'login']);

    // Vérification technique (Phase 1) : n'expose aucune donnée métier
    $app->get('/health', function ($request, $response) use ($config) {
        try {
            $v = \App\Database\Connection::make($config['db'])->query('SELECT VERSION() AS v')->fetch()['v'];
            // Les versions ne sont divulguées qu'en mode debug (anonyme = information utile à un attaquant).
            $out = ['status' => 'ok'] + ($config['debug'] ? ['php' => PHP_VERSION, 'mysql' => $v] : []);
            $code = 200;
        } catch (Throwable $e) {
            $out = ['status' => 'error', 'message' => $config['debug'] ? $e->getMessage() : 'db unavailable'];
            $code = 500;
        }
        $response->getBody()->write(json_encode($out));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($code);
    });

    // Privé : toute personne connectée
    $app->group('', function (RouteCollectorProxy $g) use ($c) {
        $g->get('/', [$c['dashboard'], 'index']);
        $g->get('/dashboard', [$c['dashboard'], 'index']);
        $g->get('/dashboard/data', [$c['dashboard'], 'data']);
        $g->post('/logout', [$c['auth'], 'logout']);
        $g->get('/profile', [$c['profile'], 'show']);
        $g->post('/profile', [$c['profile'], 'update']);
        $g->post('/profile/password', [$c['profile'], 'password']);
        $g->get('/apartments/{id:[0-9]+}', [$c['apartment'], 'show']); // contrôle d'accès dans le controller
        $g->get('/payments/{id:[0-9]+}', [$c['payment'], 'show']);               // idem (résident : son appartement)
        $g->get('/payments/{id:[0-9]+}/receipt', [$c['payment'], 'receipt']);   // idem
        $g->get('/reports', [$c['report'], 'index']);
        $g->get('/reports/apartment', [$c['report'], 'apartment']); // résident : son relevé uniquement (contrôlé dans le controller)
        $g->get('/cash', [$c['cash'], 'index']); // résident : journal anonymisé, sans détail des paiements
        // Dépenses : consultation pour tous (résident : dépenses payées seulement, contrôlé dans le controller)
        $g->get('/expenses', [$c['expense'], 'index']);
        $g->get('/expenses/{id:[0-9]+}', [$c['expense'], 'show']);
        $g->get('/expenses/{id:[0-9]+}/receipt', [$c['expense'], 'receipt']);
    })->add($m['auth']);

    // Privé : administrateur uniquement
    $app->group('/users', function (RouteCollectorProxy $g) use ($c) {
        $g->get('', [$c['users'], 'index']);
        $g->get('/new', [$c['users'], 'create']);
        $g->post('', [$c['users'], 'store']);
        $g->get('/{id:[0-9]+}/edit', [$c['users'], 'edit']);
        $g->post('/{id:[0-9]+}', [$c['users'], 'update']);
        $g->post('/{id:[0-9]+}/toggle', [$c['users'], 'toggle']);
    })->add($m['admin'])->add($m['auth']);

    // Cotisations et paiements : administrateur uniquement
    $app->group('', function (RouteCollectorProxy $g) use ($c) {
        $g->get('/contributions', [$c['contribution'], 'index']);
        $g->post('/contributions/generate', [$c['contribution'], 'generate']);
        $g->get('/payments', [$c['payment'], 'index']);
        $g->get('/payments/new', [$c['payment'], 'create']);
        $g->post('/payments', [$c['payment'], 'store']);
        $g->post('/payments/{id:[0-9]+}/cancel', [$c['payment'], 'cancel']);
    })->add($m['admin'])->add($m['auth']);

    // Caisse : détail, export, solde initial, rapprochement (admin). Le journal n'a AUCUNE route de modification/suppression.
    $app->group('/cash', function (RouteCollectorProxy $g) use ($c) {
        $g->get('/export', [$c['cash'], 'export']);
        $g->get('/opening', [$c['cash'], 'openingForm']);
        $g->post('/opening', [$c['cash'], 'openingSave']);
        $g->get('/reconciliation', [$c['cash'], 'reconciliation']);
        $g->get('/{id:[0-9]+}', [$c['cash'], 'show']);
    })->add($m['admin'])->add($m['auth']);

    // Sauvegarde téléchargeable (admin, POST + CSRF, journalisée)
    $app->post('/backup/download', [$c['backup'], 'download'])->add($m['admin'])->add($m['auth']);

    // Rapports d'ensemble : administrateur uniquement (ils détaillent les cotisations de chaque appartement)
    $app->group('/reports', function (RouteCollectorProxy $g) use ($c) {
        $g->get('/monthly', [$c['report'], 'monthly']);
        $g->get('/annual', [$c['report'], 'annual']);
    })->add($m['admin'])->add($m['auth']);

    // Dépenses : gestion réservée à l'administrateur
    $app->group('', function (RouteCollectorProxy $g) use ($c) {
        $g->get('/expenses/new', [$c['expense'], 'create']);
        $g->post('/expenses', [$c['expense'], 'store']);
        $g->get('/expenses/{id:[0-9]+}/edit', [$c['expense'], 'edit']);
        $g->post('/expenses/{id:[0-9]+}', [$c['expense'], 'update']);
        $g->post('/expenses/{id:[0-9]+}/pay', [$c['expense'], 'pay']);
        $g->post('/expenses/{id:[0-9]+}/cancel', [$c['expense'], 'cancel']);

        $g->get('/recurring-expenses', [$c['recurring'], 'index']);
        $g->get('/recurring-expenses/new', [$c['recurring'], 'create']);
        $g->post('/recurring-expenses', [$c['recurring'], 'store']);
        $g->get('/recurring-expenses/generate', [$c['recurring'], 'generateForm']);
        $g->post('/recurring-expenses/generate', [$c['recurring'], 'generate']);
        $g->get('/recurring-expenses/{id:[0-9]+}/edit', [$c['recurring'], 'edit']);
        $g->post('/recurring-expenses/{id:[0-9]+}', [$c['recurring'], 'update']);
        $g->post('/recurring-expenses/{id:[0-9]+}/toggle', [$c['recurring'], 'toggle']);
    })->add($m['admin'])->add($m['auth']);

    // Appartements : gestion réservée à l'administrateur (la consultation /apartments/{id} est plus haut)
    $app->group('/apartments', function (RouteCollectorProxy $g) use ($c) {
        $g->get('', [$c['apartment'], 'index']);
        $g->get('/new', [$c['apartment'], 'create']);
        $g->post('', [$c['apartment'], 'store']);
        $g->get('/{id:[0-9]+}/edit', [$c['apartment'], 'edit']);
        $g->post('/{id:[0-9]+}', [$c['apartment'], 'update']);
        $g->post('/{id:[0-9]+}/toggle', [$c['apartment'], 'toggle']);
    })->add($m['admin'])->add($m['auth']);
};
