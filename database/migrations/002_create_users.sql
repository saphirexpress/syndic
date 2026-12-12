CREATE TABLE users (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    apartment_id INT UNSIGNED NULL,
    first_name   VARCHAR(100) NOT NULL,
    last_name    VARCHAR(100) NOT NULL,
    email        VARCHAR(190) NOT NULL,
    phone        VARCHAR(30)  NULL,
    password     VARCHAR(255) NOT NULL,
    role         ENUM('admin','resident') NOT NULL DEFAULT 'resident',
    is_active    TINYINT(1)   NOT NULL DEFAULT 1,
    created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_apartment (apartment_id),
    KEY idx_users_role_active (role, is_active),
    CONSTRAINT fk_users_apartment FOREIGN KEY (apartment_id) REFERENCES apartments (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_users_resident_apartment CHECK (role = 'admin' OR apartment_id IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
