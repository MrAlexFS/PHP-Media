-- Версия сессии пользователя: позволяет разлогинить все устройства.
ALTER TABLE users
    ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 0
    AFTER is_active;
