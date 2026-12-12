-- VARO SOUND: история прослушивания
CREATE TABLE IF NOT EXISTS listening_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    track_key VARCHAR(191) NOT NULL,
    source VARCHAR(32) NOT NULL DEFAULT 'local',
    title VARCHAR(255) NOT NULL,
    artist VARCHAR(255) NOT NULL DEFAULT '',
    album VARCHAR(255) NOT NULL DEFAULT '',
    cover_url VARCHAR(1000) NOT NULL DEFAULT '',
    duration INT UNSIGNED NOT NULL DEFAULT 0,
    audio_url VARCHAR(2000) NOT NULL DEFAULT '',
    played_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_history_user_time (user_id, played_at),
    UNIQUE KEY uq_history_user_track (user_id, track_key),
    KEY idx_history_track (user_id, track_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
