<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class LoginAttemptRepository
{
    public function __construct(private PDO $pdo) {}

    public function recordFailure(string $email, string $ip): void
    {
        $this->pdo->prepare('INSERT INTO login_attempts (email, ip) VALUES (?, ?)')->execute([$email, $ip]);
        $this->pdo->exec('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');
    }

    public function countByEmail(string $email, int $windowSeconds): int
    {
        $s = $this->pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at > (NOW() - INTERVAL ? SECOND)');
        $s->execute([$email, $windowSeconds]);
        return (int)$s->fetchColumn();
    }

    public function countByIp(string $ip, int $windowSeconds): int
    {
        $s = $this->pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > (NOW() - INTERVAL ? SECOND)');
        $s->execute([$ip, $windowSeconds]);
        return (int)$s->fetchColumn();
    }

    public function clearForEmail(string $email): void
    {
        $this->pdo->prepare('DELETE FROM login_attempts WHERE email = ?')->execute([$email]);
    }
}
