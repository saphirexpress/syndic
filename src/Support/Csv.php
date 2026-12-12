<?php
declare(strict_types=1);

namespace App\Support;

/** CSV compatible Excel français : séparateur « ; », BOM UTF-8, protection contre l'injection de formules. */
final class Csv
{
    public static function cell(string|int|float|null $v): string
    {
        $s = (string)($v ?? '');
        // Une cellule commençant par = + - @ (ou tabulation/retour) serait interprétée comme formule par un tableur.
        if ($s !== '' && strpbrk($s[0], "=+-@\t\r") !== false && !preg_match('/^-?\d+([.,]\d+)?$/', $s)) {
            $s = "'" . $s;
        }
        return '"' . str_replace('"', '""', $s) . '"';
    }

    /** @param list<list<string|int|float|null>> $rows */
    public static function render(array $headers, array $rows): string
    {
        $lines = [implode(';', array_map([self::class, 'cell'], $headers))];
        foreach ($rows as $r) {
            $lines[] = implode(';', array_map([self::class, 'cell'], $r));
        }
        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }
}
