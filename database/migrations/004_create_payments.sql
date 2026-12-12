CREATE TABLE payments (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_reference VARCHAR(40)  NOT NULL,
    payment_date      DATE         NOT NULL,
    amount            DECIMAL(12,2) NOT NULL,
    payment_method    ENUM('cash','bank_transfer','other') NOT NULL DEFAULT 'cash',
    apartment_id      INT UNSIGNED NOT NULL,
    notes             TEXT         NULL,
    status            ENUM('valid','cancelled') NOT NULL DEFAULT 'valid',
    cancelled_at      DATETIME     NULL,
    cancelled_by      INT UNSIGNED NULL,
    cancel_reason     VARCHAR(255) NULL,
    created_by        INT UNSIGNED NOT NULL,
    created_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payments_reference (payment_reference),
    KEY idx_payments_apartment_date (apartment_id, payment_date),
    KEY idx_payments_date (payment_date),
    KEY idx_payments_status (status),
    CONSTRAINT fk_payments_apartment FOREIGN KEY (apartment_id) REFERENCES apartments (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_payments_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_payments_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_payments_amount CHECK (amount > 0),
    CONSTRAINT chk_payments_cancel CHECK (status = 'valid' OR cancelled_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
