<?php
declare(strict_types=1);

/**
 * Форма загрузки аудиоматериала. Доступ — editor и admin.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/tags_service.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

redirectLegacyAdminPage('upload');

$user = requireAuthenticatedUser($pdo);
requireEditorOrAdmin($user);
$tagSuggestions = allTagNames($pdo);

$categories = $pdo->query(
    'SELECT id, name FROM categories ORDER BY name ASC'
)->fetchAll();

if ($user['role'] === 'admin') {
    $podcastStmt = $pdo->prepare(
        'SELECT id, title FROM podcasts ORDER BY title ASC LIMIT 200'
    );
    $podcastStmt->execute();
} else {
    $podcastStmt = $pdo->prepare(
        'SELECT id, title FROM podcasts WHERE created_by = :user_id
         ORDER BY title ASC LIMIT 200'
    );
    $podcastStmt->execute(['user_id' => (int) $user['id']]);
}

$podcasts = $podcastStmt->fetchAll();

// Предвыбранный подкаст (переход со страницы подкастов).
$presetPodcast = intParam($_GET, 'podcast_id', 1) ?? 0;

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$maxUpload = ini_get('upload_max_filesize') ?: '2M';

renderAdminHeader('Загрузка аудио', $user, 'upload');
?>

<?php if (is_array($flash)): ?>
    <div class="flash flash-<?= e($flash['type'] ?? 'info') ?>" role="status">
        <?= e($flash['message'] ?? '') ?>
    </div>
<?php endif; ?>

<section class="panel">
    <div class="panel-head">
        <h2>Новый аудиоматериал</h2>
    </div>

    <form method="post" action="upload-track.php" enctype="multipart/form-data"
          class="form-grid" id="uploadForm">
        <?= csrfField() ?>

        <div class="form-row">
            <label for="title">Название <span class="req">*</span></label>
            <input id="title" name="title" type="text" maxlength="200" required
                   placeholder="Например: Выпуск 12 — как слушать подкасты">
        </div>

        <div class="form-row">
            <label for="description">Описание</label>
            <textarea id="description" name="description" rows="5" maxlength="10000"
                      placeholder="О чём этот выпуск"></textarea>
        </div>

        <div class="form-row form-row-split">
            <div>
                <label for="category_id">Категория</label>
                <select id="category_id" name="category_id">
                    <option value="">Без категории</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= e($category['id']) ?>">
                            <?= e($category['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="podcast_id">Подкаст</label>
                <select id="podcast_id" name="podcast_id">
                    <option value="">Отдельный материал</option>
                    <?php foreach ($podcasts as $podcast): ?>
                        <option value="<?= e($podcast['id']) ?>"
                            <?= (int) $podcast['id'] === $presetPodcast ? 'selected' : '' ?>>
                            <?= e($podcast['title']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-row form-row-split">
            <div>
                <label for="status">Статус</label>
                <select id="status" name="status">
                    <option value="draft">Черновик</option>
                    <option value="published">Опубликовать сразу</option>
                    <option value="hidden">Скрыть</option>
                </select>
            </div>
            <div>
                <label for="duration_seconds">Длительность, сек</label>
                <input id="duration_seconds" name="duration_seconds" type="number"
                       min="0" max="86400" placeholder="Определится плеером">
            </div>
        </div>

        <div class="form-row">
            <label for="tags">Теги</label>
            <input id="tags" name="tags" type="text" maxlength="500"
                   placeholder="подкаст, интервью, музыка"
                   list="tagSuggestions" autocomplete="off">
            <datalist id="tagSuggestions">
                <?php foreach ($tagSuggestions as $tagSuggestion): ?>
                    <option value="<?= e($tagSuggestion) ?>"></option>
                <?php endforeach; ?>
            </datalist>
            <small class="hint">Через запятую. Используются для поиска и фильтров.</small>
        </div>

        <div class="form-row">
            <label for="audio">Аудиофайл <span class="req">*</span></label>
            <input id="audio" name="audio" type="file"
                   accept=".mp3,.wav,.ogg,.m4a,.mp4,audio/*" required>
            <small class="hint">
                MP3, WAV, OGG, M4A. Реальный MIME-тип проверяется на сервере.
                Максимум 50 МБ (лимит PHP: <?= e($maxUpload) ?>).
            </small>
        </div>

        <div class="form-row">
            <label for="cover">Обложка</label>
            <input id="cover" name="cover" type="file"
                   accept=".jpg,.jpeg,.png,.webp,image/*">
            <small class="hint">JPEG, PNG или WebP, до 5 МБ.</small>
        </div>

        <div class="form-actions">
            <button class="btn" type="submit" id="uploadSubmit">Загрузить материал</button>
        </div>
    </form>
</section>

<?php renderAdminFooter(); ?>
