<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\AuditLogRepository;
use App\Repositories\LoginAttemptRepository;
use App\Repositories\UserRepository;
use App\Support\Session;

final class AuthService
{
    public const MAX_FAILURES_PER_EMAIL = 5;
    public const MAX_FAILURES_PER_IP    = 20;
    public const WINDOW_SECONDS         = 900; // 15 minutes

    // Hash factice : évite de révéler (par le temps de réponse) si l'email existe.
    private const DUMMY_HASH = '$2y$10$/WLTA6dBdIIq0ilYdBz7NuPNZsyqoyHHsg3TeX8NkaLcGl5yjH19K';

    public function __construct(
        private UserRepository $users,
        private LoginAttemptRepository $attempts,
        private AuditLogRepository $audit,
        private Session $session,
    ) {}

    /** @return array{ok:bool,error?:string} */
    public function login(string $email, string $password, string $ip): array
    {
        $email = mb_strtolower(trim($email));

        if ($this->attempts->countByEmail($email, self::WINDOW_SECONDS) >= self::MAX_FAILURES_PER_EMAIL
            || $this->attempts->countByIp($ip, self::WINDOW_SECONDS) >= self::MAX_FAILURES_PER_IP) {
            return ['ok' => false, 'error' => 'Trop de tentatives échouées. Réessayez dans 15 minutes.'];
        }

        $user  = $this->users->findByEmail($email);
        $valid = password_verify($password, $user['password'] ?? self::DUMMY_HASH);

        if (!$user || !$valid || !(int)$user['is_active']) {
            $this->attempts->recordFailure($email, $ip);
            $this->audit->log($user ? (int)$user['id'] : null, 'login_failed', 'user', $user ? (int)$user['id'] : null, ['email' => $email, 'ip' => $ip]);
            return ['ok' => false, 'error' => 'Email ou mot de passe incorrect.'];
        }

        if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
            $this->users->updatePassword((int)$user['id'], password_hash($password, PASSWORD_DEFAULT));
        }
        $this->attempts->clearForEmail($email);
        $this->session->login((int)$user['id']);
        $this->audit->log((int)$user['id'], 'login', 'user', (int)$user['id'], ['ip' => $ip]);
        return ['ok' => true];
    }

    public function logout(?int $userId): void
    {
        if ($userId !== null) {
            $this->audit->log($userId, 'logout', 'user', $userId);
        }
        $this->session->destroy();
    }

    /** @return string|null message d'erreur */
    public function changePassword(array $user, string $current, string $new, string $confirm): ?string
    {
        $row = $this->users->find((int)$user['id']);
        if (!$row || !password_verify($current, $row['password'])) {
            return 'Le mot de passe actuel est incorrect.';
        }
        if ($new !== $confirm) {
            return 'La confirmation ne correspond pas au nouveau mot de passe.';
        }
        if ($err = PasswordPolicy::check($new)) {
            return $err;
        }
        $this->users->updatePassword((int)$user['id'], password_hash($new, PASSWORD_DEFAULT));
        $this->session->regenerate();
        $this->audit->log((int)$user['id'], 'password_changed', 'user', (int)$user['id']);
        return null;
    }
}
