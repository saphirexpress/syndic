<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

/**
 * Lecture du journal financier (la table transactions est en insertion seule : voir TransactionRepository).
 * Le solde n'est JAMAIS stocké : il est toujours recalculé depuis les écritures.
 */
final class CashRepository
{
    /**
     * Écritures enrichies :
     *  - signed : montant signé (entrée +, sortie −)
     *  - is_open : écriture de solde initial ou annulation d'un solde initial
     *  - orig_source / orig_source_id : source de l'écriture annulée (pour les annulations)
     *  - running : solde cumulé (ordre date, id)
     */
    public const BASE = "SELECT t.*,
            CASE WHEN t.transaction_type = 'income' THEN t.amount ELSE -t.amount END AS signed,
            COALESCE(t.source_type = 'opening_balance' OR (t.source_type = 'reversal' AND o.source_type = 'opening_balance'), 0) AS is_open,
            o.source_type AS orig_source, o.source_id AS orig_source_id,
            SUM(CASE WHEN t.transaction_type = 'income' THEN t.amount ELSE -t.amount END)
                OVER (ORDER BY t.transaction_date, t.id) AS running
        FROM transactions t
        LEFT JOIN transactions o ON t.source_type = 'reversal' AND o.id = t.source_id";

    public function __construct(private PDO $pdo) {}

    /** @return array{opening:string,income:string,expense:string,balance:string} montants DECIMAL en chaîne */
    public function totals(): array
    {
        return $this->pdo->query(
            "SELECT COALESCE(SUM(CASE WHEN is_open = 1 THEN signed END), 0) AS opening,
                    COALESCE(SUM(CASE WHEN is_open = 0 AND transaction_type = 'income'  THEN amount END), 0) AS income,
                    COALESCE(SUM(CASE WHEN is_open = 0 AND transaction_type = 'expense' THEN amount END), 0) AS expense,
                    COALESCE(SUM(signed), 0) AS balance
             FROM (" . self::BASE . ") x"
        )->fetch();
    }

    /** @param array{from?:string,to?:string,type?:string,source?:string} $f */
    private function where(array $f): array
    {
        $w = []; $p = [];
        if (!empty($f['from']))   { $w[] = 'x.transaction_date >= ?'; $p[] = $f['from']; }
        if (!empty($f['to']))     { $w[] = 'x.transaction_date <= ?'; $p[] = $f['to']; }
        if (!empty($f['type']))   { $w[] = 'x.transaction_type = ?';  $p[] = $f['type']; }
        if (!empty($f['source'])) { $w[] = 'x.source_type = ?';       $p[] = $f['source']; }
        return [$w ? ' WHERE ' . implode(' AND ', $w) : '', $p];
    }

    public function count(array $f): int
    {
        [$where, $p] = $this->where($f);
        $s = $this->pdo->prepare('SELECT COUNT(*) FROM (' . self::BASE . ') x' . $where);
        $s->execute($p);
        return (int)$s->fetchColumn();
    }

    public function journal(array $f, int $limit, int $offset): array
    {
        [$where, $p] = $this->where($f);
        $s = $this->pdo->prepare(
            'SELECT x.* FROM (' . self::BASE . ') x' . $where .
            ' ORDER BY x.transaction_date DESC, x.id DESC LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $s->execute($p);
        return $s->fetchAll();
    }

    /** Export : toutes les lignes filtrées, de la plus ancienne à la plus récente. */
    public function journalAll(array $f, int $max = 50000): array
    {
        [$where, $p] = $this->where($f);
        $s = $this->pdo->prepare('SELECT x.* FROM (' . self::BASE . ') x' . $where . ' ORDER BY x.transaction_date, x.id LIMIT ' . (int)$max);
        $s->execute($p);
        return $s->fetchAll();
    }

    public function find(int $id): ?array
    {
        $s = $this->pdo->prepare(
            'SELECT x.*, u.first_name AS creator_first, u.last_name AS creator_last
             FROM (' . self::BASE . ') x JOIN users u ON u.id = x.created_by WHERE x.id = ?'
        );
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /** Écriture d'annulation éventuelle pointant vers $id. */
    public function reversalOf(int $id): ?array
    {
        $s = $this->pdo->prepare("SELECT * FROM transactions WHERE source_type = 'reversal' AND source_id = ?");
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /**
     * Récapitulatif mensuel : solde d'ouverture, solde initial/correction, entrées, sorties, solde de clôture.
     * ouverture + solde initial + entrées − sorties = clôture. Le solde se reporte d'un mois sur l'autre.
     */
    public function monthly(): array
    {
        return $this->pdo->query(
            "SELECT DATE_FORMAT(transaction_date, '%Y-%m') AS ym,
                    COALESCE(SUM(CASE WHEN is_open = 1 THEN signed END), 0) AS opening_adj,
                    COALESCE(SUM(CASE WHEN is_open = 0 AND transaction_type = 'income'  THEN amount END), 0) AS income,
                    COALESCE(SUM(CASE WHEN is_open = 0 AND transaction_type = 'expense' THEN amount END), 0) AS expense,
                    SUM(signed) AS net
             FROM (" . self::BASE . ") x GROUP BY ym ORDER BY ym"
        )->fetchAll();
    }

    /** Solde avant une date (exclue). */
    public function balanceBefore(string $date): string
    {
        $s = $this->pdo->prepare("SELECT COALESCE(SUM(CASE WHEN transaction_type = 'income' THEN amount ELSE -amount END), 0) FROM transactions WHERE transaction_date < ?");
        $s->execute([$date]);
        return (string)$s->fetchColumn();
    }

    /** Solde initial en vigueur (dernière version non annulée). */
    public function currentOpening(): ?array
    {
        return $this->pdo->query(
            "SELECT t.* FROM transactions t
             WHERE t.source_type = 'opening_balance'
               AND NOT EXISTS (SELECT 1 FROM transactions r WHERE r.source_type = 'reversal' AND r.source_id = t.id)
             ORDER BY t.id DESC LIMIT 1 FOR UPDATE"
        )->fetch() ?: null;
    }

    public function nextOpeningVersion(): int
    {
        return 1 + (int)$this->pdo->query("SELECT COALESCE(MAX(source_id), 0) FROM transactions WHERE source_type = 'opening_balance'")->fetchColumn();
    }

    /** Verrou applicatif : sérialise les changements du solde initial. */
    public function lockSettings(): void
    {
        $this->pdo->query("SELECT id FROM settings WHERE setting_key = 'currency' FOR UPDATE")->fetchAll();
    }
}
