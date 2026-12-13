-- VARO SOUND: баннер альбома/плейлиста студии.
ALTER TABLE studio_submissions
    ADD COLUMN banner_path VARCHAR(300) NULL AFTER cover_path;
