<?php
declare(strict_types=1);

// Usage : ADMIN_PASSWORD='...' php bin/create-admin.php email@exemple.ma Prénom Nom
// (si ADMIN_PASSWORD est absent, le mot de passe est demandé sur l'entrée standard)
$ctx = require __DIR__ . '/bootstrap.php';

[, $email, $first, $last] = $argv + [null, null, null, null];
if (!$email || !$first || !$last) {
    fwrite(STDERR, "Usage : php bin/create-admin.php <email> <prénom> <nom>\n");
    exit(2);
}
$pass = getenv('ADMIN_PASSWORD') ?: '';
if ($pass === '') {
    fwrite(STDOUT, 'Mot de passe : ');
    $pass = trim((string)fgets(STDIN));
}
$email = mb_strtolower(trim($email));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Email invalide.\n"); exit(1); }
if ($err = App\Services\PasswordPolicy::check($pass)) { fwrite(STDERR, $err . "\n"); exit(1); }

$users = new App\Repositories\UserRepository($ctx['pdo']);
if ($users->emailExists($email)) { fwrite(STDERR, "Cet email existe déjà.\n"); exit(1); }

$id = $users->create([
    'apartment_id' => null, 'first_name' => $first, 'last_name' => $last, 'email' => $email,
    'phone' => null, 'password' => password_hash($pass, PASSWORD_DEFAULT), 'role' => 'admin', 'is_active' => 1,
]);
(new App\Repositories\AuditLogRepository($ctx['pdo']))->log($id, 'user_created', 'user', $id, ['via' => 'cli']);
echo "Administrateur créé (id $id).\n";
