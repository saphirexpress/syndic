<?php
declare(strict_types=1);

// Usage : php bin/verify-schema.php  — vérifie le schéma ; les tests d'écriture sont annulés (rollback).
$ctx = require __DIR__ . '/bootstrap.php';
/** @var PDO $pdo */
$pdo = $ctx['pdo'];
$db  = $ctx['config']['db']['database'];
$fail = 0;

$check = function (string $name, bool $ok) use (&$fail) {
    echo ($ok ? '[OK]   ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$ok) $fail++;
};

// 1. Tables : InnoDB + utf8mb4
$tables = ['users','apartments','contributions','payments','payment_allocations','expense_categories',
           'recurring_expenses','expenses','transactions','settings','audit_logs'];
$q = $pdo->prepare('SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
foreach ($tables as $t) {
    $q->execute([$db, $t]);
    $r = $q->fetch();
    $check("table $t : InnoDB + utf8mb4", $r && $r['ENGINE'] === 'InnoDB' && str_starts_with($r['TABLE_COLLATION'], 'utf8mb4'));
}

// 2. Aucun FLOAT/DOUBLE ; montants en DECIMAL(12,2)
$bad = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND DATA_TYPE IN ('float','double')");
$bad->execute([$db]);
$check('aucun FLOAT/DOUBLE', (int)$bad->fetchColumn() === 0);
foreach ([['contributions','amount'],['payments','amount'],['payment_allocations','allocated_amount'],
          ['recurring_expenses','amount'],['expenses','amount'],['transactions','amount']] as [$t, $c]) {
    $x = $pdo->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=?');
    $x->execute([$db, $t, $c]);
    $check("$t.$c = decimal(12,2)", $x->fetchColumn() === 'decimal(12,2)');
}

// 3. Clés étrangères attendues
$fk = $pdo->prepare('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=?');
$fk->execute([$db]);
$check('clés étrangères présentes (14 attendues)', (int)$fk->fetchColumn() === 14);

// 4. Tests de contraintes (dans une transaction annulée)
$expectFail = function (string $name, callable $fn) use ($pdo, $check) {
    $pdo->exec('SAVEPOINT t');
    try { $fn(); $check($name, false); }
    catch (PDOException) { $check($name, true); }
    $pdo->exec('ROLLBACK TO SAVEPOINT t');
};

$pdo->beginTransaction();
$pdo->exec("INSERT INTO apartments (apartment_number, owner_name) VALUES ('VERIF-1', 'x')");
$apt = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO users (first_name,last_name,email,password,role) VALUES ('a','b','verify-admin@example.test','x','admin')");
$usr = (int)$pdo->lastInsertId();

$expectFail('apartment_number unique', fn() => $pdo->exec("INSERT INTO apartments (apartment_number, owner_name) VALUES ('VERIF-1','y')"));
$expectFail('résident sans appartement refusé', fn() => $pdo->exec("INSERT INTO users (first_name,last_name,email,password,role) VALUES ('a','b','r@example.test','x','resident')"));
$expectFail('FK users.apartment_id', fn() => $pdo->exec("INSERT INTO users (apartment_id,first_name,last_name,email,password) VALUES (999999,'a','b','fk@example.test','x')"));

$pdo->exec("INSERT INTO contributions (apartment_id, period_month, period_year, amount) VALUES ($apt, 12, 2026, 100)");
$cid = (int)$pdo->lastInsertId();
$expectFail('cotisation unique (appartement+mois+année)', fn() => $pdo->exec("INSERT INTO contributions (apartment_id, period_month, period_year, amount) VALUES ($apt, 12, 2026, 100)"));
$expectFail('mois 13 refusé', fn() => $pdo->exec("INSERT INTO contributions (apartment_id, period_month, period_year, amount) VALUES ($apt, 13, 2026, 100)"));
$expectFail('montant négatif refusé', fn() => $pdo->exec("INSERT INTO contributions (apartment_id, period_month, period_year, amount) VALUES ($apt, 1, 2026, -5)"));

$pdo->exec("INSERT INTO payments (payment_reference, payment_date, amount, apartment_id, created_by) VALUES ('VERIF-P1', CURDATE(), 100, $apt, $usr)");
$pid = (int)$pdo->lastInsertId();
$expectFail('payment_reference unique', fn() => $pdo->exec("INSERT INTO payments (payment_reference, payment_date, amount, apartment_id, created_by) VALUES ('VERIF-P1', CURDATE(), 5, $apt, $usr)"));
$pdo->exec("INSERT INTO payment_allocations (payment_id, contribution_id, allocated_amount) VALUES ($pid, $cid, 100)");
$expectFail('affectation unique (paiement+cotisation)', fn() => $pdo->exec("INSERT INTO payment_allocations (payment_id, contribution_id, allocated_amount) VALUES ($pid, $cid, 1)"));
$expectFail('suppression paiement affecté refusée (RESTRICT)', fn() => $pdo->exec("DELETE FROM payments WHERE id = $pid"));
$expectFail('suppression appartement avec opérations refusée', fn() => $pdo->exec("DELETE FROM apartments WHERE id = $apt"));

$pdo->exec("INSERT INTO transactions (transaction_type, source_type, source_id, label, amount, transaction_date, created_by) VALUES ('income','payment',$pid,'t',100,CURDATE(),$usr)");
$expectFail('une seule transaction par opération source', fn() => $pdo->exec("INSERT INTO transactions (transaction_type, source_type, source_id, label, amount, transaction_date, created_by) VALUES ('income','payment',$pid,'dup',100,CURDATE(),$usr)"));

$cat = (int)$pdo->query("SELECT id FROM expense_categories LIMIT 1")->fetchColumn();
if ($cat) {
    $pdo->exec("INSERT INTO recurring_expenses (category_id,label,amount,start_date) VALUES ($cat,'r',50,'2026-01-01')");
    $rid = (int)$pdo->lastInsertId();
    $ins = "INSERT INTO expenses (category_id, recurring_expense_id, period, label, amount, expense_date, created_by) VALUES ($cat,$rid,'2026-12-01','r',50,'2026-12-01',$usr)";
    $pdo->exec($ins);
    $expectFail('dépense récurrente non générée 2 fois pour une période', fn() => $pdo->exec($ins));
} else {
    echo "[SKIP] test dépense récurrente (lancer d'abord bin/seed.php)" . PHP_EOL;
}

$pdo->rollBack();
echo PHP_EOL . ($fail ? "$fail vérification(s) en échec" : 'Toutes les vérifications sont OK') . PHP_EOL;
exit($fail ? 1 : 0);
