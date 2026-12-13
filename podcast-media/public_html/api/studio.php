<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Services/StudioMediaService.php';

$user = requireAuth($pdo);
$userId = (int) $user['id'];
$media = new StudioMediaService();
$method = requireMethod('GET', 'POST');

if ($method === 'GET') {
    $stmt = $pdo->prepare('SELECT * FROM artist_studios WHERE user_id = :user_id LIMIT 1');
    $stmt->execute(['user_id' => $userId]);
    $studio = $stmt->fetch();

    $submissions = [];

    if ($studio !== false) {
        $stmt = $pdo->prepare(
            'SELECT id, title, artist, album, kind, description, lyrics, status, review_note,
                    created_at, reviewed_at, cover_path, banner_path, audio_path, duration_seconds
             FROM studio_submissions
             WHERE studio_id = :studio_id
             ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute(['studio_id' => (int) $studio['id']]);
        $submissions = $stmt->fetchAll() ?: [];
    }

    $studioData = null;

    if ($studio !== false) {
        $studioData = [
            'id' => (int) $studio['id'],
            'name' => (string) $studio['name'],
            'bio' => (string) ($studio['bio'] ?? ''),
            'avatar_url' => $studio['avatar_path']
                ? 'studio_media.php?type=avatar&id=' . (int) $studio['id'] : '',
            'banner_url' => $studio['banner_path']
                ? 'studio_media.php?type=banner&id=' . (int) $studio['id'] : '',
        ];
    }

    foreach ($submissions as &$submission) {
        $submission['cover_url'] = $submission['cover_path']
            ? 'studio_media.php?type=cover&id=' . (int) $submission['id'] : '';
        $submission['banner_url'] = $submission['banner_path']
            ? 'studio_media.php?type=banner&id=' . (int) $submission['id'] . '&collection=1' : '';
        $submission['audio_url'] = 'studio_audio.php?id=' . (int) $submission['id'];
        $submission['duration'] = (int) ($submission['duration_seconds'] ?? 0);
        $submission['audio_available'] = !empty($submission['audio_path'])
            && (
                is_file(
                    STORAGE_ROOT . DIRECTORY_SEPARATOR . 'studio-audio'
                    . DIRECTORY_SEPARATOR . basename((string) $submission['audio_path'])
                )
                || is_file(
                    STORAGE_ROOT . DIRECTORY_SEPARATOR . 'studio-audio-backup'
                    . DIRECTORY_SEPARATOR . basename((string) $submission['audio_path'])
                )
            );
    }
    unset($submission);

    $collectionId = intParam($_GET, 'collection', 1);
    $collection = null;
    $collectionTracks = [];
    $availableTracks = [];

    if ($collectionId !== null && $studio !== false) {
        $stmt = $pdo->prepare(
            'SELECT id, title, artist, album, kind, description, status, cover_path, banner_path
             FROM studio_submissions
             WHERE id = :id AND studio_id = :studio_id
               AND kind IN ("album", "playlist") LIMIT 1'
        );
        $stmt->execute(['id' => $collectionId, 'studio_id' => (int) $studio['id']]);
        $collectionRow = $stmt->fetch();

        if ($collectionRow !== false) {
            $collection = [
                'id' => (int) $collectionRow['id'],
                'title' => (string) $collectionRow['title'],
                'kind' => (string) $collectionRow['kind'],
                'description' => (string) ($collectionRow['description'] ?? ''),
                'status' => (string) $collectionRow['status'],
                'cover_url' => $collectionRow['cover_path']
                    ? 'studio_media.php?type=cover&id=' . (int) $collectionRow['id'] : '',
                'banner_url' => $collectionRow['banner_path']
                    ? 'studio_media.php?type=banner&id=' . (int) $collectionRow['id'] . '&collection=1' : '',
            ];

            $stmt = $pdo->prepare(
                'SELECT s.id, s.title, s.artist, s.album, s.description, s.cover_path, s.duration_seconds
                 FROM studio_collection_tracks ct
                 JOIN studio_submissions s ON s.id = ct.submission_id
                 WHERE ct.collection_id = :collection_id
                 ORDER BY ct.sort_order ASC, ct.added_at ASC'
            );
            $stmt->execute(['collection_id' => $collectionId]);

            foreach ($stmt->fetchAll() ?: [] as $trackRow) {
                $collectionTracks[] = [
                    'id' => (int) $trackRow['id'],
                    'title' => (string) $trackRow['title'],
                    'artist' => (string) $trackRow['artist'],
                    'album' => (string) ($trackRow['album'] ?? ''),
                    'description' => (string) ($trackRow['description'] ?? ''),
                    'cover_url' => $trackRow['cover_path']
                        ? 'studio_media.php?type=cover&id=' . (int) $trackRow['id'] : '',
                    'audio_url' => 'studio_audio.php?id=' . (int) $trackRow['id'],
                    'duration' => (int) ($trackRow['duration_seconds'] ?? 0),
                ];
            }

            $stmt = $pdo->prepare(
                'SELECT s.id, s.title, s.artist, s.album, s.cover_path
                 FROM studio_submissions s
                 WHERE s.studio_id = :studio_id AND s.kind = "music" AND s.status = "approved"
                   AND s.id NOT IN (
                       SELECT submission_id FROM studio_collection_tracks WHERE collection_id = :collection_id
                   )
                 ORDER BY s.created_at DESC LIMIT 100'
            );
            $stmt->execute([
                'studio_id' => (int) $studio['id'],
                'collection_id' => $collectionId,
            ]);

            foreach ($stmt->fetchAll() ?: [] as $trackRow) {
                $availableTracks[] = [
                    'id' => (int) $trackRow['id'],
                    'title' => (string) $trackRow['title'],
                    'artist' => (string) $trackRow['artist'],
                    'album' => (string) ($trackRow['album'] ?? ''),
                    'cover_url' => $trackRow['cover_path']
                        ? 'studio_media.php?type=cover&id=' . (int) $trackRow['id'] : '',
                ];
            }
        }
    }

    jsonOut([
        'status' => 'ok',
        'studio' => $studioData,
        'submissions' => $submissions,
        'collection' => $collection,
        'collection_tracks' => $collectionTracks,
        'available_tracks' => $availableTracks,
    ]);
}

requireCsrf();
$data = requestData();
$action = (string) ($data['action'] ?? $_POST['action'] ?? '');

if ($action === 'create' || $action === 'update') {
    $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, 150);
    $bio = mb_substr(trim((string) ($data['bio'] ?? '')), 0, 500);

    if ($name === '') {
        jsonFail(422, 'Название студии обязательно.');
    }

    $stmt = $pdo->prepare('SELECT * FROM artist_studios WHERE user_id = :user_id LIMIT 1');
    $stmt->execute(['user_id' => $userId]);
    $existing = $stmt->fetch();
    $avatarName = $existing !== false ? ($existing['avatar_path'] ?? null) : null;
    $bannerName = $existing !== false ? ($existing['banner_path'] ?? null) : null;

    if (!empty($data['avatar_data'])) {
        $new = $media->saveImageData((string) $data['avatar_data'], $userId, 'avatar');
        if ($new === null) jsonFail(422, 'Не удалось сохранить аватар студии.');
        if ($existing !== false) $media->delete($avatarName, 'avatar');
        $avatarName = $new;
    }

    if (!empty($data['banner_data'])) {
        $new = $media->saveImageData((string) $data['banner_data'], $userId, 'banner');
        if ($new === null) jsonFail(422, 'Не удалось сохранить баннер студии.');
        if ($existing !== false) $media->delete($bannerName, 'banner');
        $bannerName = $new;
    }

    if ($existing === false) {
        $stmt = $pdo->prepare(
            'INSERT INTO artist_studios (user_id, name, bio, avatar_path, banner_path)
             VALUES (:user_id, :name, :bio, :avatar, :banner)'
        );
        $stmt->execute([
            'user_id' => $userId, 'name' => $name, 'bio' => $bio !== '' ? $bio : null,
            'avatar' => $avatarName, 'banner' => $bannerName,
        ]);
        $studioId = (int) $pdo->lastInsertId();
    } else {
        $stmt = $pdo->prepare(
            'UPDATE artist_studios SET name = :name, bio = :bio,
                avatar_path = :avatar, banner_path = :banner
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute([
            'name' => $name, 'bio' => $bio !== '' ? $bio : null,
            'avatar' => $avatarName, 'banner' => $bannerName,
            'id' => (int) $existing['id'], 'user_id' => $userId,
        ]);
        $studioId = (int) $existing['id'];
    }

    jsonOut([
        'status' => 'ok',
        'studio' => [
            'id' => $studioId,
            'name' => $name,
            'bio' => $bio,
            'avatar_url' => $avatarName ? 'studio_media.php?type=avatar&id=' . $studioId : '',
            'banner_url' => $bannerName ? 'studio_media.php?type=banner&id=' . $studioId : '',
        ],
    ], $existing === false ? 201 : 200);
}

if ($action === 'submit') {
    $stmt = $pdo->prepare('SELECT id, name FROM artist_studios WHERE user_id = :user_id LIMIT 1');
    $stmt->execute(['user_id' => $userId]);
    $studio = $stmt->fetch();

    if ($studio === false) {
        jsonFail(422, 'Сначала создайте студию исполнителя.');
    }

    $title = mb_substr(trim((string) ($_POST['title'] ?? $data['title'] ?? '')), 0, 200);
    $artist = mb_substr(trim((string) ($_POST['artist'] ?? $data['artist'] ?? $studio['name'])), 0, 200);
    $album = mb_substr(trim((string) ($_POST['album'] ?? $data['album'] ?? '')), 0, 200);
    $description = mb_substr(trim((string) ($_POST['description'] ?? $data['description'] ?? '')), 0, 5000);
    $lyrics = mb_substr(trim((string) ($_POST['lyrics'] ?? $data['lyrics'] ?? '')), 0, 50000);
    $kind = (string) ($_POST['kind'] ?? $data['kind'] ?? 'music');
    $duration = max(0, (int) ($_POST['duration'] ?? $data['duration'] ?? 0));

    if ($duration > 36000) {
        $duration = (int) round($duration / 1000);
    }

    if (!in_array($kind, ['music', 'album', 'playlist'], true)) {
        $kind = 'music';
    }

    $isCollection = $kind !== 'music';

    if ($artist === '') {
        $artist = (string) $studio['name'];
    }

    if ($title === '' || ($isCollection === false && $artist === '')
        || ($isCollection === false && $lyrics === '')) {
        jsonFail(422, $isCollection
            ? 'Укажите название.'
            : 'Укажите название, исполнителя и полный текст песни.');
    }

    $hasAudio = isset($_FILES['audio'])
        && is_array($_FILES['audio'])
        && (int) ($_FILES['audio']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    if ($isCollection === false && !$hasAudio) {
        jsonFail(422, 'Загрузите аудиофайл.');
    }

    $audioName = '';
    $mime = '';
    $size = 0;

    if ($hasAudio) {
        [$audioName, $mime, $size, $error] = $media->saveAudio($_FILES['audio'], $userId);

        if ($audioName === null) {
            jsonFail(422, $error ?: 'Не удалось сохранить аудио.');
        }

        if ($duration <= 0) {
            $duration = $media->durationSeconds($audioName);
        }
    }

    $coverName = null;
    $bannerName = null;

    if (!empty($data['cover_data'])) {
        $coverName = $media->saveImageData((string) $data['cover_data'], $userId, 'cover');
    }

    if (!empty($data['banner_data'])) {
        $bannerName = $media->saveImageData((string) $data['banner_data'], $userId, 'banner');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO studio_submissions
         (studio_id, user_id, title, artist, album, kind, description, lyrics, cover_path, banner_path, audio_path, mime_type, file_size_bytes, duration_seconds)
         VALUES (:studio_id, :user_id, :title, :artist, :album, :kind, :description, :lyrics, :cover, :banner, :audio, :mime, :size, :duration)'
    );
    $stmt->execute([
        'studio_id' => (int) $studio['id'], 'user_id' => $userId,
        'title' => $title, 'artist' => $artist, 'album' => $album,
        'kind' => $kind,
        'description' => $description !== '' ? $description : null,
        'lyrics' => $isCollection ? null : ($lyrics !== '' ? $lyrics : null),
        'cover' => $coverName, 'banner' => $bannerName,
        'audio' => $audioName, 'mime' => $mime, 'size' => $size,
        'duration' => $isCollection ? 0 : $duration,
    ]);

    $submissionId = (int) $pdo->lastInsertId();

    $reviewers = $pdo->query(
        "SELECT id FROM users WHERE role = 'editor' AND is_active = 1"
    )->fetchAll();

    $note = $pdo->prepare(
        'INSERT INTO notifications (user_id, type, title, message, link)
         VALUES (:user_id, :type, :title, :message, :link)'
    );

    foreach ($reviewers as $reviewer) {
        $note->execute([
            'user_id' => (int) $reviewer['id'],
            'type' => 'studio_submission',
            'title' => 'Новый материал на проверке',
            'message' => $artist . ' — ' . $title,
            'link' => '/admin/studio-reviews.php',
        ]);
    }

    jsonOut([
        'status' => 'ok',
        'message' => 'Ваш материал на проверке. Это занимает не более 30 минут.',
        'submission_id' => $submissionId,
    ], 201);
}

if ($action === 'update_collection') {
    $collectionId = intParam($data, 'collection_id', 1);
    $stmt = $pdo->prepare(
        'SELECT * FROM studio_submissions
         WHERE id = :id AND user_id = :user_id
           AND kind IN ("album", "playlist") AND status = "approved" LIMIT 1'
    );
    $stmt->execute(['id' => $collectionId, 'user_id' => $userId]);
    $collection = $stmt->fetch();

    if ($collection === false) {
        jsonFail(404, 'Альбом или плейлист не найден.');
    }

    $title = mb_substr(trim((string) ($data['title'] ?? $collection['title'])), 0, 200);
    $description = mb_substr(trim((string) ($data['description'] ?? $collection['description'] ?? '')), 0, 5000);

    if ($title === '') {
        jsonFail(422, 'Введите название.');
    }

    $cover = $collection['cover_path'] ?? null;
    $banner = $collection['banner_path'] ?? null;

    if (!empty($data['cover_data'])) {
        $newCover = $media->saveImageData((string) $data['cover_data'], $userId, 'cover');
        if ($newCover !== null) {
            if ($cover) $media->delete($cover, 'cover');
            $cover = $newCover;
        }
    }

    if (!empty($data['banner_data'])) {
        $newBanner = $media->saveImageData((string) $data['banner_data'], $userId, 'banner');
        if ($newBanner !== null) {
            if ($banner) $media->delete($banner, 'banner');
            $banner = $newBanner;
        }
    }

    $stmt = $pdo->prepare(
        'UPDATE studio_submissions
         SET title = :title, description = :description,
             cover_path = :cover, banner_path = :banner
         WHERE id = :id AND user_id = :user_id'
    );
    $stmt->execute([
        'title' => $title,
        'description' => $description !== '' ? $description : null,
        'cover' => $cover,
        'banner' => $banner,
        'id' => $collectionId,
        'user_id' => $userId,
    ]);

    jsonOut(['status' => 'ok', 'message' => 'Изменения сохранены.']);
}

if ($action === 'update_submission') {
    $submissionId = intParam($data, 'submission_id', 1);

    $stmt = $pdo->prepare(
        'SELECT * FROM studio_submissions
         WHERE id = :id AND user_id = :user_id LIMIT 1'
    );
    $stmt->execute(['id' => $submissionId, 'user_id' => $userId]);
    $submission = $stmt->fetch();

    if ($submission === false) {
        jsonFail(404, 'Материал не найден.');
    }

    $kind = (string) $submission['kind'];
    $isCollection = in_array($kind, ['album', 'playlist'], true);
    $title = mb_substr(trim((string) ($data['title'] ?? '')), 0, 200);
    $artist = mb_substr(trim((string) ($data['artist'] ?? '')), 0, 200);
    $description = mb_substr(trim((string) ($data['description'] ?? '')), 0, 5000);
    $lyrics = mb_substr(trim((string) ($data['lyrics'] ?? '')), 0, 50000);

    if ($title === '' || (!$isCollection && $artist === '')) {
        jsonFail(422, $isCollection ? 'Введите название.' : 'Введите название и исполнителя.');
    }

    if ($isCollection) {
        $artist = (string) $submission['artist'];
        $lyrics = '';
    }

    $cover = $submission['cover_path'] ?? null;
    $banner = $submission['banner_path'] ?? null;

    if (!empty($data['cover_data'])) {
        $newCover = $media->saveImageData((string) $data['cover_data'], $userId, 'cover');
        if ($newCover !== null) {
            if ($cover) $media->delete($cover, 'cover');
            $cover = $newCover;
        }
    }

    if ($isCollection && !empty($data['banner_data'])) {
        $newBanner = $media->saveImageData((string) $data['banner_data'], $userId, 'banner');
        if ($newBanner !== null) {
            if ($banner) $media->delete($banner, 'banner');
            $banner = $newBanner;
        }
    }

    $stmt = $pdo->prepare(
        'UPDATE studio_submissions
         SET title = :title, artist = :artist, description = :description,
             lyrics = :lyrics, cover_path = :cover, banner_path = :banner
         WHERE id = :id AND user_id = :user_id'
    );
    $stmt->execute([
        'title' => $title,
        'artist' => $artist,
        'description' => $description !== '' ? $description : null,
        'lyrics' => $isCollection ? null : ($lyrics !== '' ? $lyrics : null),
        'cover' => $cover,
        'banner' => $banner,
        'id' => $submissionId,
        'user_id' => $userId,
    ]);

    jsonOut(['status' => 'ok', 'message' => 'Изменения сохранены.']);
}

if ($action === 'delete_submission') {
    $submissionId = intParam($data, 'submission_id', 1);

    $stmt = $pdo->prepare(
        'SELECT id, title, audio_path, cover_path, banner_path
         FROM studio_submissions
         WHERE id = :id AND user_id = :user_id LIMIT 1'
    );
    $stmt->execute(['id' => $submissionId, 'user_id' => $userId]);
    $submission = $stmt->fetch();

    if ($submission === false) {
        jsonFail(404, 'Материал не найден.');
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM studio_submissions WHERE id = :id AND user_id = :user_id')
            ->execute(['id' => $submissionId, 'user_id' => $userId]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonFail(500, 'Не удалось удалить материал.');
    }

    $media->delete($submission['cover_path'] ?? null, 'cover');
    $media->delete($submission['banner_path'] ?? null, 'banner');
    $media->delete($submission['audio_path'] ?? null, 'audio');

    jsonOut(['status' => 'ok', 'message' => 'Материал удалён.']);
}

if ($action === 'add_collection_track') {
    $collectionId = intParam($data, 'collection_id', 1);
    $submissionId = intParam($data, 'submission_id', 1);

    $stmt = $pdo->prepare(
        'SELECT id FROM studio_submissions
         WHERE id = :id AND user_id = :user_id AND kind IN ("album", "playlist")
           AND status = "approved" LIMIT 1'
    );
    $stmt->execute(['id' => $collectionId, 'user_id' => $userId]);
    if ($stmt->fetchColumn() === false) {
        jsonFail(404, 'Альбом или плейлист не найден.');
    }

    $stmt = $pdo->prepare(
        'SELECT id FROM studio_submissions
         WHERE id = :id AND user_id = :user_id AND kind = "music" AND status = "approved" LIMIT 1'
    );
    $stmt->execute(['id' => $submissionId, 'user_id' => $userId]);
    if ($stmt->fetchColumn() === false) {
        jsonFail(404, 'Одобренный трек не найден.');
    }

    $stmt = $pdo->prepare(
        'SELECT COALESCE(MAX(sort_order), 0) + 1 FROM studio_collection_tracks WHERE collection_id = :id'
    );
    $stmt->execute(['id' => $collectionId]);
    $nextOrder = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'INSERT INTO studio_collection_tracks (collection_id, submission_id, sort_order)
         VALUES (:collection_id, :submission_id, :sort_order)
         ON DUPLICATE KEY UPDATE sort_order = sort_order'
    );
    $stmt->execute([
        'collection_id' => $collectionId,
        'submission_id' => $submissionId,
        'sort_order' => $nextOrder,
    ]);

    jsonOut(['status' => 'ok', 'message' => 'Трек добавлен.']);
}

if ($action === 'remove_collection_track') {
    $collectionId = intParam($data, 'collection_id', 1);
    $submissionId = intParam($data, 'submission_id', 1);

    $stmt = $pdo->prepare(
        'DELETE ct FROM studio_collection_tracks ct
         JOIN studio_submissions c ON c.id = ct.collection_id
         WHERE ct.collection_id = :collection_id AND ct.submission_id = :submission_id
           AND c.user_id = :user_id'
    );
    $stmt->execute([
        'collection_id' => $collectionId,
        'submission_id' => $submissionId,
        'user_id' => $userId,
    ]);

    jsonOut(['status' => 'ok', 'message' => 'Трек убран.']);
}

jsonFail(400, 'Неизвестное действие.');
