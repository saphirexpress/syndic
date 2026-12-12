CREATE TABLE payment_allocations (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_id       INT UNSIGNED NOT NULL,
    contribution_id  INT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(12,2) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_alloc_payment_contribution (payment_id, contribution_id),
    KEY idx_alloc_contribution (contribution_id),
    CONSTRAINT fk_alloc_payment FOREIGN KEY (payment_id) REFERENCES payments (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_alloc_contribution FOREIGN KEY (contribution_id) REFERENCES contributions (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_alloc_amount CHECK (allocated_amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
