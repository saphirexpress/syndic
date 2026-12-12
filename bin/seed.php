<?php
declare(strict_types=1);

// Usage : php bin/seed.php
// Catégories + paramètres toujours ; appartements de démo uniquement si APP_ENV = local|testing.
$ctx    = require __DIR__ . '/bootstrap.php';
$seeder = new App\Database\Seeder($ctx['pdo']);

$seeder->seedReference();
echo "Catégories de dépenses et paramètres : OK" . PHP_EOL;

$env = $ctx['config']['env'];
if (in_array($env, ['local', 'testing'], true)) {
    $n = $seeder->seedDemo();
    echo "Appartements de démonstration : $n créé(s) (APP_ENV=$env)" . PHP_EOL;
} else {
    echo "Appartements de démonstration ignorés (APP_ENV=$env)" . PHP_EOL;
}
