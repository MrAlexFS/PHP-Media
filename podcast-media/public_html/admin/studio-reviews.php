<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

$user = requireAuthenticatedUser($pdo);
requireEditorOrAdmin($user);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();
    $submissionId = intParam($_POST, 'submission_id', 1);
    $decision = (string) ($_POST['decision'] ?? '');
    $note = clip((string) ($_POST['review_note'] ?? ''), 500);

    if ($submissionId === null || !in_array($decision, ['approve', 'reject'], true)) {
        adminRedirect('studio-reviews.php', 'Некорректное действие.', 'error');
    }

    $stmt = $pdo->prepare(
        'SELECT s.*, st.name AS studio_name
         FROM studio_submissions s
         JOIN artist_studios st ON st.id = s.studio_id
         WHERE s.id = :id AND s.status = "pending" LIMIT 1'
    );
    $stmt->execute(['id' => $submissionId]);
    $submission = $stmt->fetch();

    if ($submission === false) {
        adminRedirect('studio-reviews.php', 'Материал не найден или уже проверен.', 'error');
    }

    $status = $decision === 'approve' ? 'approved' : 'rejected';

    $stmt = $pdo->prepare(
        'UPDATE studio_submissions
         SET status = :status, review_note = :note, reviewer_id = :reviewer, reviewed_at = NOW()
         WHERE id = :id'
    );
    $stmt->execute([
        'status' => $status,
        'note' => $note !== '' ? $note : null,
        'reviewer' => (int) $user['id'],
        'id' => $submissionId,
    ]);

    $title = $status === 'approved' ? 'Материал одобрен' : 'Материал отклонён';
    $message = '«' . (string) $submission['title'] . '»: '
        . ($note !== '' ? $note : ($status === 'approved'
            ? 'Материал прошёл проверку и добавлен.'
            : 'Материал не прошёл проверку.'));

    $stmt = $pdo->prepare(
        'INSERT INTO notifications (user_id, type, title, message, link)
         VALUES (:user_id, :type, :title, :message, :link)'
    );
    $stmt->execute([
        'user_id' => (int) $submission['user_id'],
        'type' => 'studio_review',
        'title' => $title,
        'message' => $message,
        'link' => '/studio',
    ]);

    adminRedirect('studio-reviews.php', 'Решение сохранено, пользователь уведомлён.');
}

$tabs = [
    'music' => 'Музыка',
    'album' => 'Альбомы',
    'playlist' => 'Плейлисты',
];
$tab = (string) ($_GET['tab'] ?? 'music');
if (!isset($tabs[$tab])) $tab = 'music';

$countsStmt = $pdo->query(
    "SELECT kind, COUNT(*) AS pending_count
     FROM studio_submissions WHERE status = 'pending' GROUP BY kind"
);
$pendingCounts = ['music' => 0, 'album' => 0, 'playlist' => 0];
foreach ($countsStmt->fetchAll() ?: [] as $countRow) {
    $pendingCounts[(string) $countRow['kind']] = (int) $countRow['pending_count'];
}

$stmt = $pdo->prepare(
    'SELECT s.id, s.title, s.artist, s.album, s.kind, s.status, s.review_note,
            s.created_at, s.cover_path, st.name AS studio_name, u.username
     FROM studio_submissions s
     JOIN artist_studios st ON st.id = s.studio_id
     JOIN users u ON u.id = s.user_id
     WHERE s.kind = :kind
     ORDER BY CASE WHEN s.status = "pending" THEN 0 ELSE 1 END, s.created_at DESC
     LIMIT 100'
);
$stmt->execute(['kind' => $tab]);
$submissions = $stmt->fetchAll() ?: [];

renderAdminHeader('Редакция', $user, 'studio-reviews');
?>
<section class="panel studio-review-panel">
    <div class="panel-head">
        <div>
            <span class="studio-kicker">Центр проверки</span>
            <h2>Материалы исполнителей</h2>
            <p class="muted">Прослушайте материал, посмотрите данные и примите решение. Пользователь получит уведомление с вашим комментарием.</p>
        </div>
    </div>

    <nav class="studio-review-tabs" aria-label="Тип материалов">
        <?php foreach ($tabs as $key => $label): ?>
            <a class="studio-review-tab<?= $tab === $key ? ' active' : '' ?>"
               href="studio-reviews.php?tab=<?= e($key) ?>">
                <?= e($label) ?>
                <?php if ($pendingCounts[$key] > 0): ?>
                    <span><?= (int) $pendingCounts[$key] ?></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($submissions === []): ?>
        <div class="studio-review-empty">
            <span>🎧</span>
            <h3>Здесь пока пусто</h3>
            <p>Новые материалы этой категории появятся здесь автоматически.</p>
        </div>
    <?php endif; ?>

    <?php foreach ($submissions as $submission): ?>
        <article class="studio-review-card studio-review-card--<?= e($submission['kind']) ?>">
            <div class="studio-review-head">
                <?php if (!empty($submission['cover_path'])): ?>
                    <img src="../studio_media.php?type=cover&id=<?= (int) $submission['id'] ?>"
                         alt="" class="studio-review-cover">
                <?php else: ?>
                    <span class="studio-review-cover studio-review-cover--empty">♫</span>
                <?php endif; ?>
                <div class="studio-review-title">
                    <span class="studio-review-type"><?= e($tabs[$submission['kind']] ?? 'Материал') ?></span>
                    <h3><?= e($submission['title']) ?></h3>
                    <p><?= e($submission['artist']) ?>
                        <?= $submission['album'] !== '' ? ' · ' . e($submission['album']) : '' ?>
                        · <?= e($submission['studio_name']) ?></p>
                    <span class="badge badge-<?= e($submission['status']) ?>">
                        <?= $submission['status'] === 'pending' ? 'На проверке' : ($submission['status'] === 'approved' ? 'Одобрено' : 'Отклонено') ?>
                    </span>
                </div>
            </div>
            <audio controls preload="none" src="../studio_audio.php?id=<?= (int) $submission['id'] ?>"></audio>
            <?php if ($submission['status'] === 'pending'): ?>
                <form method="post" action="studio-reviews.php?tab=<?= e($tab) ?>" class="studio-review-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="submission_id" value="<?= (int) $submission['id'] ?>">
                    <textarea name="review_note" maxlength="500" rows="2"
                              placeholder="Комментарий пользователю (причина решения)"></textarea>
                    <div class="form-actions">
                        <button class="btn studio-approve" name="decision" value="approve" type="submit">✓ Одобрить</button>
                        <button class="btn btn-danger" name="decision" value="reject" type="submit">Отклонить</button>
                    </div>
                </form>
            <?php elseif ($submission['review_note'] !== null && $submission['review_note'] !== ''): ?>
                <p class="studio-review-comment">Комментарий: <?= e($submission['review_note']) ?></p>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</section>
<?php renderAdminFooter(); ?>
