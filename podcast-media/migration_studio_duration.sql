-- VARO SOUND: длительность материалов студии.
ALTER TABLE studio_submissions
    ADD COLUMN duration_seconds INT UNSIGNED NOT NULL DEFAULT 0 AFTER file_size_bytes;
