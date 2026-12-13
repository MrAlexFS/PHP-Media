-- VARO SOUND: типы материалов студии.
ALTER TABLE studio_submissions
    ADD COLUMN kind ENUM('music', 'album', 'playlist') NOT NULL DEFAULT 'music' AFTER album;
