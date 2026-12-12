-- VARO SOUND: дедупликация истории прослушивания.
-- Выполнить один раз на существующей базе перед включением UPSERT.
DELETE h1 FROM listening_history h1
JOIN listening_history h2
  ON h1.user_id = h2.user_id
 AND h1.track_key = h2.track_key
 AND h1.id < h2.id;

ALTER TABLE listening_history
    ADD UNIQUE KEY uq_history_user_track (user_id, track_key);
