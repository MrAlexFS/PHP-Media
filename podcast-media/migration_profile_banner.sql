-- VARO SOUND: редактируемый профиль (био и баннер).
ALTER TABLE users
    ADD COLUMN bio VARCHAR(500) NULL AFTER display_name,
    ADD COLUMN banner_path VARCHAR(190) NULL AFTER avatar_path;
