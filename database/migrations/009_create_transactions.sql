CREATE TABLE transactions (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    transaction_type ENUM('income','expense') NOT NULL,
    source_type      ENUM('payment','expense','opening_balance','reversal') NOT NULL,
    source_id        INT UNSIGNED NULL COMMENT 'payment.id, expense.id ou transactions.id (reversal)',
    label            VARCHAR(255) NOT NULL,
    amount           DECIMAL(12,2) NOT NULL,
    transaction_date DATE NOT NULL,
    created_by       INT UNSIGNED NOT NULL,
    created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_transactions_source (source_type, source_id, transaction_type),
    KEY idx_transactions_date (transaction_date),
    KEY idx_transactions_type_date (transaction_type, transaction_date),
    CONSTRAINT fk_transactions_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_transactions_amount CHECK (amount > 0),
    CONSTRAINT chk_transactions_source CHECK (source_type = 'opening_balance' OR source_id IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
