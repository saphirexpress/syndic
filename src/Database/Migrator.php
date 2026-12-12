<?php
declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

/**
 * Migrations SQL versionnées : database/migrations/NNN_nom.sql, exécutées une seule fois,
 * dans l'ordre alphabétique. L'état est conservé dans la table schema_migrations.
 */
final class Migrator
{
    public function __construct(private PDO $pdo, private string $dir) {}

    /** @return list<string> noms des migrations appliquées pendant cet appel */
    public function run(): array
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(190) NOT NULL PRIMARY KEY,
                checksum CHAR(64) NOT NULL,
                applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );

        $applied = $this->pdo->query('SELECT version, checksum FROM schema_migrations')
            ->fetchAll(PDO::FETCH_KEY_PAIR);

        $files = glob(rtrim($this->dir, '/\\') . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        $done = [];
        foreach ($files as $file) {
            $version  = basename($file, '.sql');
            $sql      = (string)file_get_contents($file);
            $checksum = hash('sha256', $sql);

            if (isset($applied[$version])) {
                if ($applied[$version] !== $checksum) {
                    throw new RuntimeException("La migration déjà appliquée '$version' a été modifiée. Créez une nouvelle migration.");
                }
                continue;
            }

            try {
                // Le DDL MySQL valide implicitement : une migration = une unité, écrire des fichiers atomiques.
                $this->pdo->exec($sql);
            } catch (\Throwable $e) {
                throw new RuntimeException("Échec de la migration '$version' : " . $e->getMessage(), 0, $e);
            }

            $stmt = $this->pdo->prepare('INSERT INTO schema_migrations (version, checksum) VALUES (?, ?)');
            $stmt->execute([$version, $checksum]);
            $done[] = $version;
        }

        return $done;
    }
}
