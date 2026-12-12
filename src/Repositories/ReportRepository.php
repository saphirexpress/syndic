<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

/** Requêtes de lecture des rapports (aucune écriture). Les montants sortent en DECIMAL (chaînes). */
final class ReportRepository
{
    public function __construct(private PDO $pdo) {}

    /**
     * Écritures de caisse d'une période, pour les paiements ou les dépenses, annulations comprises
     * (le solde initial est exclu). L'ordre est chronologique.
     * @param 'payment'|'expense' $kind
     */
    public function flowRows(string $from, string $to, string $kind): array
    {
        $s = $this->pdo->prepare(
            "SELECT x.id, x.transaction_date, x.source_type, x.amount,
                    p.payment_reference, ap.apartment_number,
                    e.label AS expense_label, ec.name AS category_name, ec.type AS category_type
             FROM (" . CashRepository::BASE . ") x
             LEFT JOIN payments p ON p.id = IF(x.source_type = 'payment', x.source_id, IF(x.source_type = 'reversal' AND x.orig_source = 'payment', x.orig_source_id, NULL))
             LEFT JOIN apartments ap ON ap.id = p.apartment_id
             LEFT JOIN expenses e ON e.id = IF(x.source_type = 'expense', x.source_id, IF(x.source_type = 'reversal' AND x.orig_source = 'expense', x.orig_source_id, NULL))
             LEFT JOIN expense_categories ec ON ec.id = e.category_id
             WHERE x.transaction_date BETWEEN ? AND ?
               AND (x.source_type = ? OR (x.source_type = 'reversal' AND x.orig_source = ?))
             ORDER BY x.transaction_date, x.id"
        );
        $s->execute([$from, $to, $kind, $kind]);
        return $s->fetchAll();
    }

    /**
     * Cotisations d'une année (attendu / encaissé par mois et par appartement), éventuellement pour un seul appartement.
     * « Encaissé » = paiements valides affectés à la cotisation.
     */
    public function contributions(int $year, ?int $apartmentId = null): array
    {
        $s = $this->pdo->prepare(
            'SELECT a.id AS apartment_id, a.apartment_number, a.owner_name, c.period_month,
                    c.amount AS due, ' . DashboardRepository::PAID . ' AS paid
             FROM contributions c JOIN apartments a ON a.id = c.apartment_id
             WHERE c.period_year = ?' . ($apartmentId !== null ? ' AND a.id = ?' : '') . '
             ORDER BY CAST(a.apartment_number AS UNSIGNED), a.apartment_number, c.period_month'
        );
        $s->execute($apartmentId !== null ? [$year, $apartmentId] : [$year]);
        return $s->fetchAll();
    }

    /** Arriérés d'un appartement avant une année : attendu et encaissé cumulés. */
    public function arrearsBefore(int $apartmentId, int $year): array
    {
        $s = $this->pdo->prepare(
            'SELECT COALESCE(SUM(c.amount), 0) AS due, COALESCE(SUM(' . DashboardRepository::PAID . '), 0) AS paid
             FROM contributions c WHERE c.apartment_id = ? AND c.period_year < ?'
        );
        $s->execute([$apartmentId, $year]);
        return $s->fetch();
    }

    /** Paiements d'un appartement sur une période (valides et annulés ; le statut est fourni). */
    public function apartmentPayments(int $apartmentId, string $from, string $to): array
    {
        $s = $this->pdo->prepare(
            'SELECT payment_date, payment_reference, payment_method, amount, status FROM payments
             WHERE apartment_id = ? AND payment_date BETWEEN ? AND ? ORDER BY payment_date, id'
        );
        $s->execute([$apartmentId, $from, $to]);
        return $s->fetchAll();
    }
}
