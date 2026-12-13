<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Database\DumpWriter;
use App\Repositories\AuditLogRepository;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Téléchargement d'une sauvegarde complète (base + justificatifs) par l'administrateur.
 * Utile sur un hébergement sans accès shell ni cron. POST + CSRF uniquement ; chaque téléchargement est journalisé.
 */
final class BackupController
{
    public function __construct(private PDO $pdo, private string $database, private AuditLogRepository $audit) {}

    public function download(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $tmp  = tempnam(sys_get_temp_dir(), 'syndic-bk-');
        try {
            $gz = function_exists('gzopen');
            $h  = $gz ? gzopen($tmp, 'wb6') : fopen($tmp, 'wb');
            if (!$h) throw new \RuntimeException('Sauvegarde impossible.');
            $write  = $gz ? 'gzwrite' : 'fwrite';
            $counts = (new DumpWriter($this->pdo, $this->database))->write(function (string $c) use ($h, $write) { $write($h, $c); });
            $gz ? gzclose($h) : fclose($h);
            $data = (string)file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
        $this->audit->log((int)$user['id'], 'backup_downloaded', 'backup', null, ['rows' => array_sum($counts), 'bytes' => strlen($data)]);

        $name = 'syndic-' . date('Ymd-His') . '.sql' . ($gz ? '.gz' : '');
        $response->getBody()->write($data);
        return $response
            ->withHeader('Content-Type', $gz ? 'application/gzip' : 'application/sql')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
