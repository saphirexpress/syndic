<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

/** Journal financier : insertion uniquement (les écritures sont immuables). */
final class TransactionRepository
{
    public function __construct(private PDO $pdo) {}

    public function insert(string $type, string $sourceType, ?int $sourceId, string $label, string $amount, string $date, int $createdBy): int
    {
        $this->pdo->prepare(
            'INSERT INTO transactions (transaction_type, source_type, source_id, label, amount, transaction_date, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$type, $sourceType, $sourceId, $label, $amount, $date, $createdBy]);
        return (int)$this->pdo->lastInsertId();
    }

    public function findBySource(string $type, string $sourceType, int $sourceId): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM transactions WHERE transaction_type = ? AND source_type = ? AND source_id = ?');
        $s->execute([$type, $sourceType, $sourceId]);
        return $s->fetch() ?: null;
    }
}
