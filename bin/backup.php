<?php
declare(strict_types=1);

// Sauvegarde de la base (justificatifs inclus, stockés en base). Usage :
//   php bin/backup.php [--out=DOSSIER] [--keep=14]
// Dossier par défaut : BACKUP_DIR ou storage/backups (hors de public/). Fichiers en 0600.
// Code de sortie 0 = succès, 1 = échec (utilisable en tâche planifiée).
$ctx  = require __DIR__ . '/bootstrap.php';
$opts = getopt('', ['out:', 'keep:']);

$cfg  = $ctx['config'];
$out  = rtrim((string)($opts['out'] ?? getenv('BACKUP_DIR') ?: $ctx['root'] . '/storage/backups'), '/\\');
$keep = max(1, (int)($opts['keep'] ?? 14));

if (!is_dir($out) && !@mkdir($out, 0700, true)) {
    fwrite(STDERR, "Impossible de créer le dossier de sauvegarde : $out" . PHP_EOL);
    exit(1);
}
$real = realpath($out);
$public = realpath($ctx['root'] . '/public');
if ($real !== false && $public !== false && str_starts_with($real . DIRECTORY_SEPARATOR, $public . DIRECTORY_SEPARATOR)) {
    fwrite(STDERR, "Refusé : le dossier de sauvegarde est dans public/ (téléchargeable par n'importe qui)." . PHP_EOL);
    exit(1);
}

$stamp = date('Ymd-His');
$gz    = function_exists('gzopen');
$file  = "$out/syndic-$stamp.sql" . ($gz ? '.gz' : '');

try {
    $h = $gz ? gzopen($file, 'wb9') : fopen($file, 'wb');
    if (!$h) throw new RuntimeException("Impossible d'écrire $file");
    @chmod($file, 0600);
    $write = $gz ? 'gzwrite' : 'fwrite';
    $counts = (new App\Database\DumpWriter($ctx['pdo'], $cfg['db']['database']))->write(function (string $chunk) use ($h, $write) { $write($h, $chunk); });
    $gz ? gzclose($h) : fclose($h);

    $sum = hash_file('sha256', $file);
    file_put_contents($file . '.sha256', "$sum  " . basename($file) . "\n");
    @chmod($file . '.sha256', 0600);
    printf("Base : %s (%d tables, %d lignes) → %s (%s Ko)\n", $cfg['db']['database'], count($counts), array_sum($counts), $file, number_format(filesize($file) / 1024, 1, ',', ' '));
    echo "SHA-256 : $sum" . PHP_EOL;
} catch (Throwable $e) {
    @unlink($file); @unlink($file . '.sha256');
    fwrite(STDERR, 'Échec de la sauvegarde : ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

// Les justificatifs sont dans la table receipt_files : ils font partie de la sauvegarde SQL ci-dessus.

// Rotation : on garde les $keep sauvegardes de base les plus récentes (et les archives de justificatifs correspondantes).
$dumps = glob("$out/syndic-*.sql*") ?: [];
$dumps = array_values(array_filter($dumps, fn($f) => !str_ends_with($f, '.sha256')));
rsort($dumps, SORT_STRING);
foreach (array_slice($dumps, $keep) as $old) {
    preg_match('/syndic-(\d{8}-\d{6})\.sql/', $old, $m);
    foreach (array_merge([$old, $old . '.sha256'], glob("$out/receipts-{$m[1]}.tar*") ?: []) as $f) @unlink($f);
    echo 'Supprimé (rotation) : ' . basename($old) . PHP_EOL;
}
exit(0);
