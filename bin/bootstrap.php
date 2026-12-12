<?php
declare(strict_types=1);

// Amorçage commun aux scripts CLI : autoload, .env, config, connexion PDO.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

if (is_file($root . '/.env')) {
    Dotenv\Dotenv::createImmutable($root)->safeLoad();
}
$config = require $root . '/config/app.php';

return [
    'root'   => $root,
    'config' => $config,
    'pdo'    => App\Database\Connection::make($config['db']),
];
