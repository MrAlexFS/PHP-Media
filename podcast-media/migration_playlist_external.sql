-- ============================================================
-- Внешние треки в плейлистах (Яндекс.Музыка).
-- Локальные треки остаются в playlist_tracks, внешние — здесь,
-- чтобы не ломать существующие внешние ключи и PK.
-- ============================================================

USE podcast_media;

CREATE TABLE IF NOT EXISTS playlist_external_tracks (
    playlist_id BIGINT UNSIGNED NOT NULL,
    source VARCHAR(20) NOT NULL DEFAULT 'yandex',
    external_id VARCHAR(64) NOT NULL,

    title VARCHAR(200) NOT NULL,
    artist VARCHAR(200) NOT NULL,
    album VARCHAR(200) NULL,
    duration_seconds INT UNSIGNED NULL,
    cover VARCHAR(500) NULL,

    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (playlist_id, source, external_id),
    KEY idx_playlist_external_order (playlist_id, sort_order),

    CONSTRAINT fk_playlist_external_playlist
        FOREIGN KEY (playlist_id)
        REFERENCES playlists(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

SELECT 'Таблица playlist_external_tracks готова.' AS status;
