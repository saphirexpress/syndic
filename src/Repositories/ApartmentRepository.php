<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ApartmentRepository
{
    public function __construct(private PDO $pdo) {}

    public function find(int $id): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM apartments WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /** Appartements actifs (listes déroulantes). */
    public function allActive(): array
    {
        return $this->pdo->query(
            'SELECT id, apartment_number FROM apartments WHERE is_active = 1 ORDER BY CAST(apartment_number AS UNSIGNED), apartment_number'
        )->fetchAll();
    }

    /** Liste complète avec le reste à payer (cotisations dues - paiements valides affectés). */
    public function allWithBalance(): array
    {
        return $this->pdo->query(
            "SELECT a.*,
                (SELECT COALESCE(SUM(c.amount), 0) FROM contributions c WHERE c.apartment_id = a.id) AS total_due,
                (SELECT COALESCE(SUM(pa.allocated_amount), 0)
                   FROM payment_allocations pa
                   JOIN payments p ON p.id = pa.payment_id AND p.status = 'valid'
                   JOIN contributions c ON c.id = pa.contribution_id
                  WHERE c.apartment_id = a.id) AS total_paid
             FROM apartments a
             ORDER BY CAST(a.apartment_number AS UNSIGNED), a.apartment_number"
        )->fetchAll();
    }

    public function numberExists(string $number, ?int $exceptId = null): bool
    {
        $s = $this->pdo->prepare('SELECT 1 FROM apartments WHERE apartment_number = ? AND id <> ?');
        $s->execute([$number, $exceptId ?? 0]);
        return (bool)$s->fetchColumn();
    }

    public function create(array $d): int
    {
        $this->pdo->prepare(
            'INSERT INTO apartments (apartment_number, owner_name, resident_name, phone, email, is_active)
             VALUES (:apartment_number, :owner_name, :resident_name, :phone, :email, :is_active)'
        )->execute($this->params($d));
        return (int)$this->pdo->lastInsertId();
    }

    public function update(int $id, array $d): void
    {
        $this->pdo->prepare(
            'UPDATE apartments SET apartment_number = :apartment_number, owner_name = :owner_name,
                    resident_name = :resident_name, phone = :phone, email = :email WHERE id = :id'
        )->execute(array_diff_key($this->params($d), ['is_active' => 1]) + ['id' => $id]);
    }

    public function setActive(int $id, bool $active): void
    {
        $this->pdo->prepare('UPDATE apartments SET is_active = ? WHERE id = ?')->execute([(int)$active, $id]);
    }

    /** Comptes utilisateurs actifs rattachés à l'appartement. */
    public function countActiveUsers(int $id): int
    {
        $s = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE apartment_id = ? AND is_active = 1');
        $s->execute([$id]);
        return (int)$s->fetchColumn();
    }

    public function users(int $id): array
    {
        $s = $this->pdo->prepare('SELECT id, first_name, last_name, email, is_active FROM users WHERE apartment_id = ? ORDER BY last_name, first_name');
        $s->execute([$id]);
        return $s->fetchAll();
    }

    public function hasFinancialOperations(int $id): bool
    {
        $s = $this->pdo->prepare(
            'SELECT (EXISTS (SELECT 1 FROM contributions WHERE apartment_id = :a)
                  OR EXISTS (SELECT 1 FROM payments WHERE apartment_id = :b))'
        );
        $s->execute(['a' => $id, 'b' => $id]);
        return (bool)$s->fetchColumn();
    }

    /** Cotisations de l'appartement avec le montant déjà payé (paiements valides). */
    public function contributions(int $id): array
    {
        $s = $this->pdo->prepare(
            "SELECT c.id, c.period_year, c.period_month, c.amount, c.status,
                    COALESCE(SUM(CASE WHEN p.status = 'valid' THEN pa.allocated_amount END), 0) AS paid
             FROM contributions c
             LEFT JOIN payment_allocations pa ON pa.contribution_id = c.id
             LEFT JOIN payments p ON p.id = pa.payment_id
             WHERE c.apartment_id = ?
             GROUP BY c.id, c.period_year, c.period_month, c.amount, c.status
             ORDER BY c.period_year DESC, c.period_month DESC"
        );
        $s->execute([$id]);
        return $s->fetchAll();
    }

    public function payments(int $id, int $limit = 100): array
    {
        $s = $this->pdo->prepare(
            'SELECT id, payment_reference, payment_date, amount, payment_method, status
             FROM payments WHERE apartment_id = ? ORDER BY payment_date DESC, id DESC LIMIT ' . (int)$limit
        );
        $s->execute([$id]);
        return $s->fetchAll();
    }

    private function params(array $d): array
    {
        return [
            'apartment_number' => $d['apartment_number'], 'owner_name' => $d['owner_name'],
            'resident_name' => $d['resident_name'], 'phone' => $d['phone'], 'email' => $d['email'],
            'is_active' => $d['is_active'] ?? 1,
        ];
    }
}
