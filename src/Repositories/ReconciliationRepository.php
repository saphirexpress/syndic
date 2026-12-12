<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

/** Requêtes de détection d'incohérences entre le journal et les documents sources (lecture seule). */
final class ReconciliationRepository
{
    public function __construct(private PDO $pdo) {}

    /** @return array<string,array> code d'anomalie => lignes concernées */
    public function checks(): array
    {
        $q = fn(string $sql) => $this->pdo->query($sql)->fetchAll();
        return [
            'payment_missing_entry' => $q(
                "SELECT p.id, p.payment_reference AS ref FROM payments p
                 LEFT JOIN transactions t ON t.source_type = 'payment' AND t.source_id = p.id AND t.transaction_type = 'income'
                 WHERE t.id IS NULL"),
            'payment_entry_mismatch' => $q(
                "SELECT p.id, p.payment_reference AS ref, p.amount AS expected, t.amount AS found FROM payments p
                 JOIN transactions t ON t.source_type = 'payment' AND t.source_id = p.id AND t.transaction_type = 'income'
                 WHERE t.amount <> p.amount OR t.transaction_date <> p.payment_date"),
            'payment_allocation_mismatch' => $q(
                "SELECT p.id, p.payment_reference AS ref, p.amount AS expected,
                        (SELECT COALESCE(SUM(a.allocated_amount), 0) FROM payment_allocations a WHERE a.payment_id = p.id) AS found
                 FROM payments p
                 WHERE p.amount <> (SELECT COALESCE(SUM(a.allocated_amount), 0) FROM payment_allocations a WHERE a.payment_id = p.id)"),
            'payment_cancel_missing_reversal' => $q(
                "SELECT p.id, p.payment_reference AS ref FROM payments p
                 JOIN transactions t ON t.source_type = 'payment' AND t.source_id = p.id AND t.transaction_type = 'income'
                 LEFT JOIN transactions r ON r.source_type = 'reversal' AND r.source_id = t.id AND r.transaction_type = 'expense' AND r.amount = p.amount
                 WHERE p.status = 'cancelled' AND r.id IS NULL"),
            'payment_valid_but_reversed' => $q(
                "SELECT p.id, p.payment_reference AS ref FROM payments p
                 JOIN transactions t ON t.source_type = 'payment' AND t.source_id = p.id
                 JOIN transactions r ON r.source_type = 'reversal' AND r.source_id = t.id
                 WHERE p.status = 'valid'"),
            'expense_paid_missing_entry' => $q(
                "SELECT e.id, e.label AS ref FROM expenses e
                 LEFT JOIN transactions t ON t.source_type = 'expense' AND t.source_id = e.id AND t.transaction_type = 'expense'
                 WHERE e.status = 'paid' AND t.id IS NULL"),
            'expense_entry_mismatch' => $q(
                "SELECT e.id, e.label AS ref, e.amount AS expected, t.amount AS found FROM expenses e
                 JOIN transactions t ON t.source_type = 'expense' AND t.source_id = e.id AND t.transaction_type = 'expense'
                 WHERE t.amount <> e.amount OR (e.status IN ('paid') AND t.transaction_date <> e.paid_at)"),
            'expense_pending_has_entry' => $q(
                "SELECT e.id, e.label AS ref FROM expenses e
                 JOIN transactions t ON t.source_type = 'expense' AND t.source_id = e.id
                 WHERE e.status = 'pending'"),
            'expense_cancel_missing_reversal' => $q(
                "SELECT e.id, e.label AS ref FROM expenses e
                 JOIN transactions t ON t.source_type = 'expense' AND t.source_id = e.id
                 LEFT JOIN transactions r ON r.source_type = 'reversal' AND r.source_id = t.id AND r.transaction_type = 'income' AND r.amount = e.amount
                 WHERE e.status = 'cancelled' AND r.id IS NULL"),
            'entry_orphan_payment' => $q(
                "SELECT t.id, t.label AS ref FROM transactions t LEFT JOIN payments p ON p.id = t.source_id
                 WHERE t.source_type = 'payment' AND p.id IS NULL"),
            'entry_orphan_expense' => $q(
                "SELECT t.id, t.label AS ref FROM transactions t LEFT JOIN expenses e ON e.id = t.source_id
                 WHERE t.source_type = 'expense' AND e.id IS NULL"),
            'entry_orphan_reversal' => $q(
                "SELECT t.id, t.label AS ref FROM transactions t LEFT JOIN transactions o ON o.id = t.source_id
                 WHERE t.source_type = 'reversal' AND o.id IS NULL"),
            'reversal_mismatch' => $q(
                "SELECT t.id, t.label AS ref, o.amount AS expected, t.amount AS found FROM transactions t
                 JOIN transactions o ON o.id = t.source_id
                 WHERE t.source_type = 'reversal'
                   AND (t.amount <> o.amount OR t.transaction_type = o.transaction_type OR o.source_type = 'reversal')"),
            'opening_multiple' => $q(
                "SELECT t.id, t.label AS ref FROM transactions t
                 WHERE t.source_type = 'opening_balance'
                   AND NOT EXISTS (SELECT 1 FROM transactions r WHERE r.source_type = 'reversal' AND r.source_id = t.id)
                   AND (SELECT COUNT(*) FROM transactions t2 WHERE t2.source_type = 'opening_balance'
                          AND NOT EXISTS (SELECT 1 FROM transactions r2 WHERE r2.source_type = 'reversal' AND r2.source_id = t2.id)) > 1"),
            'contribution_status_mismatch' => $q(
                "SELECT c.id, CONCAT(c.period_month, '/', c.period_year, ' appt ', c.apartment_id) AS ref, c.status AS found,
                        CASE WHEN s.paid >= c.amount THEN 'paid' WHEN s.paid > 0 THEN 'partial' ELSE 'pending' END AS expected
                 FROM contributions c
                 JOIN (SELECT c2.id, COALESCE(SUM(CASE WHEN p.status = 'valid' THEN a.allocated_amount END), 0) AS paid
                       FROM contributions c2 LEFT JOIN payment_allocations a ON a.contribution_id = c2.id
                       LEFT JOIN payments p ON p.id = a.payment_id GROUP BY c2.id) s ON s.id = c.id
                 WHERE c.status <> CASE WHEN s.paid >= c.amount THEN 'paid' WHEN s.paid > 0 THEN 'partial' ELSE 'pending' END"),
            'contribution_overpaid' => $q(
                "SELECT c.id, CONCAT(c.period_month, '/', c.period_year, ' appt ', c.apartment_id) AS ref, c.amount AS expected, s.paid AS found
                 FROM contributions c
                 JOIN (SELECT a.contribution_id, SUM(a.allocated_amount) AS paid FROM payment_allocations a
                       JOIN payments p ON p.id = a.payment_id AND p.status = 'valid' GROUP BY a.contribution_id) s ON s.contribution_id = c.id
                 WHERE s.paid > c.amount"),
        ];
    }
}
