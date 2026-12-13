-- VARO SOUND: полный текст песни для материалов студии.
ALTER TABLE studio_submissions
    ADD COLUMN lyrics MEDIUMTEXT NULL AFTER description;
