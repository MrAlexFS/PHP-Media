<?php
declare(strict_types=1);

/**
 * Обработчик загрузки аудиоматериала.
 * Принимает только POST от editor/admin с валидным CSRF-токеном.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Services/UploadService.php';
require_once dirname(__DIR__, 2) . '/app/tags_service.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

$user = requireAuthenticatedUser($pdo);
requireEditorOrAdmin($user);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    redirect('upload-form.php');
}

requireCsrf();

$title = clip((string) ($_POST['title'] ?? ''), 200);
$description = clip((string) ($_POST['description'] ?? ''), 10000);
$tags = clip((string) ($_POST['tags'] ?? ''), 500);
$status = (string) ($_POST['status'] ?? 'draft');
$duration = intParam($_POST, 'duration_seconds', 0) ?? 0;

if ($title === '') {
    adminRedirect('upload-form.php', 'Укажите название материала.', 'error');
}

if (!in_array($status, ['draft', 'published', 'hidden'], true)) {
    $status = 'draft';
}

// Категория проверяется по БД.
$categoryId = intParam($_POST, 'category_id', 1);

if ($categoryId !== null) {
    $stmt = $pdo->prepare('SELECT id FROM categories WHERE id = :id');
    $stmt->execute(['id' => $categoryId]);

    if ($stmt->fetchColumn() === false) {
        adminRedirect('upload-form.php', 'Категория не найдена.', 'error');
    }
}

// Подкаст: редактор — только свой, администратор — любой.
$podcastId = intParam($_POST, 'podcast_id', 1);

if ($podcastId !== null) {
    if ($user['role'] === 'admin') {
        $stmt = $pdo->prepare('SELECT id FROM podcasts WHERE id = :id');
        $stmt->execute(['id' => $podcastId]);
    } else {
        $stmt = $pdo->prepare(
            'SELECT id FROM podcasts WHERE id = :id AND created_by = :user_id'
        );
        $stmt->execute([
            'id' => $podcastId,
            'user_id' => (int) $user['id'],
        ]);
    }

    if ($stmt->fetchColumn() === false) {
        adminRedirect('upload-form.php', 'Нет доступа к выбранному подкасту.', 'error');
    }
}

$audio = null;
$cover = null;

try {
    $audio = storeAudioUpload($_FILES['audio'] ?? null);
    $cover = storeCoverUpload($_FILES['cover'] ?? null);

    $stmt = $pdo->prepare(
        'INSERT INTO tracks (
            podcast_id, title, description, file_path, cover_path,
            mime_type, file_size_bytes, duration_seconds,
            category_id, uploader_id, status
         ) VALUES (
            :podcast_id, :title, :description, :file_path, :cover_path,
            :mime_type, :file_size_bytes, :duration_seconds,
            :category_id, :uploader_id, :status
         )'
    );

    $stmt->execute([
        'podcast_id' => $podcastId,
        'title' => $title,
        'description' => $description !== '' ? $description : null,
        'file_path' => $audio['relative_path'],
        'cover_path' => $cover['relative_path'] ?? null,
        'mime_type' => $audio['mime_type'],
        'file_size_bytes' => $audio['size_bytes'],
        'duration_seconds' => $duration > 0 ? $duration : null,
        'category_id' => $categoryId,
        'uploader_id' => (int) $user['id'],
        'status' => $status,
    ]);

    $trackId = (int) $pdo->lastInsertId();

    if ($tags !== '') {
        syncTrackTags($pdo, $trackId, $tags);
    }

} catch (UploadValidationException $e) {
    removeStoredUpload($audio);
    removeStoredUpload($cover);

    adminRedirect('upload-form.php', $e->getMessage(), 'error');

} catch (Throwable $e) {
    error_log('Ошибка загрузки аудио: ' . $e->getMessage());

    removeStoredUpload($audio);
    removeStoredUpload($cover);

    adminRedirect(
        'upload-form.php',
        'Не удалось сохранить аудиоматериал. Попробуйте ещё раз.',
        'error'
    );
}

adminRedirect(
    'tracks.php?edit=' . $trackId,
    'Материал «' . $title . '» сохранён. Статус: ' . $status . '.'
);
