<?php
declare(strict_types=1);

/**
 * Управление пользователями и ролями. Доступ — только admin.
 *
 * POST action=role     — назначить роль listener/editor/admin;
 * POST action=status   — заблокировать или разблокировать аккаунт.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

$user = requireAuthenticatedUser($pdo);
requireAdminRole($user);

$allowedRoles = ['listener', 'editor', 'admin'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();

    $action = (string) ($_POST['action'] ?? '');
    $targetId = intParam($_POST, 'user_id', 1);

    if ($targetId === null) {
        adminRedirect('users.php', 'Некорректный пользователь.', 'error');
    }

    if ($targetId === (int) $user['id'] && $action !== 'role') {
        adminRedirect(
            'users.php',
            'Нельзя заблокировать собственную учётную запись.',
            'error'
        );
    }

    $target = findUser($pdo, $targetId);

    if ($target === null) {
        adminRedirect('users.php', 'Пользователь не найден.', 'error');
    }

    if ($action === 'role') {
        $role = (string) ($_POST['role'] ?? '');

        if (!in_array($role, $allowedRoles, true)) {
            adminRedirect('users.php', 'Недопустимая роль.', 'error');
        }

        // Администратор не может снять права с самого себя:
        // это защищает от потери единственного администратора.
        if ($targetId === (int) $user['id'] && $role !== 'admin') {
            adminRedirect(
                'users.php',
                'Нельзя понизить собственную роль администратора.',
                'error'
            );
        }

        $stmt = $pdo->prepare(
            'UPDATE users SET role = :role WHERE id = :id'
        );

        $stmt->execute(['role' => $role, 'id' => $targetId]);

        adminRedirect(
            'users.php',
            'Роль пользователя ' . $target['username'] . ' обновлена.'
        );
    }

    if ($action === 'status') {
        $isActive = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;

        $stmt = $pdo->prepare(
            'UPDATE users SET is_active = :is_active WHERE id = :id'
        );

        $stmt->execute(['is_active' => $isActive, 'id' => $targetId]);

        adminRedirect(
            'users.php',
            $isActive === 1
                ? 'Аккаунт разблокирован: ' . $target['username']
                : 'Аккаунт заблокирован: ' . $target['username']
        );
    }

    adminRedirect('users.php', 'Неизвестное действие.', 'error');
}

$q = clip((string) ($_GET['q'] ?? ''), 100);
$roleFilter = (string) ($_GET['role'] ?? '');

$where = [];
$params = [];

if ($q !== '') {
    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    $where[] = '(username LIKE :search_name OR email LIKE :search_email OR phone LIKE :search_phone)';
    $params['search_name'] = '%' . $escaped . '%';
    $params['search_email'] = $params['search_name'];
    $params['search_phone'] = $params['search_name'];
}

if (in_array($roleFilter, $allowedRoles, true)) {
    $where[] = 'role = :role';
    $params['role'] = $roleFilter;
}

$whereSql = $where === [] ? '1 = 1' : implode(' AND ', $where);

$sql = "SELECT
            u.id,
            u.username,
            u.email,
            u.phone,
            u.role,
            u.is_verified,
            u.is_active,
            u.created_at,
            (
                SELECT COUNT(*)
                FROM tracks t
                WHERE t.uploader_id = u.id
            ) AS tracks_count,
            (
                SELECT COUNT(*)
                FROM statistics s
                WHERE s.user_id = u.id
            ) AS listens_count
        FROM users u
        WHERE {$whereSql}
        ORDER BY u.created_at DESC
        LIMIT 200";

$stmt = $pdo->prepare($sql);

foreach ($params as $name => $value) {
    $stmt->bindValue(':' . $name, $value, PDO::PARAM_STR);
}

$stmt->execute();
$users = $stmt->fetchAll();

$roleLabels = [
    'listener' => 'Слушатель',
    'editor' => 'Редактор',
    'admin' => 'Администратор',
];

renderAdminHeader('Пользователи', $user, 'users');
?>

<form class="filter-bar" method="get" action="users.php">
    <input type="search" name="q" value="<?= e($q) ?>"
           placeholder="Поиск по нику, email или телефону">
    <select name="role">
        <option value="">Все роли</option>
        <?php foreach ($allowedRoles as $role): ?>
            <option value="<?= e($role) ?>"<?= $roleFilter === $role ? ' selected' : '' ?>>
                <?= e($roleLabels[$role]) ?>
            </option>
        <?php endforeach; ?>
    </select>
    <button class="btn" type="submit">Найти</button>
    <?php if ($q !== '' || $roleFilter !== ''): ?>
        <a class="btn btn-secondary" href="users.php">Сбросить</a>
    <?php endif; ?>
</form>

<section class="panel">
    <div class="panel-head">
        <h2>Найдено: <?= e(count($users)) ?></h2>
    </div>

    <table class="data-table">
        <thead>
        <tr>
            <th>Пользователь</th>
            <th>Контакты</th>
            <th>Материалов</th>
            <th>Прослушиваний</th>
            <th>Роль</th>
            <th>Статус</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($users as $row): ?>
            <?php $isSelf = (int) $row['id'] === (int) $user['id']; ?>
            <tr>
                <td>
                    <div class="cell-strong"><?= e($row['username']) ?></div>
                    <div class="cell-muted">с <?= e($row['created_at']) ?></div>
                </td>
                <td>
                    <div><?= e($row['email']) ?></div>
                    <div class="cell-muted"><?= e($row['phone']) ?></div>
                </td>
                <td><?= e($row['tracks_count']) ?></td>
                <td><?= e($row['listens_count']) ?></td>
                <td>
                    <form method="post" action="users.php" class="inline-form">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="role">
                        <input type="hidden" name="user_id" value="<?= e($row['id']) ?>">
                        <select name="role" <?= $isSelf ? 'disabled' : '' ?>>
                            <?php foreach ($allowedRoles as $role): ?>
                                <option value="<?= e($role) ?>"
                                    <?= $row['role'] === $role ? 'selected' : '' ?>>
                                    <?= e($roleLabels[$role]) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button class="btn btn-small" type="submit"
                                <?= $isSelf ? 'disabled' : '' ?>>OK</button>
                    </form>
                </td>
                <td>
                    <?php if ((int) $row['is_active'] === 1): ?>
                        <span class="badge badge-published">Активен</span>
                    <?php else: ?>
                        <span class="badge badge-hidden">Заблокирован</span>
                    <?php endif; ?>

                    <?php if (!$isSelf): ?>
                        <form method="post" action="users.php" class="inline-form">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="status">
                            <input type="hidden" name="user_id" value="<?= e($row['id']) ?>">
                            <input type="hidden" name="is_active"
                                   value="<?= (int) $row['is_active'] === 1 ? '0' : '1' ?>">
                            <button class="btn btn-small btn-secondary" type="submit">
                                <?= (int) $row['is_active'] === 1 ? 'Заблокировать' : 'Разблокировать' ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>

<?php renderAdminFooter(); ?>
