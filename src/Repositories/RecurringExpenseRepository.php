<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class RecurringExpenseRepository
{
    public function __construct(private PDO $pdo) {}

    public function all(): array
    {
        return $this->pdo->query(
            'SELECT r.*, c.name AS category_name, c.type AS category_type
             FROM recurring_expenses r JOIN expense_categories c ON c.id = r.category_id
             ORDER BY r.is_active DESC, r.label'
        )->fetchAll();
    }

    public function allActive(): array
    {
        return $this->pdo->query(
            'SELECT r.*, c.name AS category_name FROM recurring_expenses r JOIN expense_categories c ON c.id = r.category_id
             WHERE r.is_active = 1 ORDER BY r.label'
        )->fetchAll();
    }

    public function find(int $id): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM recurring_expenses WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    public function create(array $d): int
    {
        $this->pdo->prepare(
            'INSERT INTO recurring_expenses (category_id, label, amount, frequency, start_date, end_date, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$d['category_id'], $d['label'], $d['amount'], $d['frequency'], $d['start_date'], $d['end_date'], $d['is_active']]);
        return (int)$this->pdo->lastInsertId();
    }

    public function update(int $id, array $d): void
    {
        $this->pdo->prepare(
            'UPDATE recurring_expenses SET category_id = ?, label = ?, amount = ?, frequency = ?, start_date = ?, end_date = ?, is_active = ?
             WHERE id = ?'
        )->execute([$d['category_id'], $d['label'], $d['amount'], $d['frequency'], $d['start_date'], $d['end_date'], $d['is_active'], $id]);
    }

    public function setActive(int $id, bool $active): void
    {
        $this->pdo->prepare('UPDATE recurring_expenses SET is_active = ? WHERE id = ?')->execute([(int)$active, $id]);
    }
}
