<?php
declare(strict_types=1);

namespace App\Support;

/** Mise en forme d'un rapport (modèle de ReportService) : texte affiché (HTML/PDF) et CSV. */
final class ReportExport
{
    /** Valeur affichée : montant « 1 234,50 », date « 31/12/2026 ». */
    public static function display(mixed $v, string $type): string
    {
        return match ($type) {
            'money' => self::money((int)$v),
            // Une ligne de total peut placer son libellé dans la colonne date : seul un vrai Y-m-d est converti.
            'date'  => is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) ? "$m[3]/$m[2]/$m[1]" : (string)($v ?? ''),
            default => (string)($v ?? ''),
        };
    }

    public static function money(int $cents, string $thousands = ' '): string
    {
        return ($cents < 0 ? '-' : '') . number_format(intdiv(abs($cents), 100), 0, '', $thousands) . ',' . sprintf('%02d', abs($cents) % 100);
    }

    /** CSV : blocs successifs séparés par une ligne vide ; montants sans séparateur de milliers (« 1234,50 »). */
    public static function csv(array $report): string
    {
        $lines = [Csv::cell($report['title']), Csv::cell($report['building'] . ' — ' . $report['subtitle']), ''];
        foreach ($report['blocks'] as $b) {
            $lines[] = Csv::cell($b['title']);
            $lines[] = implode(';', array_map(fn($c) => Csv::cell($c[0]), $b['columns']));
            foreach ($b['rows'] as $r) $lines[] = self::csvRow($b['columns'], $r);
            if ($b['rows'] === [] && $b['empty'] !== '') $lines[] = Csv::cell($b['empty']);
            if ($b['total'] !== null) $lines[] = self::csvRow($b['columns'], $b['total']);
            $lines[] = '';
        }
        $lines[] = Csv::cell('Généré le ' . $report['generated_at']);
        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    private static function csvRow(array $columns, array $row): string
    {
        $out = [];
        foreach ($columns as $i => [, $type]) {
            $out[] = Csv::cell($type === 'money' ? self::money((int)$row[$i], '') : self::display($row[$i] ?? '', $type));
        }
        return implode(';', $out);
    }
}
