<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\AuditLogRepository;
use App\Repositories\ExpenseCategoryRepository;
use App\Repositories\ExpenseRepository;
use App\Repositories\TransactionRepository;
use App\Support\Money;
use App\Support\ReceiptStorage;
use PDO;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;

/**
 * Règle comptable : une dépense « pending » ne touche pas la caisse ; seule une dépense « paid » génère
 * une sortie. Annuler une dépense payée ajoute une écriture inverse (jamais de modification d'écriture).
 */
final class ExpenseService
{
    public function __construct(
        private PDO $pdo,
        private ExpenseRepository $expenses,
        private ExpenseCategoryRepository $categories,
        private TransactionRepository $transactions,
        private AuditLogRepository $audit,
        private ReceiptStorage $storage,
    ) {}

    /** @return array{errors:array<string,string>,data:array,mime:?string} */
    public function validate(array $in, ?UploadedFileInterface $file): array
    {
        $e = [];
        $cat    = (int)($in['category_id'] ?? 0);
        $label  = trim((string)($in['label'] ?? ''));
        $desc   = trim((string)($in['description'] ?? ''));
        $buyer  = trim((string)($in['purchased_by'] ?? ''));
        $amount = Money::parse((string)($in['amount'] ?? ''));
        $date   = (string)($in['expense_date'] ?? '');

        $c = $cat ? $this->categories->find($cat) : null;
        if (!$c || !(int)$c['is_active']) $e['category_id'] = 'Choisissez une catégorie active.';
        if ($label === '' || mb_strlen($label) > 190) $e['label'] = 'Libellé obligatoire (190 caractères max).';
        if (mb_strlen($desc) > 2000) $e['description'] = '2000 caractères maximum.';
        if (mb_strlen($buyer) > 150) $e['purchased_by'] = '150 caractères maximum.';
        if ($amount === null || $amount <= 0) $e['amount'] = 'Montant invalide (nombre positif, 2 décimales max).';
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            $e['expense_date'] = 'Date invalide.';
        } elseif ($d > new \DateTimeImmutable('today')) {
            $e['expense_date'] = 'La date ne peut pas être dans le futur.';
        }

        $v = $this->storage->validate($file);
        if (isset($v['error'])) $e['receipt'] = $v['error'];

        return ['errors' => $e, 'mime' => $v['mime'] ?? null, 'data' => [
            'category_id' => $cat, 'label' => $label, 'description' => $desc !== '' ? $desc : null,
            'purchased_by' => $buyer !== '' ? $buyer : null, 'amount' => $amount !== null ? Money::toDb($amount) : '0.00',
            'expense_date' => $date,
        ]];
    }

    /** Crée une dépense ; si $payNow, la paie (sortie de caisse) dans la même transaction SQL. */
    public function create(array $data, ?UploadedFileInterface $file, ?string $mime, bool $payNow, int $actorId): int
    {
        $stored = $file && $mime ? $this->storage->store($file, $mime) : null;
        $this->pdo->beginTransaction();
        try {
            $id = $this->expenses->insert($data + [
                'status' => $payNow ? 'paid' : 'pending', 'paid_at' => $payNow ? $data['expense_date'] : null,
                'receipt_path' => $stored, 'receipt_original_name' => $stored ? $this->safeName($file) : null,
                'receipt_mime' => $stored ? $mime : null, 'created_by' => $actorId,
            ]);
            if ($payNow) {
                $this->transactions->insert('expense', 'expense', $id, 'Dépense — ' . $data['label'], $data['amount'], $data['expense_date'], $actorId);
            }
            $this->audit->log($actorId, 'expense_created', 'expense', $id, ['label' => $data['label'], 'amount' => $data['amount'], 'paid' => $payNow]);
            $this->pdo->commit();
            return $id;
        } catch (Throwable $t) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->storage->delete($stored);
            throw $t;
        }
    }

    /** Modifie une dépense EN ATTENTE uniquement. @return string|null erreur */
    public function update(int $id, array $data, ?UploadedFileInterface $file, ?string $mime, int $actorId): ?string
    {
        $stored = $file && $mime ? $this->storage->store($file, $mime) : null;
        $this->pdo->beginTransaction();
        try {
            $cur = $this->expenses->find($id, true);
            if (!$cur) { $this->pdo->rollBack(); $this->storage->delete($stored); return 'Dépense introuvable.'; }
            if ($cur['status'] !== 'pending') {
                $this->pdo->rollBack(); $this->storage->delete($stored);
                return 'Seule une dépense en attente peut être modifiée. Pour corriger une dépense payée, annulez-la puis recréez-la.';
            }
            $this->expenses->update($id, $data + [
                'receipt_path' => $stored ?? $cur['receipt_path'],
                'receipt_original_name' => $stored ? $this->safeName($file) : $cur['receipt_original_name'],
                'receipt_mime' => $stored ? $mime : $cur['receipt_mime'],
            ]);
            $this->audit->log($actorId, 'expense_updated', 'expense', $id, ['label' => $data['label'], 'amount' => $data['amount']]);
            $this->pdo->commit();
        } catch (Throwable $t) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->storage->delete($stored);
            throw $t;
        }
        if ($stored) $this->storage->delete($cur['receipt_path']);
        return null;
    }

    /** Marque payée : sortie de caisse dans la même transaction. @return string|null erreur */
    public function markPaid(int $id, string $paidDate, int $actorId): ?string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $paidDate);
        if (!$d || $d->format('Y-m-d') !== $paidDate) return 'Date de paiement invalide.';
        if ($d > new \DateTimeImmutable('today')) return 'La date de paiement ne peut pas être dans le futur.';

        $this->pdo->beginTransaction();
        try {
            $x = $this->expenses->find($id, true);
            if (!$x) { $this->pdo->rollBack(); return 'Dépense introuvable.'; }
            if ($x['status'] !== 'pending') { $this->pdo->rollBack(); return 'Seule une dépense en attente peut être payée.'; }

            $this->expenses->markPaid($id, $paidDate);
            $this->transactions->insert('expense', 'expense', $id, 'Dépense — ' . $x['label'], $x['amount'], $paidDate, $actorId);
            $this->audit->log($actorId, 'expense_paid', 'expense', $id, ['amount' => $x['amount'], 'paid_at' => $paidDate]);
            $this->pdo->commit();
            return null;
        } catch (Throwable $t) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $t;
        }
    }

    /** Annule (pending : sans effet de caisse ; paid : écriture inverse). @return string|null erreur */
    public function cancel(int $id, string $reason, int $actorId): ?string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) return 'Le motif d\'annulation est obligatoire (255 caractères max).';

        $this->pdo->beginTransaction();
        try {
            $x = $this->expenses->find($id, true);
            if (!$x) { $this->pdo->rollBack(); return 'Dépense introuvable.'; }
            if ($x['status'] === 'cancelled') { $this->pdo->rollBack(); return 'Cette dépense est déjà annulée.'; }

            if ($x['status'] === 'paid') {
                $orig = $this->transactions->findBySource('expense', 'expense', $id);
                if (!$orig) throw new \RuntimeException("Écriture de caisse introuvable pour la dépense $id.");
                $this->transactions->insert('income', 'reversal', (int)$orig['id'],
                    sprintf('Annulation dépense — %s — %s', $x['label'], $reason), $x['amount'], date('Y-m-d'), $actorId);
            }
            $this->expenses->markCancelled($id, $actorId, $reason);
            $this->audit->log($actorId, 'expense_cancelled', 'expense', $id, ['was' => $x['status'], 'amount' => $x['amount'], 'reason' => $reason]);
            $this->pdo->commit();
            return null;
        } catch (Throwable $t) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $t;
        }
    }

    private function safeName(?UploadedFileInterface $f): ?string
    {
        $n = preg_replace('/[^\p{L}\p{N} ._-]/u', '_', (string)$f?->getClientFilename());
        return $n !== '' ? mb_substr($n, 0, 200) : null;
    }
}
