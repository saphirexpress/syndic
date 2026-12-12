<?php
declare(strict_types=1);

// Toute la configuration vient de variables d'environnement (.env ou serveur).
$env = static fn(string $k, $d = null) => $_ENV[$k] ?? (getenv($k) !== false ? getenv($k) : $d);

return [
    'env'   => $env('APP_ENV', 'production'),
    'debug' => filter_var($env('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN),
    // Production derrière HTTPS : redirige HTTP → HTTPS et envoie HSTS.
    'force_https' => filter_var($env('APP_FORCE_HTTPS', false), FILTER_VALIDATE_BOOLEAN),
    // Reverse proxys de confiance (IP ou CIDR, séparés par des virgules) dont on croit X-Forwarded-For.
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string)$env('TRUSTED_PROXIES', ''))))),
    'db' => [
        'host'     => $env('DB_HOST', '127.0.0.1'),
        'port'     => (int)$env('DB_PORT', 3306),
        'database' => $env('DB_DATABASE', 'syndic_db'),
        'username' => $env('DB_USERNAME', 'root'),
        'password' => $env('DB_PASSWORD', ''),
        'charset'  => 'utf8mb4',
    ],
    'session' => [
        'idle_minutes'     => (int)$env('SESSION_IDLE_MINUTES', 30),
        'absolute_minutes' => (int)$env('SESSION_ABSOLUTE_MINUTES', 480),
    ],
    'paths' => [
        'templates' => dirname(__DIR__) . '/templates',
        'cache'     => dirname(__DIR__) . '/storage/cache',
        // Justificatifs : toujours hors de public/. Surchargeable (volume persistant en production).
        'receipts'  => $env('RECEIPTS_DIR', dirname(__DIR__) . '/storage/receipts'),
    ],
];
