<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\AuditLogRepository;
use App\Repositories\CashRepository;
use App\Repositories\TransactionRepository;
use App\Support\Money;
use PDO;
use Throwable;

final class CashService
{
    public const PER_PAGE = 50;

    public function __construct(
        private PDO $pdo,
        private CashRepository $cash,
        private TransactionRepository $transactions,
        private AuditLogRepository $audit,
    ) {}

    /** Solde actuel = solde initial + entrées − sorties, calculé depuis le journal. Montants en centimes. */
    public function summary(): array
    {
        $t = $this->cash->totals();
        return [
            'opening' => Money::fromDb($t['opening']), 'income' => Money::fromDb($t['income']),
            'expense' => Money::fromDb($t['expense']), 'balance' => Money::fromDb($t['balance']),
        ];
    }

    /** @return array{error?:string} montants en centimes signés ; 0 = pas de solde initial */
    public function setOpeningBalance(int $signedCents, string $date, int $actorId): array
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) return ['error' => 'Date invalide.'];
        if ($d > new \DateTimeImmutable('today')) return ['error' => 'La date ne peut pas être dans le futur.'];
        if (abs($signedCents) > 99_999_999_999) return ['error' => 'Montant trop élevé.'];

        $this->pdo->beginTransaction();
        try {
            $this->cash->lockSettings();
            $cur = $this->cash->currentOpening();
            $curSigned = $cur ? ($cur['transaction_type'] === 'income' ? 1 : -1) * Money::fromDb($cur['amount']) : null;

            if ($cur === null && $signedCents === 0) { $this->pdo->rollBack(); return ['error' => 'Aucun solde initial à enregistrer (montant nul).']; }
            if ($cur !== null && $curSigned === $signedCents && $cur['transaction_date'] === $date) {
                $this->pdo->rollBack(); return ['error' => 'Le solde initial est déjà celui-ci : aucun changement.'];
            }

            if ($cur !== null) {
                // Correction : l'écriture existante n'est jamais modifiée, elle est annulée par une écriture inverse.
                $this->transactions->insert($cur['transaction_type'] === 'income' ? 'expense' : 'income', 'reversal', (int)$cur['id'],
                    'Annulation solde initial (correction)', $cur['amount'], $cur['transaction_date'], $actorId);
            }
            if ($signedCents !== 0) {
                $this->transactions->insert($signedCents > 0 ? 'income' : 'expense', 'opening_balance', $this->cash->nextOpeningVersion(),
                    'Solde initial', Money::toDb(abs($signedCents)), $date, $actorId);
            }
            $this->audit->log($actorId, 'opening_balance_set', 'transaction', null, [
                'previous' => $curSigned !== null ? Money::toDb($curSigned) : null, 'new' => Money::toDb($signedCents), 'date' => $date,
            ]);
            $this->pdo->commit();
            return [];
        } catch (Throwable $t) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $t;
        }
    }

    /**
     * Récapitulatif mensuel avec report du solde : l'ouverture d'un mois = la clôture du mois précédent.
     * @return list<array{ym:string,opening:int,opening_adj:int,income:int,expense:int,closing:int}> du plus récent au plus ancien
     */
    public function monthly(int $limit = 36): array
    {
        // Le report est calculé sur tout l'historique ; seul l'affichage est tronqué.
        return array_reverse(array_slice($this->monthlyAscending(), -$limit));
    }

    /** Solde de clôture par mois d'activité ('YYYY-MM' => centimes), du plus ancien au plus récent. */
    public function closingByMonth(): array
    {
        $out = [];
        foreach ($this->monthlyAscending() as $r) $out[$r['ym']] = $r['closing'];
        return $out;
    }

    /** Masque, pour un résident, l'identité des paiements et les motifs d'annulation. */
    public static function anonymizeRow(array $r): array
    {
        if ($r['source_type'] === 'payment') {
            $r['label'] = 'Cotisation encaissée';
        } elseif ($r['source_type'] === 'reversal') {
            $r['label'] = $r['orig_source'] === 'opening_balance' ? 'Correction du solde initial' : 'Écriture d\'annulation';
        }
        return $r;
    }

    private function monthlyAscending(): array
    {
        $out = [];
        $running = 0;
        foreach ($this->cash->monthly() as $r) {
            $opening = $running;
            $adj = Money::fromDb($r['opening_adj']);
            $inc = Money::fromDb($r['income']);
            $exp = Money::fromDb($r['expense']);
            $running = $opening + $adj + $inc - $exp;
            $out[] = ['ym' => $r['ym'], 'opening' => $opening, 'opening_adj' => $adj, 'income' => $inc, 'expense' => $exp, 'closing' => $running];
        }
        return $out;
    }
}
