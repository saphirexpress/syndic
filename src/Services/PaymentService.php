<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\ApartmentRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\ContributionRepository;
use App\Repositories\PaymentRepository;
use App\Repositories\TransactionRepository;
use App\Support\Money;
use PDO;
use Throwable;

/**
 * Enregistrement et annulation des paiements.
 * Toute opération = UNE transaction SQL : paiement + affectations + statuts + écriture de caisse + audit.
 */
final class PaymentService
{
    public const METHODS = ['cash', 'bank_transfer', 'other'];

    public function __construct(
        private PDO $pdo,
        private PaymentRepository $payments,
        private ContributionRepository $contributions,
        private TransactionRepository $transactions,
        private ApartmentRepository $apartments,
        private AuditLogRepository $audit,
    ) {}

    /**
     * @param array $in apartment_id, payment_date, amount, payment_method, notes, alloc[contribution_id => montant]
     * @return array{errors:array<string,string>,id?:int}
     */
    public function record(array $in, int $actorId): array
    {
        $e = [];
        $aptId  = (int)($in['apartment_id'] ?? 0);
        $apt    = $aptId ? $this->apartments->find($aptId) : null;
        $date   = (string)($in['payment_date'] ?? '');
        $method = (string)($in['payment_method'] ?? '');
        $notes  = trim((string)($in['notes'] ?? ''));
        $amount = Money::parse((string)($in['amount'] ?? ''));

        if (!$apt || !(int)$apt['is_active']) $e['apartment_id'] = 'Choisissez un appartement actif.';
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            $e['payment_date'] = 'Date invalide.';
        } elseif ($d > new \DateTimeImmutable('today')) {
            $e['payment_date'] = 'La date de paiement ne peut pas être dans le futur.';
        }
        if ($amount === null || $amount <= 0) $e['amount'] = 'Montant invalide (nombre positif, 2 décimales max).';
        if (!in_array($method, self::METHODS, true)) $e['payment_method'] = 'Mode de paiement invalide.';
        if (mb_strlen($notes) > 1000) $e['notes'] = '1000 caractères maximum.';

        // Affectations explicites : contribution => centimes
        $alloc = [];
        foreach ((array)($in['alloc'] ?? []) as $cid => $val) {
            if (trim((string)$val) === '') continue;
            $c = Money::parse((string)$val);
            if (!ctype_digit((string)$cid) || $c === null || $c <= 0) {
                $e['alloc'] = 'Montant d\'affectation invalide.';
                continue;
            }
            $alloc[(int)$cid] = $c;
        }
        if (!$alloc && !isset($e['alloc'])) {
            $e['alloc'] = 'Répartissez le paiement sur au moins une cotisation.';
        }
        if ($amount !== null && $alloc && !isset($e['alloc']) && array_sum($alloc) !== $amount) {
            $e['alloc'] = sprintf('Le total réparti (%s DH) doit être égal au montant du paiement (%s DH).',
                number_format(array_sum($alloc) / 100, 2, ',', ' '), number_format($amount / 100, 2, ',', ' '));
        }
        if ($e) return ['errors' => $e];

        $this->pdo->beginTransaction();
        try {
            $locked = $this->contributions->lockForApartment(array_keys($alloc), $aptId);
            foreach ($alloc as $cid => $cents) {
                if (!isset($locked[$cid])) {
                    $this->pdo->rollBack();
                    return ['errors' => ['alloc' => 'Une cotisation choisie n\'appartient pas à cet appartement.']];
                }
                $remaining = Money::fromDb($locked[$cid]['amount']) - Money::fromDb($locked[$cid]['paid']);
                if ($cents > $remaining) {
                    $this->pdo->rollBack();
                    return ['errors' => ['alloc' => sprintf('Affectation supérieure au reste dû (%s DH) pour %02d/%d.',
                        number_format(max(0, $remaining) / 100, 2, ',', ' '), $locked[$cid]['period_month'], $locked[$cid]['period_year'])]];
                }
            }

            $id  = $this->payments->insert('TMP-' . bin2hex(random_bytes(8)), $date, Money::toDb($amount), $method, $aptId,
                $notes !== '' ? $notes : null, $actorId);
            $ref = sprintf('REC-%s-%05d', $d->format('Y'), $id);
            $this->payments->setReference($id, $ref);

            foreach ($alloc as $cid => $cents) {
                $this->payments->insertAllocation($id, $cid, Money::toDb($cents));
                $this->contributions->refreshStatus($cid);
            }

            $this->transactions->insert('income', 'payment', $id,
                sprintf('Cotisation — appartement %s — %s', $apt['apartment_number'], $ref), Money::toDb($amount), $date, $actorId);
            $this->audit->log($actorId, 'payment_recorded', 'payment', $id, [
                'reference' => $ref, 'apartment_id' => $aptId, 'amount' => Money::toDb($amount), 'allocations' => count($alloc),
            ]);
            $this->pdo->commit();
            return ['errors' => [], 'id' => $id];
        } catch (Throwable $t) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $t;
        }
    }

    /** Annule un paiement : conserve l'historique, recalcule les statuts, écriture inverse en caisse. @return string|null erreur */
    public function cancel(int $paymentId, string $reason, int $actorId): ?string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) return 'Le motif d\'annulation est obligatoire (255 caractères max).';

        $this->pdo->beginTransaction();
        try {
            $p = $this->payments->find($paymentId, true);
            if (!$p) { $this->pdo->rollBack(); return 'Paiement introuvable.'; }
            if ($p['status'] !== 'valid') { $this->pdo->rollBack(); return 'Ce paiement est déjà annulé.'; }

            $orig = $this->transactions->findBySource('income', 'payment', $paymentId);
            if (!$orig) throw new \RuntimeException("Écriture de caisse introuvable pour le paiement $paymentId.");

            $this->payments->markCancelled($paymentId, $actorId, $reason);
            foreach ($this->payments->allocations($paymentId) as $a) {
                $this->contributions->refreshStatus((int)$a['contribution_id']);
            }
            $this->transactions->insert('expense', 'reversal', (int)$orig['id'],
                sprintf('Annulation — %s — %s', $p['payment_reference'], $reason), $p['amount'], date('Y-m-d'), $actorId);
            $this->audit->log($actorId, 'payment_cancelled', 'payment', $paymentId, [
                'reference' => $p['payment_reference'], 'amount' => $p['amount'], 'reason' => $reason,
            ]);
            $this->pdo->commit();
            return null;
        } catch (Throwable $t) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $t;
        }
    }
}
