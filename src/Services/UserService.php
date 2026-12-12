<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\ApartmentRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\UserRepository;

final class UserService
{
    public function __construct(
        private UserRepository $users,
        private ApartmentRepository $apartments,
        private AuditLogRepository $audit,
    ) {}

    /** @return array{errors:array<string,string>,data:array} */
    public function validate(array $in, ?array $existing, int $actorId): array
    {
        $e = [];
        $first = trim((string)($in['first_name'] ?? ''));
        $last  = trim((string)($in['last_name'] ?? ''));
        $email = mb_strtolower(trim((string)($in['email'] ?? '')));
        $phone = trim((string)($in['phone'] ?? ''));
        $role  = (string)($in['role'] ?? '');
        $aptId = (int)($in['apartment_id'] ?? 0);
        $active = !empty($in['is_active']);
        $pass  = (string)($in['password'] ?? '');

        if ($first === '' || mb_strlen($first) > 100) $e['first_name'] = 'Prénom obligatoire (100 caractères max).';
        if ($last === ''  || mb_strlen($last) > 100)  $e['last_name']  = 'Nom obligatoire (100 caractères max).';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
            $e['email'] = 'Adresse email invalide.';
        } elseif ($this->users->emailExists($email, $existing ? (int)$existing['id'] : null)) {
            $e['email'] = 'Cette adresse email est déjà utilisée.';
        }
        if ($phone !== '' && !preg_match('/^[0-9+\s().-]{6,30}$/', $phone)) $e['phone'] = 'Numéro de téléphone invalide.';
        if (!in_array($role, ['admin', 'resident'], true)) $e['role'] = 'Rôle invalide.';

        if ($role === 'resident') {
            $apt = $aptId ? $this->apartments->find($aptId) : null;
            if (!$apt || !(int)$apt['is_active']) $e['apartment_id'] = 'Un résident doit être rattaché à un appartement actif.';
        } else {
            $aptId = 0;
        }

        if ($existing === null || $pass !== '') {
            if ($err = PasswordPolicy::check($pass)) $e['password'] = $err;
        }

        // Garde-fou : un administrateur ne peut pas se rétrograder ni se désactiver lui-même.
        if ($existing && (int)$existing['id'] === $actorId && ($role !== 'admin' || !$active)) {
            $e['role'] = 'Vous ne pouvez pas retirer vos propres droits ni désactiver votre compte.';
        }

        return ['errors' => $e, 'data' => [
            'first_name' => $first, 'last_name' => $last, 'email' => $email,
            'phone' => $phone !== '' ? $phone : null, 'role' => $role,
            'apartment_id' => $aptId ?: null, 'is_active' => (int)$active, 'password' => $pass,
        ]];
    }

    public function create(array $data, int $actorId): int
    {
        $data['password'] = password_hash($data['password'], PASSWORD_DEFAULT);
        $id = $this->users->create($data);
        $this->audit->log($actorId, 'user_created', 'user', $id, ['email' => $data['email'], 'role' => $data['role']]);
        return $id;
    }

    public function update(int $id, array $data, int $actorId): void
    {
        $this->users->update($id, $data);
        if ($data['password'] !== '') {
            $this->users->updatePassword($id, password_hash($data['password'], PASSWORD_DEFAULT));
        }
        $this->audit->log($actorId, 'user_updated', 'user', $id, [
            'email' => $data['email'], 'role' => $data['role'], 'is_active' => $data['is_active'],
            'password_reset' => $data['password'] !== '',
        ]);
    }

    /** @return string|null message d'erreur */
    public function toggleActive(int $id, int $actorId): ?string
    {
        $u = $this->users->find($id);
        if (!$u) return 'Utilisateur introuvable.';
        if ($id === $actorId) return 'Vous ne pouvez pas désactiver votre propre compte.';
        $new = !(int)$u['is_active'];
        $this->users->setActive($id, $new);
        $this->audit->log($actorId, $new ? 'user_activated' : 'user_deactivated', 'user', $id);
        return null;
    }
}
