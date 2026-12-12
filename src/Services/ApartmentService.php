<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\ApartmentRepository;
use App\Repositories\AuditLogRepository;

final class ApartmentService
{
    public function __construct(private ApartmentRepository $apartments, private AuditLogRepository $audit) {}

    /** @return array{errors:array<string,string>,data:array} */
    public function validate(array $in, ?int $editingId): array
    {
        $e = [];
        $number = trim((string)($in['apartment_number'] ?? ''));
        $owner  = trim((string)($in['owner_name'] ?? ''));
        $res    = trim((string)($in['resident_name'] ?? ''));
        $phone  = trim((string)($in['phone'] ?? ''));
        $email  = mb_strtolower(trim((string)($in['email'] ?? '')));

        if ($number === '' || mb_strlen($number) > 20 || !preg_match('/^[\p{L}\p{N} \/._-]+$/u', $number)) {
            $e['apartment_number'] = 'Numéro obligatoire (20 caractères max : lettres, chiffres, espace, / . _ -).';
        } elseif ($this->apartments->numberExists($number, $editingId)) {
            $e['apartment_number'] = 'Ce numéro d\'appartement existe déjà.';
        }
        if ($owner === '' || mb_strlen($owner) > 150) $e['owner_name'] = 'Nom du propriétaire obligatoire (150 caractères max).';
        if (mb_strlen($res) > 150) $e['resident_name'] = '150 caractères maximum.';
        if ($phone !== '' && !preg_match('/^[0-9+\s().-]{6,30}$/', $phone)) $e['phone'] = 'Numéro de téléphone invalide.';
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190)) $e['email'] = 'Adresse email invalide.';

        return ['errors' => $e, 'data' => [
            'apartment_number' => $number, 'owner_name' => $owner,
            'resident_name' => $res !== '' ? $res : null, 'phone' => $phone !== '' ? $phone : null,
            'email' => $email !== '' ? $email : null, 'is_active' => 1,
        ]];
    }

    public function create(array $data, int $actorId): int
    {
        $id = $this->apartments->create($data);
        $this->audit->log($actorId, 'apartment_created', 'apartment', $id, ['number' => $data['apartment_number']]);
        return $id;
    }

    public function update(int $id, array $data, int $actorId): void
    {
        $this->apartments->update($id, $data);
        $this->audit->log($actorId, 'apartment_updated', 'apartment', $id, ['number' => $data['apartment_number']]);
    }

    /** Active/désactive (jamais de suppression). @return string|null message d'erreur */
    public function toggleActive(int $id, int $actorId): ?string
    {
        $apt = $this->apartments->find($id);
        if (!$apt) return 'Appartement introuvable.';

        $activate = !(int)$apt['is_active'];
        if (!$activate && $this->apartments->countActiveUsers($id) > 0) {
            return 'Désactivez d\'abord les comptes utilisateurs rattachés à cet appartement.';
        }
        $this->apartments->setActive($id, $activate);
        $this->audit->log($actorId, $activate ? 'apartment_activated' : 'apartment_deactivated', 'apartment', $id);
        return null;
    }

    /** Synthèse financière à partir des lignes de cotisations (calculée, jamais stockée). */
    public function summary(array $contributions, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $currentYm = (int)$now->format('Y') * 12 + (int)$now->format('n');
        $due = $paid = 0.0;
        $overdue = 0;
        foreach ($contributions as $c) {
            $due  += (float)$c['amount'];
            $paid += (float)$c['paid'];
            if ($c['status'] !== 'paid' && ((int)$c['period_year'] * 12 + (int)$c['period_month']) <= $currentYm) {
                $overdue++;
            }
        }
        return [
            'due' => $due, 'paid' => $paid, 'remaining' => max(0.0, $due - $paid),
            'overdue_count' => $overdue, 'up_to_date' => $overdue === 0,
        ];
    }
}
