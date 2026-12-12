<?php
declare(strict_types=1);

// Lance toute la batterie de tests et de contrôles, puis affiche un bilan. Code de sortie 1 au moindre échec.
// Usage (dans le conteneur) : php tests/run_all.php [--quick]      (--quick : saute le test de performance)
// Les tests HTTP ciblent http://localhost (le serveur Apache du conteneur).
$root  = dirname(__DIR__);
$quick = in_array('--quick', $argv, true);

$steps = [
    ['Schéma de la base (contraintes)',        'bin/verify-schema.php',          null],
    ['Authentification et sessions',           'tests/auth_flow.php',            'http://localhost'],
    ['Appartements',                           'tests/apartments_flow.php',      'http://localhost'],
    ['Cotisations et paiements',               'tests/payments_flow.php',        'http://localhost'],
    ['Dépenses et justificatifs',              'tests/expenses_flow.php',        'http://localhost'],
    ['Caisse et rapprochement',                'tests/cash_flow.php',            'http://localhost'],
    ['Tableau de bord',                        'tests/dashboard_flow.php',       'http://localhost'],
    ['Rapports et exports',                    'tests/reports_flow.php',         'http://localhost'],
    ['Sécurité (accès, CSRF, XSS, SQL, en-têtes)', 'tests/security_flow.php',    'http://localhost'],
    ['Invariants financiers (300 opérations)', 'tests/financial_invariants.php', 'http://localhost'],
    ['Sauvegarde et restauration',             'tests/backup_flow.php',          'http://localhost'],
];
if (!$quick) $steps[] = ['Performance (5 ans d\'historique)', 'tests/perf_check.php', 'http://localhost'];
$steps[] = ['Rapprochement financier de la base', 'bin/reconcile.php', null];

$rows = []; $bad = 0; $assertions = 0;
foreach ($steps as [$name, $script, $arg]) {
    $t = microtime(true);
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/$script") . ($arg ? ' ' . escapeshellarg($arg) : '') . ' 2>&1';
    exec($cmd, $out, $code);
    $text = implode("\n", $out); $out = [];
    $n = preg_match('/Tous les tests passent \((\d+)\)/', $text, $m) ? (int)$m[1] : null;
    $ok = $code === 0 && ($n !== null || !str_starts_with($script, 'tests/'));
    if ($n) $assertions += $n;
    if (!$ok) {
        $bad++;
        echo "\n===== ÉCHEC : $name =====\n" . implode("\n", array_slice(preg_grep('/FAIL|échec|Fatal|Exception|Refusé|incohérence/i', explode("\n", $text)) ?: [$text], 0, 12)) . "\n";
    }
    $rows[] = [$ok, $name, $n, microtime(true) - $t];
    printf("%s %-48s %s %5.1f s\n", $ok ? '[OK]  ' : '[FAIL]', $name, $n !== null ? str_pad("($n)", 6) : '      ', microtime(true) - $t);
}
printf("\n%s — %d vérification(s) automatiques, %d suite(s) en échec sur %d.\n", $bad ? 'ÉCHEC' : 'TOUT PASSE', $assertions, $bad, count($steps));
exit($bad ? 1 : 0);
