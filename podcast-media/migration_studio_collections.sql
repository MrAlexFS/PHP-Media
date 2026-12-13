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
