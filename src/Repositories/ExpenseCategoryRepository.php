<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ExpenseCategoryRepository
{
    public function __construct(private PDO $pdo) {}

    public function allActive(): array
    {
        return $this->pdo->query('SELECT id, name, type FROM expense_categories WHERE is_active = 1 ORDER BY type, name')->fetchAll();
    }

    public function all(): array
    {
        return $this->pdo->query('SELECT id, name, type FROM expense_categories ORDER BY type, name')->fetchAll();
    }

    public function find(int $id): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM expense_categories WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }
}
