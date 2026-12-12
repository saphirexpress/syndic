CREATE TABLE recurring_expenses (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_id INT UNSIGNED NOT NULL,
    label       VARCHAR(190) NOT NULL,
    amount      DECIMAL(12,2) NOT NULL,
    frequency   ENUM('monthly','quarterly','yearly') NOT NULL DEFAULT 'monthly',
    start_date  DATE NOT NULL,
    end_date    DATE NULL,
    is_active   TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    KEY idx_recurring_category (category_id),
    KEY idx_recurring_active (is_active, start_date),
    CONSTRAINT fk_recurring_category FOREIGN KEY (category_id) REFERENCES expense_categories (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_recurring_amount CHECK (amount > 0),
    CONSTRAINT chk_recurring_dates CHECK (end_date IS NULL OR end_date >= start_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
