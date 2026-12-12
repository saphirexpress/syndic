<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ExpenseRepository
{
    public function __construct(private PDO $pdo) {}

    /** @param array $d category_id, recurring_expense_id, period, label, description, purchased_by, amount, expense_date, receipt_*, created_by */
    public function insert(array $d): int
    {
        $this->pdo->prepare(
            'INSERT INTO expenses (category_id, recurring_expense_id, period, label, description, purchased_by, amount, expense_date,
                                   status, paid_at, receipt_path, receipt_original_name, receipt_mime, created_by)
             VALUES (:category_id, :recurring_expense_id, :period, :label, :description, :purchased_by, :amount, :expense_date,
                     :status, :paid_at, :receipt_path, :receipt_original_name, :receipt_mime, :created_by)'
        )->execute([
            'category_id' => $d['category_id'], 'recurring_expense_id' => $d['recurring_expense_id'] ?? null,
            'period' => $d['period'] ?? null, 'label' => $d['label'], 'description' => $d['description'] ?? null,
            'purchased_by' => $d['purchased_by'] ?? null, 'amount' => $d['amount'], 'expense_date' => $d['expense_date'],
            'status' => $d['status'] ?? 'pending', 'paid_at' => $d['paid_at'] ?? null,
            'receipt_path' => $d['receipt_path'] ?? null, 'receipt_original_name' => $d['receipt_original_name'] ?? null,
            'receipt_mime' => $d['receipt_mime'] ?? null, 'created_by' => $d['created_by'],
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function find(int $id, bool $lock = false): ?array
    {
        $s = $this->pdo->prepare(
            'SELECT e.*, c.name AS category_name, c.type AS category_type,
                    u.first_name AS creator_first, u.last_name AS creator_last
             FROM expenses e JOIN expense_categories c ON c.id = e.category_id JOIN users u ON u.id = e.created_by
             WHERE e.id = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /** Modification d'une dépense en attente (le statut est contrôlé par le service). */
    public function update(int $id, array $d): void
    {
        $this->pdo->prepare(
            'UPDATE expenses SET category_id = :category_id, label = :label, description = :description,
                    purchased_by = :purchased_by, amount = :amount, expense_date = :expense_date,
                    receipt_path = :receipt_path, receipt_original_name = :receipt_original_name, receipt_mime = :receipt_mime
             WHERE id = :id AND status = \'pending\''
        )->execute([
            'category_id' => $d['category_id'], 'label' => $d['label'], 'description' => $d['description'],
            'purchased_by' => $d['purchased_by'], 'amount' => $d['amount'], 'expense_date' => $d['expense_date'],
            'receipt_path' => $d['receipt_path'], 'receipt_original_name' => $d['receipt_original_name'],
            'receipt_mime' => $d['receipt_mime'], 'id' => $id,
        ]);
    }

    public function markPaid(int $id, string $date): void
    {
        $this->pdo->prepare("UPDATE expenses SET status = 'paid', paid_at = ? WHERE id = ? AND status = 'pending'")->execute([$date, $id]);
    }

    public function markCancelled(int $id, int $userId, string $reason): void
    {
        $this->pdo->prepare(
            "UPDATE expenses SET status = 'cancelled', cancelled_at = NOW(), cancelled_by = ?, cancel_reason = ?
             WHERE id = ? AND status IN ('pending','paid')"
        )->execute([$userId, $reason, $id]);
    }

    public function recurringPeriodExists(int $recurringId, string $period): bool
    {
        $s = $this->pdo->prepare('SELECT 1 FROM expenses WHERE recurring_expense_id = ? AND period = ?');
        $s->execute([$recurringId, $period]);
        return (bool)$s->fetchColumn();
    }

    /** @return list<int> ids de modèles déjà générés pour la période (1er jour du mois) */
    public function generatedRecurringIds(string $period): array
    {
        $s = $this->pdo->prepare('SELECT recurring_expense_id FROM expenses WHERE period = ? AND recurring_expense_id IS NOT NULL');
        $s->execute([$period]);
        return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param array{category_id?:int,type?:string,status?:string,year?:int,month?:int} $f
     * @return array{0:string,1:array} clause WHERE et paramètres
     */
    private function where(array $f): array
    {
        $w = []; $p = [];
        if (!empty($f['category_id'])) { $w[] = 'e.category_id = ?'; $p[] = $f['category_id']; }
        if (!empty($f['type']))        { $w[] = 'c.type = ?';        $p[] = $f['type']; }
        if (!empty($f['status']))      { $w[] = 'e.status = ?';      $p[] = $f['status']; }
        if (!empty($f['year']))        { $w[] = 'YEAR(e.expense_date) = ?';  $p[] = $f['year']; }
        if (!empty($f['month']))       { $w[] = 'MONTH(e.expense_date) = ?'; $p[] = $f['month']; }
        return [$w ? ' WHERE ' . implode(' AND ', $w) : '', $p];
    }

    public function search(array $f, int $limit = 300): array
    {
        [$where, $p] = $this->where($f);
        $s = $this->pdo->prepare(
            'SELECT e.id, e.label, e.amount, e.expense_date, e.status, e.receipt_path, e.recurring_expense_id,
                    c.name AS category_name, c.type AS category_type
             FROM expenses e JOIN expense_categories c ON c.id = e.category_id' . $where .
            ' ORDER BY e.expense_date DESC, e.id DESC LIMIT ' . (int)$limit
        );
        $s->execute($p);
        return $s->fetchAll();
    }

    /** Totaux par mois (dépenses payées / en attente) pour les filtres donnés (statut ignoré). */
    public function monthlyTotals(array $f): array
    {
        unset($f['status']);
        [$where, $p] = $this->where($f);
        $s = $this->pdo->prepare(
            "SELECT DATE_FORMAT(e.expense_date, '%Y-%m') AS ym,
                    COALESCE(SUM(CASE WHEN e.status = 'paid' THEN e.amount END), 0)    AS paid_total,
                    COALESCE(SUM(CASE WHEN e.status = 'pending' THEN e.amount END), 0) AS pending_total,
                    COALESCE(SUM(CASE WHEN e.status = 'paid' AND c.type = 'fixed' THEN e.amount END), 0)    AS fixed_total,
                    COALESCE(SUM(CASE WHEN e.status = 'paid' AND c.type = 'variable' THEN e.amount END), 0) AS variable_total
             FROM expenses e JOIN expense_categories c ON c.id = e.category_id" . $where .
            ' GROUP BY ym ORDER BY ym DESC LIMIT 24'
        );
        $s->execute($p);
        return $s->fetchAll();
    }
}
