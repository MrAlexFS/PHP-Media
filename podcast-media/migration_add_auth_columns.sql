-- ============================================================
-- МИГРАЦИЯ: Добавляем новые колонки для системы аккаунтов
-- Запустить ОДИН РАЗ в phpMyAdmin → SQL
-- ============================================================

USE podcast_media;

-- 1. Добавляем колонку username (никнейм), если нет
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS username VARCHAR(50) NULL AFTER login,
    ADD COLUMN IF NOT EXISTS phone VARCHAR(20) NULL AFTER email,
    ADD COLUMN IF NOT EXISTS is_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER password_hash;

-- 2. Копируем login в username для существующих пользователей
UPDATE users SET username = login WHERE username IS NULL;

-- 3. Копируем is_active в is_verified для существующих пользователей
UPDATE users SET is_verified = is_active WHERE is_verified = 0;

-- 4. Делаем username уникальным
ALTER TABLE users
    ADD UNIQUE KEY uq_users_username (username);

-- 5. Разрешаем NULL в login (теперь уникальный — username)
-- ALTER TABLE users MODIFY login VARCHAR(50) NULL;

SELECT 'Миграция завершена. Колонки username, phone, is_verified добавлены.' AS status;
