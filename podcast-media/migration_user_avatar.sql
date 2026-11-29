-- Путь к загруженному аватару пользователя.
ALTER TABLE users
    ADD COLUMN avatar_path VARCHAR(190) NULL
    AFTER display_name;
