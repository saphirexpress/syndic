ALTER TABLE expenses
    ADD COLUMN purchased_by          VARCHAR(150) NULL AFTER description,
    ADD COLUMN paid_at               DATE NULL AFTER status,
    ADD COLUMN receipt_original_name VARCHAR(255) NULL AFTER receipt_path,
    ADD COLUMN receipt_mime          VARCHAR(100) NULL AFTER receipt_original_name,
    ADD COLUMN cancelled_at          DATETIME NULL,
    ADD COLUMN cancelled_by          INT UNSIGNED NULL,
    ADD COLUMN cancel_reason         VARCHAR(255) NULL,
    ADD CONSTRAINT fk_expenses_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    ADD CONSTRAINT chk_expenses_paid CHECK (status <> 'paid' OR paid_at IS NOT NULL),
    ADD CONSTRAINT chk_expenses_cancelled CHECK (status <> 'cancelled' OR cancelled_at IS NOT NULL);
