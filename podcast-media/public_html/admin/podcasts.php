<?php
declare(strict_types=1);

/**
 * Подкасты: создание и редактирование серий.
 * Редактор управляет своими подкастами, администратор — всеми.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/cover_service.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

redirectLegacyAdminPage('podcasts');

$user = requireAuthenticatedUser($pdo);
requireEditorOrAdmin($user);

$isAdmin = $user['role'] === 'admin';
$statuses = ['draft' => 'Черновик', 'published' => 'Опубликован', 'hidden' => 'Скрыт'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();

    $action = (string) ($_POST['action'] ?? '');

    // Обновление обложки из Яндекс.Музыки.
    if ($action === 'cover') {
        $podcastId = intParam($_POST, 'podcast_id', 1);

        if ($podcastId === null) {
            adminRedirect('podcasts.php', 'Некорректный подкаст.', 'error');
        }

        $check = $pdo->prepare(
            'SELECT id, created_by FROM podcasts WHERE id = :id LIMIT 1'
        );
        $check->execute(['id' => $podcastId]);
        $podcastRow = $check->fetch();

        if (
            $podcastRow === false
            || (
                !$isAdmin
                && (int) $podcastRow['created_by'] !== (int) $user['id']
            )
        ) {
            adminRedirect('podcasts.php', 'Нет доступа к подкасту.', 'error');
        }

        $cover = resolveCover($pdo, 'podcast', $podcastId, true);

        adminRedirect(
            'podcasts.php',
            $cover === null
                ? 'Не удалось найти обложку в Яндекс.Музыке.'
                : 'Обложка подкаста обновлена.',
            $cover === null ? 'error' : 'ok'
        );
    }

    // Удаление подкаста. Связанные выпуски сохраняются,
    // у них только обнуляется podcast_id (ON DELETE SET NULL).
    if ($action === 'delete') {
        $podcastId = intParam($_POST, 'podcast_id', 1);

        if ($podcastId === null) {
            adminRedirect('podcasts.php', 'Некорректный подкаст.', 'error');
        }

        $check = $pdo->prepare(
            'SELECT id, title, created_by FROM podcasts WHERE id = :id LIMIT 1'
        );
        $check->execute(['id' => $podcastId]);
        $podcastRow = $check->fetch();

        if (
            $podcastRow === false
            || (
                !$isAdmin
                && (int) $podcastRow['created_by'] !== (int) $user['id']
            )
        ) {
            adminRedirect('podcasts.php', 'Нет доступа к подкасту.', 'error');
        }

        $delete = $pdo->prepare('DELETE FROM podcasts WHERE id = :id');
        $delete->execute(['id' => $podcastId]);

        adminRedirect(
            'podcasts.php',
            'Подкаст «' . $podcastRow['title'] . '» удалён. Выпуски сохранены в материалах.'
        );
    }

    $title = clip((string) ($_POST['title'] ?? ''), 200);
    $description = clip((string) ($_POST['description'] ?? ''), 5000);
    $status = (string) ($_POST['status'] ?? 'draft');
    $categoryId = intParam($_POST, 'category_id', 1);

    if (!in_array($status, array_keys($statuses), true)) {
        $status = 'draft';
    }

    if ($title === '') {
        adminRedirect('podcasts.php', 'Укажите название подкаста.', 'error');
    }

    if ($categoryId !== null) {
        $check = $pdo->prepare('SELECT id FROM categories WHERE id = :id');
        $check->execute(['id' => $categoryId]);

        if ($check->fetchColumn() === false) {
            $categoryId = null;
        }
    }

    if ($action === 'create') {
        $stmt = $pdo->prepare(
            'INSERT INTO podcasts (title, description, category_id, created_by, status)
             VALUES (:title, :description, :category_id, :created_by, :status)'
        );

        $stmt->execute([
            'title' => $title,
            'description' => $description !== '' ? $description : null,
            'category_id' => $categoryId,
            'created_by' => (int) $user['id'],
            'status' => $status,
        ]);

        adminRedirect('podcasts.php', 'Подкаст «' . $title . '» создан.');
    }

    if ($action === 'update') {
        $podcastId = intParam($_POST, 'podcast_id', 1);

        if ($podcastId === null) {
            adminRedirect('podcasts.php', 'Некорректный подкаст.', 'error');
        }

        $stmt = $pdo->prepare(
            'SELECT id, created_by FROM podcasts WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $podcastId]);
        $podcast = $stmt->fetch();

        if (
            $podcast === false
            || (
                !$isAdmin
                && (int) $podcast['created_by'] !== (int) $user['id']
            )
        ) {
            adminRedirect('podcasts.php', 'Нет доступа к подкасту.', 'error');
        }

        $update = $pdo->prepare(
            'UPDATE podcasts
             SET title = :title, description = :description,
                 status = :status, category_id = :category_id
             WHERE id = :id'
        );

        $update->execute([
            'title' => $title,
            'description' => $description !== '' ? $description : null,
            'status' => $status,
            'category_id' => $categoryId,
            'id' => $podcastId,
        ]);

        adminRedirect('podcasts.php', 'Подкаст обновлён.');
    }

    adminRedirect('podcasts.php', 'Неизвестное действие.', 'error');
}

$categories = $pdo->query(
    'SELECT id, name FROM categories ORDER BY name ASC'
)->fetchAll();

if ($isAdmin) {
    $stmt = $pdo->prepare(
        'SELECT p.id, p.title, p.description, p.status, p.category_id,
                p.created_at, u.username,
                (SELECT COUNT(*) FROM tracks t WHERE t.podcast_id = p.id) AS episodes
         FROM podcasts p
         LEFT JOIN users u ON u.id = p.created_by
         ORDER BY p.created_at DESC
         LIMIT 200'
    );
    $stmt->execute();
} else {
    $stmt = $pdo->prepare(
        'SELECT p.id, p.title, p.description, p.status, p.category_id,
                p.created_at, u.username,
                (SELECT COUNT(*) FROM tracks t WHERE t.podcast_id = p.id) AS episodes
         FROM podcasts p
         LEFT JOIN users u ON u.id = p.created_by
         WHERE p.created_by = :user_id
         ORDER BY p.created_at DESC
         LIMIT 200'
    );
    $stmt->execute(['user_id' => (int) $user['id']]);
}

$podcasts = $stmt->fetchAll();

$editId = intParam($_GET, 'edit', 1);
$editPodcast = null;

if ($editId !== null) {
    foreach ($podcasts as $podcast) {
        if ((int) $podcast['id'] === $editId) {
            $editPodcast = $podcast;
            break;
        }
    }
}

renderAdminHeader('Подкасты', $user, 'podcasts');
?>

<section class="panel">
    <div class="panel-head">
        <h2><?= $editPodcast ? 'Редактирование подкаста #' . e($editPodcast['id']) : 'Новый подкаст' ?></h2>
        <?php if ($editPodcast): ?>
            <a class="btn btn-secondary" href="podcasts.php">Создать новый</a>
        <?php endif; ?>
    </div>

    <form method="post" action="podcasts.php" class="form-grid">
        <?= csrfField() ?>
        <input type="hidden" name="action"
               value="<?= $editPodcast ? 'update' : 'create' ?>">
        <?php if ($editPodcast): ?>
            <input type="hidden" name="podcast_id" value="<?= e($editPodcast['id']) ?>">
        <?php endif; ?>

        <div class="form-row">
            <label for="title">Название <span class="req">*</span></label>
            <input id="title" name="title" type="text" maxlength="200" required
                   value="<?= e($editPodcast['title'] ?? '') ?>"
                   placeholder="Например: Тихий эфир">
        </div>

        <div class="form-row">
            <label for="description">Описание</label>
            <textarea id="description" name="description" rows="4"
                      maxlength="5000"><?= e($editPodcast['description'] ?? '') ?></textarea>
        </div>

        <div class="form-row form-row-split">
            <div>
                <label for="category_id">Категория</label>
                <select id="category_id" name="category_id">
                    <option value="">Без категории</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= e($category['id']) ?>"
                            <?= (int) ($editPodcast['category_id'] ?? 0) === (int) $category['id'] ? 'selected' : '' ?>>
                            <?= e($category['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="status">Статус</label>
                <select id="status" name="status">
                    <?php foreach ($statuses as $value => $label): ?>
                        <option value="<?= e($value) ?>"
                            <?= ($editPodcast['status'] ?? 'draft') === $value ? 'selected' : '' ?>>
                            <?= e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-actions">
            <button class="btn" type="submit">
                <?= $editPodcast ? 'Сохранить' : 'Создать подкаст' ?>
            </button>
        </div>
    </form>
</section>

<section class="panel">
    <div class="panel-head"><h2>Подкастов: <?= e(count($podcasts)) ?></h2></div>

    <?php if ($podcasts === []): ?>
        <p class="muted">Подкастов пока нет.</p>
    <?php else: ?>
        <table class="data-table">
            <thead>
            <tr>
                <th>Обложка</th>
                <th>Название</th>
                <th>Автор</th>
                <th>Выпусков</th>
                <th>Статус</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($podcasts as $podcast): ?>
                <tr>
                    <td>
                        <img class="admin-cover"
                             src="../cover.php?podcast=<?= e($podcast['id']) ?>"
                             alt="Обложка: <?= e($podcast['title'] ?? 'подкаст') ?>" loading="lazy" decoding="async" width="52" height="52">
                    </td>
                    <td>
                        <div class="cell-strong"><?= e($podcast['title']) ?></div>
                        <div class="cell-muted">
                            <?= e(clip((string) ($podcast['description'] ?? ''), 90)) ?>
                        </div>
                    </td>
                    <td><?= e($podcast['username'] ?? '—') ?></td>
                    <td><?= e($podcast['episodes']) ?></td>
                    <td>
                        <span class="badge badge-<?= e($podcast['status']) ?>">
                            <?= e($statuses[$podcast['status']] ?? $podcast['status']) ?>
                        </span>
                    </td>
                    <td class="cell-actions">
                        <a class="btn btn-small"
                           href="podcasts.php?edit=<?= e($podcast['id']) ?>">Править</a>
                        <a class="btn btn-small btn-secondary"
                           href="upload-form.php?podcast_id=<?= e($podcast['id']) ?>">
                            + Выпуск
                        </a>
                        <form method="post" action="podcasts.php" class="inline-form">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="cover">
                            <input type="hidden" name="podcast_id"
                                   value="<?= e($podcast['id']) ?>">
                            <button class="btn btn-small btn-secondary" type="submit"
                                    title="Подтянуть обложку из Яндекс.Музыки">
                                Обложка ↻
                            </button>
                        </form>
                        <form method="post" action="podcasts.php" class="inline-form"
                              onsubmit="return confirm('Удалить подкаст? Выпуски останутся в материалах.');">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="podcast_id"
                                   value="<?= e($podcast['id']) ?>">
                            <button class="btn btn-small btn-danger" type="submit">
                                Удалить
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<?php renderAdminFooter(); ?>
