<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class PaymentRepository
{
    public function __construct(private PDO $pdo) {}

    public function insert(string $tmpRef, string $date, string $amount, string $method, int $apartmentId, ?string $notes, int $createdBy): int
    {
        $this->pdo->prepare(
            'INSERT INTO payments (payment_reference, payment_date, amount, payment_method, apartment_id, notes, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$tmpRef, $date, $amount, $method, $apartmentId, $notes, $createdBy]);
        return (int)$this->pdo->lastInsertId();
    }

    public function setReference(int $id, string $ref): void
    {
        $this->pdo->prepare('UPDATE payments SET payment_reference = ? WHERE id = ?')->execute([$ref, $id]);
    }

    public function insertAllocation(int $paymentId, int $contributionId, string $amount): void
    {
        $this->pdo->prepare('INSERT INTO payment_allocations (payment_id, contribution_id, allocated_amount) VALUES (?, ?, ?)')
            ->execute([$paymentId, $contributionId, $amount]);
    }

    public function find(int $id, bool $lock = false): ?array
    {
        $s = $this->pdo->prepare(
            'SELECT p.*, a.apartment_number, a.owner_name, a.resident_name,
                    cu.first_name AS creator_first, cu.last_name AS creator_last
             FROM payments p JOIN apartments a ON a.id = p.apartment_id
             JOIN users cu ON cu.id = p.created_by WHERE p.id = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    public function allocations(int $paymentId): array
    {
        $s = $this->pdo->prepare(
            'SELECT pa.contribution_id, pa.allocated_amount, c.period_year, c.period_month
             FROM payment_allocations pa JOIN contributions c ON c.id = pa.contribution_id
             WHERE pa.payment_id = ? ORDER BY c.period_year, c.period_month'
        );
        $s->execute([$paymentId]);
        return $s->fetchAll();
    }

    public function markCancelled(int $id, int $userId, string $reason): void
    {
        $this->pdo->prepare(
            "UPDATE payments SET status = 'cancelled', cancelled_at = NOW(), cancelled_by = ?, cancel_reason = ? WHERE id = ? AND status = 'valid'"
        )->execute([$userId, $reason, $id]);
    }

    /** @param array{year?:int,month?:int,apartment_id?:int,status?:string} $f */
    public function search(array $f, int $limit = 200): array
    {
        $w = []; $p = [];
        if (!empty($f['year']))         { $w[] = 'YEAR(p.payment_date) = ?';  $p[] = $f['year']; }
        if (!empty($f['month']))        { $w[] = 'MONTH(p.payment_date) = ?'; $p[] = $f['month']; }
        if (!empty($f['apartment_id'])) { $w[] = 'p.apartment_id = ?';        $p[] = $f['apartment_id']; }
        if (!empty($f['status']))       { $w[] = 'p.status = ?';              $p[] = $f['status']; }
        $s = $this->pdo->prepare(
            'SELECT p.id, p.payment_reference, p.payment_date, p.amount, p.payment_method, p.status, p.apartment_id, a.apartment_number
             FROM payments p JOIN apartments a ON a.id = p.apartment_id'
            . ($w ? ' WHERE ' . implode(' AND ', $w) : '')
            . ' ORDER BY p.payment_date DESC, p.id DESC LIMIT ' . (int)$limit
        );
        $s->execute($p);
        return $s->fetchAll();
    }
}
