<?php
declare(strict_types=1);

namespace App\Support;

use Psr\Http\Message\UploadedFileInterface;

/**
 * Stockage des justificatifs dans la table receipt_files (jamais sur disque ni dans public/).
 * Le nom d'origine n'est jamais utilisé : fichier renommé en 32 hex aléatoires + extension déduite du type MIME réel.
 */
final class ReceiptStorage
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    /** MIME détecté → extension de stockage */
    public const MIMES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
    private const CLIENT_EXT = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    public function __construct(private \PDO $pdo) {}

    /** @return array{error?:string,mime?:string} vide si aucun fichier envoyé */
    public function validate(?UploadedFileInterface $f): array
    {
        if ($f === null || $f->getError() === UPLOAD_ERR_NO_FILE) {
            return [];
        }
        if ($f->getError() === UPLOAD_ERR_INI_SIZE || $f->getError() === UPLOAD_ERR_FORM_SIZE) {
            return ['error' => 'Fichier trop volumineux (5 Mo maximum).'];
        }
        if ($f->getError() !== UPLOAD_ERR_OK) {
            return ['error' => 'Le téléversement du justificatif a échoué.'];
        }
        if (($f->getSize() ?? 0) > self::MAX_BYTES) {
            return ['error' => 'Fichier trop volumineux (5 Mo maximum).'];
        }
        if (($f->getSize() ?? 0) === 0) {
            return ['error' => 'Le fichier est vide.'];
        }

        $tmp = $f->getStream()->getMetadata('uri');
        $mime = is_string($tmp) && is_file($tmp) ? (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) : false;
        if (!is_string($mime) || !isset(self::MIMES[$mime])) {
            return ['error' => 'Type de fichier non autorisé (PDF, JPG ou PNG uniquement).'];
        }
        $ext = strtolower(pathinfo((string)$f->getClientFilename(), PATHINFO_EXTENSION));
        if (!isset(self::CLIENT_EXT[$ext]) || self::CLIENT_EXT[$ext] !== $mime) {
            return ['error' => 'L\'extension du fichier ne correspond pas à son contenu.'];
        }
        return ['mime' => $mime];
    }

    /** @return string nom de stockage (à enregistrer dans expenses.receipt_path) */
    public function store(UploadedFileInterface $f, string $mime): string
    {
        $stream = $f->getStream();
        $stream->rewind();
        $data = $stream->getContents();
        if ($data === '' || strlen($data) > self::MAX_BYTES) {
            throw new \RuntimeException('Justificatif invalide.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . self::MIMES[$mime];
        $this->pdo->prepare('INSERT INTO receipt_files (name, content) VALUES (:n, :c)')
            ->execute(['n' => $name, 'c' => $data]);
        return $name;
    }

    /** Contenu si le nom est un nom de stockage valide et existe, sinon null. */
    public function read(string $name): ?string
    {
        if (!preg_match('/^[a-f0-9]{32}\.(pdf|jpg|png)$/', $name)) {
            return null;
        }
        $s = $this->pdo->prepare('SELECT content FROM receipt_files WHERE name = :n');
        $s->execute(['n' => $name]);
        $c = $s->fetchColumn();
        return $c === false ? null : (string)$c;
    }

    public function delete(?string $name): void
    {
        if ($name && preg_match('/^[a-f0-9]{32}\.(pdf|jpg|png)$/', $name)) {
            $this->pdo->prepare('DELETE FROM receipt_files WHERE name = :n')->execute(['n' => $name]);
        }
    }
}
