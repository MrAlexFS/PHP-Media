<?php
declare(strict_types=1);

/**
 * Справочник тегов: CRUD.
 * Доступ — editor/admin.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

redirectLegacyAdminPage('tags');

$user = requireAuthenticatedUser($pdo);
requireEditorOrAdmin($user);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();

    $action = (string) ($_POST['action'] ?? '');
    $name = mb_strtolower(trim((string) ($_POST['name'] ?? '')), 'UTF-8');
    $tagId = intParam($_POST, 'tag_id', 1);

    if ($name !== '') {
        $name = clip($name, 80);
    }

    if ($action === 'create') {
        if (mb_strlen($name, 'UTF-8') < 2) {
            adminRedirect('tags.php', 'Название тега слишком короткое.', 'error');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO tags (tag_name) VALUES (:name)
             ON DUPLICATE KEY UPDATE tag_name = VALUES(tag_name)'
        );
        $stmt->execute(['name' => $name]);

        adminRedirect('tags.php', 'Тег добавлен.');
    }

    if ($action === 'rename') {
        if ($tagId === null || mb_strlen($name, 'UTF-8') < 2) {
            adminRedirect('tags.php', 'Проверьте тег и название.', 'error');
        }

        try {
            $stmt = $pdo->prepare('UPDATE tags SET tag_name = :name WHERE id = :id');
            $stmt->execute(['name' => $name, 'id' => $tagId]);
        } catch (PDOException $error) {
            adminRedirect('tags.php', 'Тег с таким названием уже существует.', 'error');
        }

        adminRedirect('tags.php', 'Тег переименован.');
    }

    if ($action === 'delete') {
        if ($tagId === null) {
            adminRedirect('tags.php', 'Некорректный тег.', 'error');
        }

        $stmt = $pdo->prepare('DELETE FROM tags WHERE id = :id');
        $stmt->execute(['id' => $tagId]);

        adminRedirect('tags.php', 'Тег удалён.');
    }

    adminRedirect('tags.php', 'Неизвестное действие.', 'error');
}

$tags = $pdo->query(
    'SELECT tg.id, tg.tag_name, tg.created_at, COUNT(tt.track_id) AS tracks_count
     FROM tags tg
     LEFT JOIN track_tags tt ON tt.tag_id = tg.id
     GROUP BY tg.id, tg.tag_name, tg.created_at
     ORDER BY tracks_count DESC, tg.tag_name ASC
     LIMIT 300'
)->fetchAll();

renderAdminHeader('Теги', $user, 'tags');
?>

<section class="panel">
    <div class="panel-head">
        <h2>Новый тег</h2>
    </div>
    <form method="post" action="tags.php" class="inline-form">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create">
        <input type="text" name="name" maxlength="80" required
               placeholder="Например: лоу-фай">
        <button class="btn" type="submit">Добавить</button>
    </form>
</section>

<section class="panel">
    <div class="panel-head">
        <h2>Теги: <?= e(count($tags)) ?></h2>
    </div>
    <table class="data-table">
        <thead>
        <tr>
            <th>Тег</th>
            <th>Материалов</th>
            <th>Создан</th>
            <th>Действия</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($tags as $tag): ?>
            <tr>
                <td>
                    <form method="post" action="tags.php" class="inline-form">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="rename">
                        <input type="hidden" name="tag_id" value="<?= (int) $tag['id'] ?>">
                        <input type="text" name="name" maxlength="80"
                               value="<?= e((string) $tag['tag_name']) ?>" required>
                        <button class="btn btn-small" type="submit">Сохранить</button>
                    </form>
                </td>
                <td><?= (int) $tag['tracks_count'] ?></td>
                <td><?= e((string) $tag['created_at']) ?></td>
                <td>
                    <form method="post" action="tags.php" class="inline-form"
                          onsubmit="return confirm('Удалить тег? Связи с материалами тоже удалятся.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="tag_id" value="<?= (int) $tag['id'] ?>">
                        <button class="btn btn-small btn-danger" type="submit">Удалить</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
