<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class SettingRepository
{
    public function __construct(private PDO $pdo) {}

    public function get(string $key, ?string $default = null): ?string
    {
        $s = $this->pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $s->execute([$key]);
        $v = $s->fetchColumn();
        return $v === false || $v === null ? $default : (string)$v;
    }
}
