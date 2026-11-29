-- ============================================================
-- «Моя волна»: обратная связь пользователя по трекам
-- 1 — нравится, -1 — не нравится.
-- ============================================================

USE podcast_media;

CREATE TABLE IF NOT EXISTS wave_feedback (
    user_id BIGINT UNSIGNED NOT NULL,
    track_id BIGINT UNSIGNED NOT NULL,
    value TINYINT NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (user_id, track_id),
    KEY idx_wave_feedback_track (track_id),
    KEY idx_wave_feedback_value (value),

    CONSTRAINT fk_wave_feedback_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,

    CONSTRAINT fk_wave_feedback_track
        FOREIGN KEY (track_id)
        REFERENCES tracks(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,

    CONSTRAINT chk_wave_feedback_value CHECK (value IN (-1, 1))
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

SELECT 'Таблица wave_feedback готова.' AS status;
