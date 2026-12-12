<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\AuditLogRepository;
use App\Repositories\ExpenseCategoryRepository;
use App\Repositories\ExpenseRepository;
use App\Repositories\RecurringExpenseRepository;
use App\Support\Money;
use PDOException;

final class RecurringExpenseService
{
    private const STEP = ['monthly' => 1, 'quarterly' => 3, 'yearly' => 12];

    public function __construct(
        private RecurringExpenseRepository $recurring,
        private ExpenseRepository $expenses,
        private ExpenseCategoryRepository $categories,
        private AuditLogRepository $audit,
    ) {}

    /** @return array{errors:array<string,string>,data:array} */
    public function validate(array $in): array
    {
        $e = [];
        $cat   = (int)($in['category_id'] ?? 0);
        $label = trim((string)($in['label'] ?? ''));
        $amt   = Money::parse((string)($in['amount'] ?? ''));
        $freq  = (string)($in['frequency'] ?? '');
        $start = (string)($in['start_date'] ?? '');
        $end   = trim((string)($in['end_date'] ?? ''));

        $c = $cat ? $this->categories->find($cat) : null;
        if (!$c || !(int)$c['is_active']) $e['category_id'] = 'Choisissez une catégorie active.';
        if ($label === '' || mb_strlen($label) > 190) $e['label'] = 'Libellé obligatoire (190 caractères max).';
        if ($amt === null || $amt <= 0) $e['amount'] = 'Montant invalide (nombre positif, 2 décimales max).';
        if (!isset(self::STEP[$freq])) $e['frequency'] = 'Fréquence invalide.';
        $s = self::date($start);
        if (!$s) $e['start_date'] = 'Date de début invalide.';
        $en = null;
        if ($end !== '') {
            $en = self::date($end);
            if (!$en) $e['end_date'] = 'Date de fin invalide.';
            elseif ($s && $en < $s) $e['end_date'] = 'La date de fin doit être postérieure à la date de début.';
        }
        return ['errors' => $e, 'data' => [
            'category_id' => $cat, 'label' => $label, 'amount' => $amt !== null ? Money::toDb($amt) : '0.00',
            'frequency' => $freq, 'start_date' => $start, 'end_date' => $end !== '' ? $end : null,
            'is_active' => !empty($in['is_active']) ? 1 : 0,
        ]];
    }

    public function create(array $data, int $actorId): int
    {
        $id = $this->recurring->create($data);
        $this->audit->log($actorId, 'recurring_expense_created', 'recurring_expense', $id, ['label' => $data['label']]);
        return $id;
    }

    public function update(int $id, array $data, int $actorId): void
    {
        $this->recurring->update($id, $data);
        $this->audit->log($actorId, 'recurring_expense_updated', 'recurring_expense', $id, ['label' => $data['label']]);
    }

    public function toggle(int $id, int $actorId): bool
    {
        $r = $this->recurring->find($id);
        if (!$r) return false;
        $this->recurring->setActive($id, !(int)$r['is_active']);
        $this->audit->log($actorId, (int)$r['is_active'] ? 'recurring_expense_deactivated' : 'recurring_expense_activated', 'recurring_expense', $id);
        return true;
    }

    /** Le modèle doit-il produire une dépense pour ce mois ? (actif, dans sa plage, aligné sur sa fréquence) */
    public function isDue(array $t, int $year, int $month): bool
    {
        if (!(int)$t['is_active']) return false;
        $first = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $last  = $first->modify('last day of this month');
        $start = new \DateTimeImmutable($t['start_date']);
        if ($start > $last) return false;
        if ($t['end_date'] !== null && new \DateTimeImmutable($t['end_date']) < $first) return false;
        $diff = ($year - (int)$start->format('Y')) * 12 + ($month - (int)$start->format('n'));
        return $diff >= 0 && $diff % (self::STEP[$t['frequency']] ?? 1) === 0;
    }

    /** Modèles dus pour le mois, avec indicateur « déjà généré ». */
    public function dueFor(int $year, int $month): array
    {
        $done = array_flip($this->expenses->generatedRecurringIds(sprintf('%04d-%02d-01', $year, $month)));
        $out = [];
        foreach ($this->recurring->allActive() as $t) {
            if ($this->isDue($t, $year, $month)) {
                $t['already'] = isset($done[(int)$t['id']]);
                $out[] = $t;
            }
        }
        return $out;
    }

    /**
     * Génère (après validation du syndic) les dépenses EN ATTENTE des modèles cochés. Jamais deux fois pour une période.
     * @param list<int> $ids
     * @return array{created:int,skipped:int}
     */
    public function generate(int $year, int $month, array $ids, int $actorId): array
    {
        $period = sprintf('%04d-%02d-01', $year, $month);
        $due = [];
        foreach ($this->dueFor($year, $month) as $t) $due[(int)$t['id']] = $t;
        $created = $skipped = 0;

        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $t = $due[$id] ?? null;
            if (!$t || $t['already']) { $skipped++; continue; }
            $startDay = (int)(new \DateTimeImmutable($t['start_date']))->format('j');
            $lastDay  = (int)(new \DateTimeImmutable($period))->modify('last day of this month')->format('j');
            try {
                $eid = $this->expenses->insert([
                    'category_id' => $t['category_id'], 'recurring_expense_id' => $id, 'period' => $period,
                    'label' => $t['label'], 'amount' => $t['amount'],
                    'expense_date' => sprintf('%04d-%02d-%02d', $year, $month, min($startDay, $lastDay)),
                    'status' => 'pending', 'created_by' => $actorId,
                ]);
                $this->audit->log($actorId, 'recurring_expense_generated', 'expense', $eid, ['recurring_id' => $id, 'period' => $period]);
                $created++;
            } catch (PDOException $ex) {
                if ($ex->getCode() !== '23000') throw $ex; // doublon concurrent : la contrainte unique protège
                $skipped++;
            }
        }
        return ['created' => $created, 'skipped' => $skipped];
    }

    private static function date(string $s): ?\DateTimeImmutable
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        return $d && $d->format('Y-m-d') === $s ? $d : null;
    }
}
