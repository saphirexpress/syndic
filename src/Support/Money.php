<?php
declare(strict_types=1);

namespace App\Support;

/** Montants manipulés en centimes (entiers) : aucune erreur d'arrondi flottant. */
final class Money
{
    /** "100", "100.5", "100,50" → 10050 ; null si invalide ou négatif. */
    public static function parse(string $s): ?int
    {
        $s = str_replace([' ', ','], ['', '.'], trim($s));
        if (!preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/', $s, $m)) {
            return null;
        }
        return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '0', 2, '0');
    }

    /** Valeur DECIMAL renvoyée par MySQL ("100.00") → centimes. */
    public static function fromDb(string|int|float|null $v): int
    {
        $s = (string)($v ?? '0');
        $neg = str_starts_with($s, '-');
        $s = ltrim($s, '-');
        [$i, $d] = array_pad(explode('.', $s, 2), 2, '0');
        $c = (int)$i * 100 + (int)str_pad(substr($d, 0, 2), 2, '0');
        return $neg ? -$c : $c;
    }

    /** Centimes → chaîne DECIMAL pour MySQL ("100.00"). */
    public static function toDb(int $cents): string
    {
        return sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100);
    }
}
