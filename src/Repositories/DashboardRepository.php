<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

/**
 * Agrégats du tableau de bord. Tout provient de la base ; recettes et dépenses sont NETTES des annulations :
 * recettes = paiements encaissés − paiements annulés ; dépenses = dépenses payées − dépenses annulées
 * (le solde initial est exclu), donc recettes − dépenses = variation réelle de la caisse.
 */
final class DashboardRepository
{
    public const PAID = "(SELECT COALESCE(SUM(pa.allocated_amount), 0) FROM payment_allocations pa
                            JOIN payments p ON p.id = pa.payment_id AND p.status = 'valid'
                           WHERE pa.contribution_id = c.id)";

    public function __construct(private PDO $pdo) {}

    /** @return array<string,array{income:string,expense:string}> indexé par 'YYYY-MM' */
    public function monthlyFlows(string $from, string $to): array
    {
        $s = $this->pdo->prepare(
            "SELECT DATE_FORMAT(transaction_date, '%Y-%m') AS ym,
                    COALESCE(SUM(CASE WHEN source_type = 'payment' THEN amount
                                      WHEN source_type = 'reversal' AND orig_source = 'payment' THEN -amount ELSE 0 END), 0) AS income,
                    COALESCE(SUM(CASE WHEN source_type = 'expense' THEN amount
                                      WHEN source_type = 'reversal' AND orig_source = 'expense' THEN -amount ELSE 0 END), 0) AS expense
             FROM (" . CashRepository::BASE . ") x
             WHERE transaction_date BETWEEN ? AND ? GROUP BY ym"
        );
        $s->execute([$from, $to]);
        $out = [];
        foreach ($s->fetchAll() as $r) $out[$r['ym']] = ['income' => $r['income'], 'expense' => $r['expense']];
        return $out;
    }

    /** Dépenses payées nettes, par type de catégorie (fixed / variable). @return array<string,string> */
    public function expenseSplit(string $from, string $to): array
    {
        $s = $this->pdo->prepare(
            "SELECT c.type, SUM(CASE WHEN x.source_type = 'expense' THEN x.amount ELSE -x.amount END) AS total
             FROM (" . CashRepository::BASE . ") x
             JOIN expenses e ON e.id = IF(x.source_type = 'expense', x.source_id, x.orig_source_id)
             JOIN expense_categories c ON c.id = e.category_id
             WHERE (x.source_type = 'expense' OR (x.source_type = 'reversal' AND x.orig_source = 'expense'))
               AND x.transaction_date BETWEEN ? AND ?
             GROUP BY c.type"
        );
        $s->execute([$from, $to]);
        return $s->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Cotisations d'un mois : attendu et encaissé (paiements valides affectés à ces cotisations). */
    public function contributionTotals(int $year, int $month): array
    {
        $s = $this->pdo->prepare(
            'SELECT COALESCE(SUM(c.amount), 0) AS expected, COALESCE(SUM(' . self::PAID . '), 0) AS collected
             FROM contributions c WHERE c.period_year = ? AND c.period_month = ?'
        );
        $s->execute([$year, $month]);
        return $s->fetch();
    }

    /** Appartements actifs, dont ceux en retard (cotisation échue ≤ mois choisi, non soldée). */
    public function lateApartments(int $year, int $month): array
    {
        $s = $this->pdo->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(EXISTS (SELECT 1 FROM contributions c WHERE c.apartment_id = a.id AND c.status <> 'paid'
                                          AND (c.period_year * 12 + c.period_month) <= ?)), 0) AS late
             FROM apartments a WHERE a.is_active = 1"
        );
        $s->execute([$year * 12 + $month]);
        return $s->fetch();
    }

    /** Suivi par appartement sur une fenêtre (bornes en year*12+month). */
    public function byApartment(int $fromYm, int $toYm): array
    {
        $s = $this->pdo->prepare(
            'SELECT a.apartment_number AS label, SUM(c.amount) AS due, SUM(' . self::PAID . ') AS paid
             FROM contributions c JOIN apartments a ON a.id = c.apartment_id
             WHERE (c.period_year * 12 + c.period_month) BETWEEN ? AND ?
             GROUP BY a.id, a.apartment_number ORDER BY CAST(a.apartment_number AS UNSIGNED), a.apartment_number'
        );
        $s->execute([$fromYm, $toYm]);
        return $s->fetchAll();
    }

    /** @return array<string,array{due:string,paid:string}> par 'YYYY-MM', pour un seul appartement */
    public function byMonthForApartment(int $apartmentId, int $fromYm, int $toYm): array
    {
        $s = $this->pdo->prepare(
            "SELECT CONCAT(c.period_year, '-', LPAD(c.period_month, 2, '0')) AS ym, SUM(c.amount) AS due, SUM(" . self::PAID . ') AS paid
             FROM contributions c WHERE c.apartment_id = ? AND (c.period_year * 12 + c.period_month) BETWEEN ? AND ?
             GROUP BY ym'
        );
        $s->execute([$apartmentId, $fromYm, $toYm]);
        $out = [];
        foreach ($s->fetchAll() as $r) $out[$r['ym']] = ['due' => $r['due'], 'paid' => $r['paid']];
        return $out;
    }

    /** Dernières écritures avec appartement (paiements) ou catégorie (dépenses). */
    public function latest(int $limit): array
    {
        return $this->pdo->query(
            "SELECT x.id, x.transaction_date, x.label, x.transaction_type, x.source_type, x.orig_source, x.amount,
                    ap.apartment_number, ec.name AS category_name
             FROM (" . CashRepository::BASE . ") x
             LEFT JOIN payments p ON p.id = IF(x.source_type = 'payment', x.source_id, IF(x.source_type = 'reversal' AND x.orig_source = 'payment', x.orig_source_id, NULL))
             LEFT JOIN apartments ap ON ap.id = p.apartment_id
             LEFT JOIN expenses e ON e.id = IF(x.source_type = 'expense', x.source_id, IF(x.source_type = 'reversal' AND x.orig_source = 'expense', x.orig_source_id, NULL))
             LEFT JOIN expense_categories ec ON ec.id = e.category_id
             ORDER BY x.transaction_date DESC, x.id DESC LIMIT " . (int)$limit
        )->fetchAll();
    }
}
