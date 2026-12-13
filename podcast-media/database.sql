-- ============================================================
-- 0. База данных
-- Пользователь MySQL и пароль задаются в app/config.local.php.
-- Не храните реальные пароли и токены в этом файле.
-- ============================================================
CREATE DATABASE IF NOT EXISTS podcast_media
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE podcast_media;
SET NAMES utf8mb4;

-- ============================================================
-- 1. Пользователи и роли (адаптировано под регистрацию с телефоном и верификацией)
-- ============================================================
CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(50) NOT NULL,
    login VARCHAR(50) NULL,
    email VARCHAR(254) NOT NULL,
    phone VARCHAR(20) NULL,
    password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(100) NULL,
    bio VARCHAR(500) NULL,
    avatar_path VARCHAR(190) NULL,
    banner_path VARCHAR(190) NULL,

    role ENUM('listener', 'editor', 'admin')
        NOT NULL DEFAULT 'listener',

    is_verified TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    session_version INT UNSIGNED NOT NULL DEFAULT 0,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email),
    UNIQUE KEY uq_users_phone (phone),
    KEY idx_users_role_active (role, is_active)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 2. Категории аудиоматериалов
-- ============================================================
CREATE TABLE IF NOT EXISTS categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    slug VARCHAR(120) NOT NULL,
    description TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_categories_name (name),
    UNIQUE KEY uq_categories_slug (slug)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 3. Подкасты
-- ============================================================
CREATE TABLE IF NOT EXISTS podcasts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    cover_path VARCHAR(500) NULL,
    category_id BIGINT UNSIGNED NULL,
    created_by BIGINT UNSIGNED NULL,
    status ENUM('draft', 'published', 'hidden') NOT NULL DEFAULT 'draft',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_podcasts_category_status (category_id, status),
    KEY idx_podcasts_status_created (status, created_at),

    CONSTRAINT fk_podcasts_category FOREIGN KEY (category_id) REFERENCES categories(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_podcasts_creator FOREIGN KEY (created_by) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 4. Аудиоматериалы и выпуски подкастов
-- ============================================================
CREATE TABLE IF NOT EXISTS tracks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    podcast_id BIGINT UNSIGNED NULL,
    episode_number INT UNSIGNED NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    file_path VARCHAR(500) NOT NULL,
    cover_path VARCHAR(500) NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL,
    duration_seconds INT UNSIGNED NULL,
    category_id BIGINT UNSIGNED NULL,
    uploader_id BIGINT UNSIGNED NULL,
    status ENUM('draft', 'published', 'hidden') NOT NULL DEFAULT 'draft',
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_tracks_podcast_episode (podcast_id, episode_number),
    KEY idx_tracks_category_status (category_id, status),
    KEY idx_tracks_status_uploaded (status, uploaded_at),
    KEY idx_tracks_title (title),

    CONSTRAINT fk_tracks_podcast FOREIGN KEY (podcast_id) REFERENCES podcasts(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_tracks_category FOREIGN KEY (category_id) REFERENCES categories(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_tracks_uploader FOREIGN KEY (uploader_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 5. Справочник тегов
-- ============================================================
CREATE TABLE IF NOT EXISTS tags (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tag_name VARCHAR(80) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_tags_name (tag_name)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 6. Связь аудиоматериалов с тегами
-- ============================================================
CREATE TABLE IF NOT EXISTS track_tags (
    track_id BIGINT UNSIGNED NOT NULL,
    tag_id BIGINT UNSIGNED NOT NULL,

    PRIMARY KEY (track_id, tag_id),
    KEY idx_track_tags_tag (tag_id, track_id),

    CONSTRAINT fk_track_tags_track FOREIGN KEY (track_id) REFERENCES tracks(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_track_tags_tag FOREIGN KEY (tag_id) REFERENCES tags(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 7. Пользовательские плейлисты
-- ============================================================
CREATE TABLE IF NOT EXISTS playlists (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(500) NULL,
    cover_path VARCHAR(500) NULL,
    is_public TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_playlists_user_name (user_id, name),
    KEY idx_playlists_user_created (user_id, created_at),

    CONSTRAINT fk_playlists_user FOREIGN KEY (user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 8. Состав плейлистов и порядок воспроизведения
-- ============================================================
CREATE TABLE IF NOT EXISTS playlist_tracks (
    playlist_id BIGINT UNSIGNED NOT NULL,
    track_id BIGINT UNSIGNED NOT NULL,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (playlist_id, track_id),
    KEY idx_playlist_tracks_order (playlist_id, sort_order),
    KEY idx_playlist_tracks_track (track_id),

    CONSTRAINT fk_playlist_tracks_playlist FOREIGN KEY (playlist_id) REFERENCES playlists(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_playlist_tracks_track FOREIGN KEY (track_id) REFERENCES tracks(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 9. Статистика прослушиваний
-- ============================================================
CREATE TABLE IF NOT EXISTS statistics (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    track_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    listened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    listened_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    completed TINYINT(1) NOT NULL DEFAULT 0,

    PRIMARY KEY (id),
    KEY idx_statistics_track_date (track_id, listened_at),
    KEY idx_statistics_user_date (user_id, listened_at),
    KEY idx_statistics_date (listened_at),

    CONSTRAINT fk_statistics_track FOREIGN KEY (track_id) REFERENCES tracks(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_statistics_user FOREIGN KEY (user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 10. Сохранение позиции воспроизведения
-- ============================================================
CREATE TABLE IF NOT EXISTS playback_progress (
    user_id BIGINT UNSIGNED NOT NULL,
    track_id BIGINT UNSIGNED NOT NULL,
    position_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (user_id, track_id),
    KEY idx_playback_progress_updated (updated_at),

    CONSTRAINT fk_playback_progress_user FOREIGN KEY (user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_playback_progress_track FOREIGN KEY (track_id) REFERENCES tracks(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 11. Отзывы и оценки
-- ============================================================
CREATE TABLE IF NOT EXISTS reviews (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
track_id BIGINT UNSIGNED NOT NULL,
rating TINYINT UNSIGNED NOT NULL,
review_text TEXT NULL,
status ENUM('pending', 'published', 'rejected') NOT NULL DEFAULT 'pending',
created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (id),
UNIQUE KEY uq_reviews_user_track (user_id, track_id),
KEY idx_reviews_track_status (track_id, status, created_at),
CONSTRAINT chk_reviews_rating CHECK (rating BETWEEN 1 AND 5),
CONSTRAINT fk_reviews_user FOREIGN KEY (user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE,
CONSTRAINT fk_reviews_track FOREIGN KEY (track_id) REFERENCES tracks(id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;
-- ============================================================
-- 12. Сообщения формы обратной связи
-- ============================================================
CREATE TABLE IF NOT EXISTS feedback_messages (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
user_id BIGINT UNSIGNED NULL,
name VARCHAR(100) NOT NULL,
email VARCHAR(254) NOT NULL,
subject VARCHAR(200) NULL,
message TEXT NOT NULL,
status ENUM('new', 'in_progress', 'closed') NOT NULL DEFAULT 'new',
ip_address VARCHAR(45) NULL,
created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
PRIMARY KEY (id),
KEY idx_feedback_status_date (status, created_at),
KEY idx_feedback_email_date (email, created_at),
KEY idx_feedback_created (created_at),
CONSTRAINT fk_feedback_user FOREIGN KEY (user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;
-- ============================================================
-- 13. Коды верификации (email / телефон / восстановление пароля)
-- ============================================================
CREATE TABLE IF NOT EXISTS verification_codes (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
user_id BIGINT UNSIGNED NULL,
target VARCHAR(254) NOT NULL,
code VARCHAR(10) NOT NULL,
type ENUM('email_reg', 'phone_reg', 'reset_pass') NOT NULL,
expires_at DATETIME NOT NULL,
used TINYINT(1) NOT NULL DEFAULT 0,
created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
PRIMARY KEY (id),
KEY idx_verification_target_type (target, type),
KEY idx_verification_expires (expires_at),
KEY idx_verification_user (user_id),
CONSTRAINT fk_verification_user FOREIGN KEY (user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;
-- ============================================================
-- 14. Избранное (Коллекция) — привязка к аккаунту
-- ============================================================
CREATE TABLE IF NOT EXISTS favorites (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
user_id BIGINT UNSIGNED NOT NULL,
track_id VARCHAR(100) NOT NULL,
track_title VARCHAR(200) NOT NULL,
track_artist VARCHAR(200) NOT NULL,
track_audio VARCHAR(500) NOT NULL,
track_cover VARCHAR(500) NULL,
track_duration INT UNSIGNED NOT NULL DEFAULT 0,
created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
PRIMARY KEY (id),
UNIQUE KEY uq_favorites_user_track (user_id, track_id),
KEY idx_favorites_user (user_id, created_at),
CONSTRAINT fk_favorites_user FOREIGN KEY (user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;
-- ============================================================
-- 15. Логи скачивания
-- ============================================================
CREATE TABLE IF NOT EXISTS download_logs (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
user_id BIGINT UNSIGNED NULL,
track_title VARCHAR(200) NOT NULL,
track_artist VARCHAR(200) NOT NULL,
track_audio VARCHAR(500) NOT NULL,
downloaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
PRIMARY KEY (id),
KEY idx_downloads_user (user_id, downloaded_at)
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;
-- ============================================================
-- 16. «Моя волна»: обратная связь пользователя по трекам
-- 1 — нравится, -1 — не нравится.
-- ============================================================
CREATE TABLE IF NOT EXISTS wave_feedback (
user_id BIGINT UNSIGNED NOT NULL,
track_id BIGINT UNSIGNED NOT NULL,
value TINYINT NOT NULL DEFAULT 1,
created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (user_id, track_id),
KEY idx_wave_feedback_track (track_id),
KEY idx_wave_feedback_value (value),
CONSTRAINT fk_wave_feedback_user FOREIGN KEY (user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE,
CONSTRAINT fk_wave_feedback_track FOREIGN KEY (track_id) REFERENCES tracks(id) ON UPDATE CASCADE ON DELETE CASCADE,
CONSTRAINT chk_wave_feedback_value CHECK (value IN (-1, 1))
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 17. Настройки приложения (OAuth-токен Яндекс.Музыки и др.)
-- ============================================================
CREATE TABLE IF NOT EXISTS app_settings (
setting_key VARCHAR(64) NOT NULL,
setting_value TEXT NULL,
updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (setting_key)
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 18. Внешние треки в плейлистах (Яндекс.Музыка)
-- ============================================================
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
CONSTRAINT fk_playlist_external_playlist FOREIGN KEY (playlist_id) REFERENCES playlists(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;
-- ============================================================
-- 19. История прослушивания
-- ============================================================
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
KEY idx_history_track (user_id, track_key),
CONSTRAINT fk_history_user FOREIGN KEY (user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;
-- ============================================================
-- 30. ����������� � ������ �����������
-- ============================================================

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



-- ============================================================
-- 31. Треки в альбомах и плейлистах студии
-- ============================================================

-- VARO SOUND: треки в альбомах и плейлистах студии.
CREATE TABLE IF NOT EXISTS studio_collection_tracks (
    collection_id BIGINT UNSIGNED NOT NULL,
    submission_id BIGINT UNSIGNED NOT NULL,
    sort_order INT UNSIGNED NOT NULL DEFAULT 1,
    added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (collection_id, submission_id),
    KEY idx_collection_tracks_order (collection_id, sort_order),
    CONSTRAINT fk_collection_tracks_collection FOREIGN KEY (collection_id) REFERENCES studio_submissions(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_collection_tracks_submission FOREIGN KEY (submission_id) REFERENCES studio_submissions(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



