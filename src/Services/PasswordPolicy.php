<?php
declare(strict_types=1);

namespace App\Services;

final class PasswordPolicy
{
    public const MIN_LENGTH = 10;

    /** @return string|null message d'erreur, ou null si valide */
    public static function check(string $password): ?string
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return 'Le mot de passe doit contenir au moins ' . self::MIN_LENGTH . ' caractères.';
        }
        if (!preg_match('/\pL/u', $password) || !preg_match('/\d/', $password)) {
            return 'Le mot de passe doit contenir au moins une lettre et un chiffre.';
        }
        return null;
    }
}
