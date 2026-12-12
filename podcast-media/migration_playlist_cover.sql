-- VARO SOUND: обложка пользовательского плейлиста.
ALTER TABLE playlists
    ADD COLUMN cover_path VARCHAR(500) NULL AFTER description;
