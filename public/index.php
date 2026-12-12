<?php
declare(strict_types=1);

use App\Support\ErrorResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpException;
use Slim\Factory\AppFactory;
use Slim\Views\TwigMiddleware;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
if (is_file($root . '/.env')) {
    // safeLoad : n'écrase pas les variables déjà définies par Docker / l'hébergeur
    Dotenv\Dotenv::createImmutable($root)->safeLoad();
}
$config = require $root . '/config/app.php';

// Production : jamais d'erreur PHP affichée au visiteur (elles vont dans le journal du serveur).
if (!$config['debug']) {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}

$s   = (require $root . '/config/services.php')($config);
$app = AppFactory::create();

// Les middlewares s'exécutent dans l'ordre inverse de leur ajout :
// En-têtes de sécurité → Erreurs → Session → Routing → Body → CSRF → (routes : Auth, Role)
$app->add($s['mw']['csrf']);
$app->addBodyParsingMiddleware();
$app->addRoutingMiddleware();
$app->add(TwigMiddleware::create($app, $s['twig']));
$app->add($s['mw']['session']);

$errors = $app->addErrorMiddleware($config['debug'], true, true);
$pages  = new ErrorResponder($s['twig'], $app->getResponseFactory());
// true = sous-classes comprises (HttpNotFoundException, HttpForbiddenException…) : sans cela le gabarit n'était jamais utilisé.
$errors->setErrorHandler(HttpException::class,
    fn(ServerRequestInterface $req, Throwable $e): ResponseInterface => $pages->http($e), true);
if (!$config['debug']) {
    // Production : page générique + détail dans le journal du serveur uniquement. En debug, Slim affiche la trace.
    $errors->setDefaultErrorHandler(fn(ServerRequestInterface $req, Throwable $e): ResponseInterface => $pages->unexpected($e));
}

// Ajouté en dernier = le plus externe : les en-têtes (et la redirection HTTPS) couvrent aussi les pages d'erreur.
$app->add($s['mw']['security']);

(require $root . '/config/routes.php')($app, $s, $config);

$app->run();
