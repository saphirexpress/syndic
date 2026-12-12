<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ContributionRepository
{
    /** Sous-requête : total affecté par des paiements VALIDES à la cotisation c. */
    private const PAID = "(SELECT COALESCE(SUM(pa.allocated_amount), 0) FROM payment_allocations pa
                            JOIN payments p ON p.id = pa.payment_id AND p.status = 'valid'
                           WHERE pa.contribution_id = c.id)";

    public function __construct(private PDO $pdo) {}

    /** Crée les cotisations manquantes des appartements actifs (idempotent). @return int nombre créé */
    public function generate(int $year, int $month, string $amount): int
    {
        $s = $this->pdo->prepare(
            'INSERT IGNORE INTO contributions (apartment_id, period_month, period_year, amount)
             SELECT id, ?, ?, ? FROM apartments WHERE is_active = 1'
        );
        $s->execute([$month, $year, $amount]);
        return $s->rowCount();
    }

    public function countActiveApartments(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM apartments WHERE is_active = 1')->fetchColumn();
    }

    /** Cotisations non soldées d'un appartement, avec le montant déjà payé. */
    public function openForApartment(int $apartmentId): array
    {
        $s = $this->pdo->prepare(
            'SELECT c.id, c.period_year, c.period_month, c.amount, c.status, ' . self::PAID . ' AS paid
             FROM contributions c WHERE c.apartment_id = ? AND c.status <> \'paid\'
             ORDER BY c.period_year, c.period_month'
        );
        $s->execute([$apartmentId]);
        return $s->fetchAll();
    }

    /** Verrouille les lignes (FOR UPDATE) dans la transaction en cours. @return array<int,array> indexé par id */
    public function lockForApartment(array $ids, int $apartmentId): array
    {
        if (!$ids) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = $this->pdo->prepare(
            "SELECT c.id, c.amount, c.period_year, c.period_month, " . self::PAID . " AS paid
             FROM contributions c WHERE c.apartment_id = ? AND c.id IN ($in) ORDER BY c.id FOR UPDATE"
        );
        $s->execute([$apartmentId, ...array_values($ids)]);
        $out = [];
        foreach ($s->fetchAll() as $r) $out[(int)$r['id']] = $r;
        return $out;
    }

    /** Recalcule le statut depuis les affectations valides (source de vérité). */
    public function refreshStatus(int $id): void
    {
        $s = $this->pdo->prepare(
            "UPDATE contributions c SET c.status = CASE
                 WHEN " . self::PAID . " >= c.amount THEN 'paid'
                 WHEN " . self::PAID . " > 0 THEN 'partial'
                 ELSE 'pending' END
             WHERE c.id = ?"
        );
        $s->execute([$id]);
    }

    /** Vue d'un mois : une ligne par appartement actif (ou ayant une cotisation ce mois). */
    public function monthOverview(int $year, int $month): array
    {
        $s = $this->pdo->prepare(
            'SELECT a.id AS apartment_id, a.apartment_number, a.owner_name, a.resident_name, a.is_active,
                    c.id AS contribution_id, c.amount, c.status, IF(c.id IS NULL, NULL, ' . self::PAID . ') AS paid
             FROM apartments a
             LEFT JOIN contributions c ON c.apartment_id = a.id AND c.period_year = ? AND c.period_month = ?
             WHERE a.is_active = 1 OR c.id IS NOT NULL
             ORDER BY CAST(a.apartment_number AS UNSIGNED), a.apartment_number'
        );
        $s->execute([$year, $month]);
        return $s->fetchAll();
    }

    /**
     * Impayés (aucun paiement, période échue) ou paiements partiels.
     * @param 'unpaid'|'partial' $kind
     */
    public function listOpen(string $kind, int $currentYear, int $currentMonth): array
    {
        $cond = $kind === 'partial'
            ? "c.status = 'partial'"
            : "c.status = 'pending' AND (c.period_year * 12 + c.period_month) <= " . ($currentYear * 12 + $currentMonth);
        return $this->pdo->query(
            'SELECT c.id, c.period_year, c.period_month, c.amount, c.status, ' . self::PAID . ' AS paid,
                    a.id AS apartment_id, a.apartment_number, a.owner_name
             FROM contributions c JOIN apartments a ON a.id = c.apartment_id
             WHERE ' . $cond . '
             ORDER BY c.period_year, c.period_month, CAST(a.apartment_number AS UNSIGNED)'
        )->fetchAll();
    }
}
