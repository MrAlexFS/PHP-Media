-- VARO SOUND: описание материала студии.
ALTER TABLE studio_submissions
    ADD COLUMN description TEXT NULL AFTER album;
