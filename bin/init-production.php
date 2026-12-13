<?php
declare(strict_types=1);

// Démarrage idempotent (à lancer avant le serveur) : migrations, données de référence,
// et premier administrateur UNIQUEMENT s'il n'y en a aucun (ADMIN_EMAIL / ADMIN_PASSWORD / ADMIN_FIRST_NAME / ADMIN_LAST_NAME).
$ctx = require __DIR__ . '/bootstrap.php';
$pdo = $ctx['pdo'];

try {
    foreach ((new App\Database\Migrator($pdo, $ctx['root'] . '/database/migrations'))->run() as $v) {
        echo "Migration appliquée : $v\n";
    }
    (new App\Database\Seeder($pdo))->seedReference();

    $hasAdmin = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn() > 0;
    $email = mb_strtolower(trim((string)getenv('ADMIN_EMAIL')));
    $pass  = (string)getenv('ADMIN_PASSWORD');
    if (!$hasAdmin && $email !== '' && $pass !== '') {
        $err = App\Services\PasswordPolicy::check($pass);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $err) {
            throw new RuntimeException('ADMIN_EMAIL / ADMIN_PASSWORD invalides : ' . ($err ?: 'email'));
        }
        $users = new App\Repositories\UserRepository($pdo);
        $id = $users->create([
            'apartment_id' => null,
            'first_name' => getenv('ADMIN_FIRST_NAME') ?: 'Admin', 'last_name' => getenv('ADMIN_LAST_NAME') ?: 'Syndic',
            'email' => $email, 'phone' => null, 'password' => password_hash($pass, PASSWORD_DEFAULT),
            'role' => 'admin', 'is_active' => 1,
        ]);
        (new App\Repositories\AuditLogRepository($pdo))->log($id, 'user_created', 'user', $id, ['via' => 'init']);
        echo "Premier administrateur créé.\n";
    } elseif (!$hasAdmin) {
        echo "ATTENTION : aucun administrateur (définir ADMIN_EMAIL et ADMIN_PASSWORD).\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Init échouée : ' . $e->getMessage() . "\n");
    exit(1);
}
