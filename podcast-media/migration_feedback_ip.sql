-- IP-адрес обращения для антиспам-аудита.
ALTER TABLE feedback_messages
    ADD COLUMN ip_address VARCHAR(45) NULL AFTER status;

-- Индекс для сортировки новых обращений.
ALTER TABLE feedback_messages
    ADD KEY idx_feedback_created (created_at);