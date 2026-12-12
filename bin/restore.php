<?php
declare(strict_types=1);

// Restauration. Usage :
//   php bin/restore.php FICHIER.sql[.gz] [--force]
// SANS --force, refuse si la base cible contient déjà des tables (rien n'est modifié).
// AVEC --force, les tables de la sauvegarde sont supprimées puis recréées : à réserver à une base à remplacer.
// Pour tester sans risque, restaurer dans une autre base : DB_DATABASE=syndic_test php bin/restore.php FICHIER
// Après restauration : php bin/reconcile.php (cohérence financière) puis php bin/preflight.php.
use App\Database\DumpRestorer;

$ctx  = require __DIR__ . '/bootstrap.php';
$file = $argv[1] ?? '';
if ($file === '' || str_starts_with($file, '--')) {
    fwrite(STDERR, "Usage : php bin/restore.php FICHIER.sql[.gz] [--force]" . PHP_EOL);
    exit(2);
}
$force = in_array('--force', $argv, true);
$db    = $ctx['config']['db'];

$sum = DumpRestorer::verifyChecksum($file);
if ($sum === false) {
    fwrite(STDERR, "Refusé : l'empreinte SHA-256 ne correspond pas, le fichier est corrompu ou modifié." . PHP_EOL);
    exit(1);
}
echo $sum === null ? "Avertissement : pas de fichier .sha256, intégrité non vérifiée." . PHP_EOL : "Intégrité SHA-256 : OK" . PHP_EOL;

$restorer = new DumpRestorer($ctx['pdo']);
$existing = $restorer->existingTables();
if ($existing && !$force) {
    fwrite(STDERR, sprintf("Refusé : la base « %s » (%s) contient déjà %d table(s). Ajoutez --force pour la remplacer.\n", $db['database'], $db['host'], count($existing)));
    exit(1);
}

try {
    $sql = DumpRestorer::read($file);
    printf("Restauration dans « %s » sur %s…\n", $db['database'], $db['host']);
    $r = $restorer->restore($sql);
} catch (Throwable $e) {
    fwrite(STDERR, 'Échec de la restauration : ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$bad = 0;
foreach ($r['expected'] as $table => $n) {
    $got = (int)$ctx['pdo']->query('SELECT COUNT(*) FROM `' . str_replace('`', '``', $table) . '`')->fetchColumn();
    if ($got !== $n) { $bad++; fwrite(STDERR, "Écart sur $table : attendu $n, restauré $got\n"); }
}
printf("%d instruction(s) exécutée(s), %d table(s) contrôlée(s).\n", $r['statements'], count($r['expected']));
if ($bad) { fwrite(STDERR, "$bad table(s) avec un nombre de lignes différent." . PHP_EOL); exit(1); }
echo "Nombre de lignes de chaque table conforme à la sauvegarde. Lancez maintenant : php bin/reconcile.php" . PHP_EOL;
exit(0);
