CREATE TABLE contributions (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    apartment_id INT UNSIGNED NOT NULL,
    period_month TINYINT UNSIGNED NOT NULL,
    period_year  SMALLINT UNSIGNED NOT NULL,
    amount       DECIMAL(12,2) NOT NULL,
    status       ENUM('pending','partial','paid') NOT NULL DEFAULT 'pending',
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_contributions_period (apartment_id, period_year, period_month),
    KEY idx_contributions_period (period_year, period_month),
    KEY idx_contributions_status (status),
    CONSTRAINT fk_contributions_apartment FOREIGN KEY (apartment_id) REFERENCES apartments (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_contributions_month CHECK (period_month BETWEEN 1 AND 12),
    CONSTRAINT chk_contributions_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
