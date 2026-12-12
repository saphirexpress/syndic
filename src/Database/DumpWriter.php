<?php
declare(strict_types=1);

namespace App\Database;

use PDO;

/**
 * Sauvegarde logique de la base en PHP pur (aucun mysqldump requis : hébergement mutualisé).
 *
 * - Instantané cohérent (REPEATABLE READ + CONSISTENT SNAPSHOT) : toutes les tables sont lues au même instant,
 *   sans bloquer les écritures de l'application.
 * - Format : une instruction SQL par bloc, blocs séparés par la ligne « -- @@ » (les retours à la ligne des données
 *   sont échappés par PDO::quote, un bloc ne peut donc pas être coupé par erreur).
 * - L'en-tête consigne le nombre de lignes de chaque table pour contrôler la restauration.
 */
final class DumpWriter
{
    public const SEP = "\n-- @@\n";
    private const BATCH = 200;

    public function __construct(private PDO $pdo, private string $database) {}

    /**
     * @param callable(string):void $sink reçoit les morceaux du fichier
     * @return array<string,int> lignes par table
     */
    public function write(callable $sink): array
    {
        $pdo = $this->pdo;
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);   // lecture en flux : mémoire constante
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
            sort($tables, SORT_STRING);

            $counts = [];
            foreach ($tables as $t) {
                $counts[$t] = (int)$pdo->query('SELECT COUNT(*) FROM ' . $this->id($t))->fetchColumn();
            }

            $head = ["-- Syndic App — sauvegarde logique", '-- base: ' . $this->database, '-- date: ' . date('c'), '-- tables: ' . count($tables)];
            foreach ($counts as $t => $n) $head[] = "-- rows:$t=$n";
            $sink(implode("\n", $head) . self::SEP);
            $sink("SET NAMES utf8mb4" . self::SEP . "SET FOREIGN_KEY_CHECKS = 0" . self::SEP . "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" . self::SEP);

            foreach ($tables as $t) {
                $create = $pdo->query('SHOW CREATE TABLE ' . $this->id($t))->fetch(PDO::FETCH_NUM)[1];
                $sink('DROP TABLE IF EXISTS ' . $this->id($t) . self::SEP . $create . self::SEP);

                $cols = null; $buf = [];
                $stmt = $pdo->query('SELECT * FROM ' . $this->id($t));
                while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                    $cols ??= implode(', ', array_map(fn($i) => $this->id($stmt->getColumnMeta($i)['name']), array_keys($row)));
                    $buf[] = '(' . implode(', ', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $row)) . ')';
                    if (count($buf) >= self::BATCH) {
                        $sink('INSERT INTO ' . $this->id($t) . " ($cols) VALUES\n" . implode(",\n", $buf) . self::SEP);
                        $buf = [];
                    }
                }
                $stmt->closeCursor();
                if ($buf) $sink('INSERT INTO ' . $this->id($t) . " ($cols) VALUES\n" . implode(",\n", $buf) . self::SEP);
            }
            $sink('SET FOREIGN_KEY_CHECKS = 1' . self::SEP);
            return $counts;
        } finally {
            $pdo->exec('ROLLBACK');
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    }

    private function id(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
