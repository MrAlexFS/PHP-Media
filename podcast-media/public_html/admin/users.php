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

redirectLegacyAdminPage('users');

$user = requireAuthenticatedUser($pdo);
requireEditorOrAdmin($user);
$isAdmin = $user['role'] === 'admin';

$allowedRoles = ['listener', 'editor', 'admin'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();

    $action = (string) ($_POST['action'] ?? '');
    $targetId = intParam($_POST, 'user_id', 1);

    if ($action !== 'create') {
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

        if (!$isAdmin && $target['role'] === 'admin') {
            adminRedirect('users.php', 'Редактор не может изменять администратора.', 'error');
        }
    }

    if ($action === 'role') {
        $role = (string) ($_POST['role'] ?? '');

        if (!in_array($role, $allowedRoles, true)) {
            adminRedirect('users.php', 'Недопустимая роль.', 'error');
        }

        if (!$isAdmin && ($role === 'admin' || $target['role'] === 'admin')) {
            adminRedirect('users.php', 'Редактор не может назначать администратора.', 'error');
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

    if ($action === 'create') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $role = (string) ($_POST['role'] ?? 'listener');
        $password = (string) ($_POST['password'] ?? '');

        if (mb_strlen($username, 'UTF-8') < 2 || mb_strlen($username, 'UTF-8') > 50) {
            adminRedirect('users.php', 'Никнейм: от 2 до 50 символов.', 'error');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            adminRedirect('users.php', 'Некорректный email.', 'error');
        }

        if (strlen(preg_replace('/\D+/', '', $phone) ?? '') < 10) {
            adminRedirect('users.php', 'Некорректный телефон.', 'error');
        }

        if (!in_array($role, $allowedRoles, true)) {
            adminRedirect('users.php', 'Недопустимая роль.', 'error');
        }

        if (!$isAdmin && $role === 'admin') {
            adminRedirect('users.php', 'Редактор не может создавать администратора.', 'error');
        }

        if (strlen($password) < 8) {
            adminRedirect('users.php', 'Пароль должен быть не короче 8 символов.', 'error');
        }

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO users
                    (username, email, phone, password_hash, display_name, role, is_verified, is_active)
                 VALUES
                    (:username, :email, :phone, :hash, :display_name, :role, 1, 1)'
            );

            $stmt->execute([
                'username' => $username,
                'email' => $email,
                'phone' => $phone,
                'hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
                'display_name' => $username,
                'role' => $role,
            ]);
        } catch (PDOException $error) {
            adminRedirect('users.php', 'Ник, email или телефон уже заняты.', 'error');
        }

        adminRedirect('users.php', 'Пользователь создан.');
    }

    if ($action === 'delete') {
        if ($targetId === (int) $user['id']) {
            adminRedirect('users.php', 'Нельзя удалить собственную учётную запись.', 'error');
        }

        if ($target['role'] === 'admin') {
            $admins = (int) $pdo->query(
                "SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1"
            )->fetchColumn();

            if ($admins <= 1) {
                adminRedirect('users.php', 'Нельзя удалить единственного администратора.', 'error');
            }
        }

        $pdo->beginTransaction();

        try {
            $pdo->prepare('DELETE FROM download_logs WHERE user_id = :id')
                ->execute(['id' => $targetId]);
            $pdo->prepare('DELETE FROM users WHERE id = :id')
                ->execute(['id' => $targetId]);
            $pdo->commit();
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            adminRedirect('users.php', 'Не удалось удалить пользователя.', 'error');
        }

        $avatar = (string) ($target['avatar_path'] ?? '');

        if ($avatar !== '') {
            $avatarFile = AVATAR_STORAGE_DIR . DIRECTORY_SEPARATOR . basename($avatar);
            if (is_file($avatarFile)) @unlink($avatarFile);
        }

        adminRedirect('users.php', 'Пользователь удалён.');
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

<section class="panel">
    <div class="panel-head"><h2>Создать пользователя</h2></div>
    <form method="post" action="users.php" class="filter-bar">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create">
        <input type="text" name="username" placeholder="Никнейм" maxlength="50" required>
        <input type="email" name="email" placeholder="Email" maxlength="254" required>
        <input type="tel" name="phone" placeholder="+7 900 000-00-00" maxlength="20" required>
        <input type="password" name="password" placeholder="Пароль" minlength="8" required>
        <select name="role">
            <?php foreach ($allowedRoles as $role): ?>
                <option value="<?= e($role) ?>"><?= e($roleLabels[$role]) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn" type="submit">Создать</button>
    </form>
</section>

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
                        <form method="post" action="users.php" class="inline-form"
                              onsubmit="return confirm('Удалить пользователя и связанные данные?');">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="user_id" value="<?= e($row['id']) ?>">
                            <button class="btn btn-small btn-danger" type="submit">Удалить</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>

<?php renderAdminFooter(); ?>
