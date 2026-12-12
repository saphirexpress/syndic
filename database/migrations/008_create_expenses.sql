CREATE TABLE expenses (
    id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_id          INT UNSIGNED NOT NULL,
    recurring_expense_id INT UNSIGNED NULL,
    period               DATE NULL COMMENT 'Premier jour de la période générée (dépenses récurrentes)',
    label                VARCHAR(190) NOT NULL,
    description          TEXT NULL,
    amount               DECIMAL(12,2) NOT NULL,
    expense_date         DATE NOT NULL,
    status               ENUM('pending','paid','cancelled') NOT NULL DEFAULT 'pending',
    receipt_path         VARCHAR(255) NULL,
    created_by           INT UNSIGNED NOT NULL,
    created_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_expenses_recurring_period (recurring_expense_id, period),
    KEY idx_expenses_date (expense_date),
    KEY idx_expenses_category_date (category_id, expense_date),
    KEY idx_expenses_status (status),
    CONSTRAINT fk_expenses_category FOREIGN KEY (category_id) REFERENCES expense_categories (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_expenses_recurring FOREIGN KEY (recurring_expense_id) REFERENCES recurring_expenses (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_expenses_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_expenses_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
