-- Justificatifs stockés en base (hébergeurs sans disque persistant). Le nom (32 hex + extension) reste la clé
-- référencée par expenses.receipt_path.
CREATE TABLE receipt_files (
    name       VARCHAR(64)  NOT NULL PRIMARY KEY,
    content    LONGBLOB     NOT NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
