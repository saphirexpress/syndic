<?php
declare(strict_types=1);

// Usage : php bin/migrate.php
$ctx = require __DIR__ . '/bootstrap.php';

try {
    $done = (new App\Database\Migrator($ctx['pdo'], $ctx['root'] . '/database/migrations'))->run();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}

if (!$done) {
    echo "Base de données à jour : aucune migration à appliquer." . PHP_EOL;
    exit(0);
}
foreach ($done as $v) {
    echo "Migration appliquée : $v" . PHP_EOL;
}
