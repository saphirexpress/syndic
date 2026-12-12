<?php
declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

/** Restaure une sauvegarde produite par DumpWriter, après contrôle d'intégrité (SHA-256) et de contenu. */
final class DumpRestorer
{
    public function __construct(private PDO $pdo) {}

    /** Tables existantes dans la base cible. @return list<string> */
    public function existingTables(): array
    {
        return $this->pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Contenu complet du fichier (gzip détecté automatiquement). */
    public static function read(string $file): string
    {
        $raw = @file_get_contents($file);
        if ($raw === false) throw new RuntimeException("Fichier illisible : $file");
        if (str_starts_with($raw, "\x1f\x8b")) {
            $raw = @gzdecode($raw);
            if ($raw === false) throw new RuntimeException('Archive gzip corrompue.');
        }
        return $raw;
    }

    /** Vérifie l'empreinte SHA-256 si un fichier .sha256 accompagne la sauvegarde. */
    public static function verifyChecksum(string $file): ?bool
    {
        $side = $file . '.sha256';
        if (!is_file($side)) return null;
        $expected = strtolower(substr(trim((string)file_get_contents($side)), 0, 64));
        return hash_equals($expected, hash_file('sha256', $file));
    }

    /**
     * @return array{statements:int,expected:array<string,int>} lignes attendues par table (en-tête du fichier)
     */
    public function restore(string $sql): array
    {
        $chunks = explode(DumpWriter::SEP, $sql);
        if (!str_starts_with($chunks[0], '-- Syndic App')) {
            throw new RuntimeException('Ce fichier n\'est pas une sauvegarde Syndic App.');
        }
        $expected = [];
        foreach (explode("\n", $chunks[0]) as $line) {
            if (preg_match('/^-- rows:(.+)=(\d+)$/', trim($line), $m)) $expected[$m[1]] = (int)$m[2];
        }
        // Une sauvegarde tronquée n'a pas son dernier bloc : on refuse avant de toucher à la base.
        if (trim(end($chunks)) !== 'SET FOREIGN_KEY_CHECKS = 1' && !in_array('SET FOREIGN_KEY_CHECKS = 1', array_map('trim', $chunks), true)) {
            throw new RuntimeException('Sauvegarde incomplète (fin de fichier absente).');
        }

        $n = 0;
        foreach (array_slice($chunks, 1) as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '') continue;
            $this->pdo->exec($stmt);
            $n++;
        }
        return ['statements' => $n, 'expected' => $expected];
    }
}
