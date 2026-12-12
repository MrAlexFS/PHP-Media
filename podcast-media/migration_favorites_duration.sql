-- VARO SOUND: длительность треков в избранном.
ALTER TABLE favorites
    ADD COLUMN track_duration INT UNSIGNED NOT NULL DEFAULT 0 AFTER track_cover;

UPDATE favorites f
JOIN tracks t ON f.track_id = CONCAT('db_', t.id)
SET f.track_duration = t.duration_seconds
WHERE f.track_duration = 0;
