<?php
declare(strict_types=1);

// Usage : php bin/reconcile.php   (code de sortie 1 si une incohérence est détectée — utilisable en tâche planifiée)
$ctx = require __DIR__ . '/bootstrap.php';

$issues = (new App\Services\ReconciliationService(new App\Repositories\ReconciliationRepository($ctx['pdo'])))->run();
if (!$issues) {
    echo "Rapprochement OK : aucune incohérence." . PHP_EOL;
    exit(0);
}
foreach ($issues as $i) {
    printf("[%s] %s — %s #%d%s%s\n", $i['code'], $i['message'], $i['ref'], $i['id'],
        $i['expected'] !== null ? " attendu={$i['expected']}" : '', $i['found'] !== null ? " trouvé={$i['found']}" : '');
}
fwrite(STDERR, count($issues) . " incohérence(s) détectée(s)." . PHP_EOL);
exit(1);
