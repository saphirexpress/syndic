<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Export Excel (.xlsx) sans dépendance : un classeur d'une feuille, écrit en XML + archive ZIP « stockée »
 * (sans compression, donc sans extension zip/zlib : compatible avec tout hébergement mutualisé).
 * Les textes sont des chaînes littérales (jamais des formules) ; les montants sont de vrais nombres.
 */
final class Xlsx
{
    private const S_BOLD = 1, S_MONEY = 2, S_BOLD_MONEY = 3, S_TITLE = 4, S_HEADER = 5;

    public static function build(array $report): string
    {
        $rows = [];
        $rows[] = [[$report['title'], 'text', self::S_TITLE]];
        $rows[] = [[$report['building'] . ' — ' . $report['subtitle'], 'text', 0]];
        $rows[] = [];
        $maxCols = 1;
        foreach ($report['blocks'] as $b) {
            $maxCols = max($maxCols, count($b['columns']));
            $rows[] = [[$b['title'], 'text', self::S_BOLD]];
            $rows[] = array_map(fn($c) => [$c[0], 'text', self::S_HEADER], $b['columns']);
            foreach ($b['rows'] as $r) $rows[] = self::cells($b['columns'], $r, false);
            if ($b['rows'] === [] && $b['empty'] !== '') $rows[] = [[$b['empty'], 'text', 0]];
            if ($b['total'] !== null) $rows[] = self::cells($b['columns'], $b['total'], true);
            $rows[] = [];
        }
        $rows[] = [['Généré le ' . $report['generated_at'], 'text', 0]];

        $xml = '';
        foreach ($rows as $i => $cells) {
            $n = $i + 1;
            $xml .= '<row r="' . $n . '">';
            foreach ($cells as $j => [$v, $type, $style]) {
                $ref = self::col($j) . $n;
                if ($type === 'number') {
                    $xml .= '<c r="' . $ref . '" s="' . $style . '"><v>' . $v . '</v></c>';
                } else {
                    $xml .= '<c r="' . $ref . '" t="inlineStr" s="' . $style . '"><is><t xml:space="preserve">' . self::esc((string)$v) . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }

        $cols = '<col min="1" max="1" width="34" customWidth="1"/>';
        if ($maxCols > 1) $cols .= '<col min="2" max="' . $maxCols . '" width="18" customWidth="1"/>';
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

        return self::zip([
            '[Content_Types].xml' => $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => $head . '<workbook xmlns="' . $ns . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Rapport" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => $head . '<styleSheet xmlns="' . $ns . '">'
                . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
                . '<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font></fonts>'
                . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
                . '<fill><patternFill patternType="solid"><fgColor rgb="FFE9ECEF"/><bgColor indexed="64"/></patternFill></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="6">'
                . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                . '<xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
                . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
                . '</cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => $head . '<worksheet xmlns="' . $ns . '"><cols>' . $cols . '</cols><sheetData>' . $xml . '</sheetData></worksheet>',
        ]);
    }

    /** @return list<array{0:mixed,1:string,2:int}> */
    private static function cells(array $columns, array $row, bool $bold): array
    {
        $out = [];
        foreach ($columns as $i => [, $type]) {
            $v = $row[$i] ?? '';
            if ($type === 'money') {
                $out[] = [Money::toDb((int)$v), 'number', $bold ? self::S_BOLD_MONEY : self::S_MONEY];
            } else {
                $out[] = [ReportExport::display($v, $type), 'text', $bold ? self::S_BOLD : 0];
            }
        }
        return $out;
    }

    private static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
        return $s;
    }

    private static function esc(string $s): string
    {
        $s = preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $s) ?? '';
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** Archive ZIP sans compression (méthode « stored »). @param array<string,string> $files */
    private static function zip(array $files): string
    {
        $data = ''; $central = ''; $n = 0;
        $date = ((2024 - 1980) << 9) | (1 << 5) | 1;
        foreach ($files as $name => $content) {
            $crc = crc32($content); $len = strlen($content); $off = strlen($data);
            $data .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, 0, $date, $crc, $len, $len, strlen($name), 0) . $name . $content;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, 0, $date, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, $off) . $name;
            $n++;
        }
        return $data . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($central), strlen($data), 0);
    }
}
