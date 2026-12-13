-- Сообщения пользователям
CREATE TABLE IF NOT EXISTS notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    type VARCHAR(40) NOT NULL DEFAULT 'system',
    title VARCHAR(200) NOT NULL,
    message TEXT NULL,
    link VARCHAR(300) NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_notifications_user (user_id, is_read, created_at),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Студия исполнителя
CREATE TABLE IF NOT EXISTS artist_studios (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(150) NOT NULL,
    bio VARCHAR(500) NULL,
    avatar_path VARCHAR(190) NULL,
    banner_path VARCHAR(190) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_artist_studios_user (user_id),
    CONSTRAINT fk_studios_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Материалы на проверку
CREATE TABLE IF NOT EXISTS studio_submissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    studio_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    artist VARCHAR(200) NOT NULL DEFAULT '',
    album VARCHAR(200) NOT NULL DEFAULT '',
    kind ENUM('music', 'album', 'playlist') NOT NULL DEFAULT 'music',
    description TEXT NULL,
    lyrics MEDIUMTEXT NULL,
    cover_path VARCHAR(300) NULL,
    banner_path VARCHAR(300) NULL,
    audio_path VARCHAR(300) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    duration_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    review_note VARCHAR(500) NULL,
    reviewer_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_submissions_status (status, created_at),
    KEY idx_submissions_user (user_id, created_at),
    CONSTRAINT fk_submissions_studio FOREIGN KEY (studio_id) REFERENCES artist_studios(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_submissions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;





