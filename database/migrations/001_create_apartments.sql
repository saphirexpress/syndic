CREATE TABLE apartments (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    apartment_number VARCHAR(20)  NOT NULL,
    owner_name       VARCHAR(150) NOT NULL,
    resident_name    VARCHAR(150) NULL,
    phone            VARCHAR(30)  NULL,
    email            VARCHAR(190) NULL,
    is_active        TINYINT(1)   NOT NULL DEFAULT 1,
    created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_apartments_number (apartment_number),
    KEY idx_apartments_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
