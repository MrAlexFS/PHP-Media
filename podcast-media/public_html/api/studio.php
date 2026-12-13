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
            'SELECT id, title, artist, album, kind, description, status, review_note, created_at, reviewed_at, cover_path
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
        $submission['audio_url'] = 'studio_audio.php?id=' . (int) $submission['id'];
    }
    unset($submission);

    jsonOut(['status' => 'ok', 'studio' => $studioData, 'submissions' => $submissions]);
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
    $kind = (string) ($_POST['kind'] ?? $data['kind'] ?? 'music');

    if (!in_array($kind, ['music', 'album', 'playlist'], true)) {
        $kind = 'music';
    }

    if ($title === '' || $artist === '') {
        jsonFail(422, 'Укажите название трека и исполнителя.');
    }

    if (!isset($_FILES['audio']) || !is_array($_FILES['audio'])) {
        jsonFail(422, 'Загрузите аудиофайл.');
    }

    [$audioName, $mime, $size, $error] = $media->saveAudio($_FILES['audio'], $userId);

    if ($audioName === null) {
        jsonFail(422, $error ?: 'Не удалось сохранить аудио.');
    }

    $coverName = null;

    if (!empty($data['cover_data'])) {
        $coverName = $media->saveImageData((string) $data['cover_data'], $userId, 'cover');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO studio_submissions
         (studio_id, user_id, title, artist, album, kind, description, cover_path, audio_path, mime_type, file_size_bytes)
         VALUES (:studio_id, :user_id, :title, :artist, :album, :kind, :description, :cover, :audio, :mime, :size)'
    );
    $stmt->execute([
        'studio_id' => (int) $studio['id'], 'user_id' => $userId,
        'title' => $title, 'artist' => $artist, 'album' => $album !== '' ? $album : null,
        'kind' => $kind,
        'description' => $description !== '' ? $description : null,
        'cover' => $coverName, 'audio' => $audioName, 'mime' => $mime, 'size' => $size,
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

jsonFail(400, 'Неизвестное действие.');
