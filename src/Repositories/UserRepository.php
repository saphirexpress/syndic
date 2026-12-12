<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class UserRepository
{
    public function __construct(private PDO $pdo) {}

    public function find(int $id): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    public function findByEmail(string $email): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM users WHERE email = ?');
        $s->execute([$email]);
        return $s->fetch() ?: null;
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        $s = $this->pdo->prepare('SELECT 1 FROM users WHERE email = ? AND id <> ?');
        $s->execute([$email, $exceptId ?? 0]);
        return (bool)$s->fetchColumn();
    }

    public function all(): array
    {
        return $this->pdo->query(
            'SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.role, u.is_active, u.apartment_id,
                    a.apartment_number
             FROM users u LEFT JOIN apartments a ON a.id = u.apartment_id
             ORDER BY u.role, u.last_name, u.first_name'
        )->fetchAll();
    }

    public function create(array $d): int
    {
        $s = $this->pdo->prepare(
            'INSERT INTO users (apartment_id, first_name, last_name, email, phone, password, role, is_active)
             VALUES (:apartment_id, :first_name, :last_name, :email, :phone, :password, :role, :is_active)'
        );
        $s->execute([
            'apartment_id' => $d['apartment_id'], 'first_name' => $d['first_name'], 'last_name' => $d['last_name'],
            'email' => $d['email'], 'phone' => $d['phone'], 'password' => $d['password'],
            'role' => $d['role'], 'is_active' => $d['is_active'],
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function update(int $id, array $d): void
    {
        $s = $this->pdo->prepare(
            'UPDATE users SET apartment_id = :apartment_id, first_name = :first_name, last_name = :last_name,
                    email = :email, phone = :phone, role = :role, is_active = :is_active WHERE id = :id'
        );
        $s->execute([
            'apartment_id' => $d['apartment_id'], 'first_name' => $d['first_name'], 'last_name' => $d['last_name'],
            'email' => $d['email'], 'phone' => $d['phone'], 'role' => $d['role'], 'is_active' => $d['is_active'],
            'id' => $id,
        ]);
    }

    public function updateProfile(int $id, string $first, string $last, ?string $phone): void
    {
        $s = $this->pdo->prepare('UPDATE users SET first_name = ?, last_name = ?, phone = ? WHERE id = ?');
        $s->execute([$first, $last, $phone, $id]);
    }

    public function updatePassword(int $id, string $hash): void
    {
        $s = $this->pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
        $s->execute([$hash, $id]);
    }

    public function setActive(int $id, bool $active): void
    {
        $s = $this->pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?');
        $s->execute([(int)$active, $id]);
    }
}
