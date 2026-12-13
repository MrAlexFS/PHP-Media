<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

redirectLegacyAdminPage('review');

$user = requireAuthenticatedUser($pdo);
requireEditorRole($user);

$tabs = [
    'music' => 'Музыка',
    'album' => 'Альбомы',
    'playlist' => 'Плейлисты',
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();
    $submissionId = intParam($_POST, 'submission_id', 1);
    $decision = (string) ($_POST['decision'] ?? '');
    $note = clip((string) ($_POST['review_note'] ?? ''), 500);
    $returnTab = (string) ($_POST['return_tab'] ?? 'music');
    $returnStudio = intParam($_POST, 'return_studio', 1);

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

    $redirect = 'studio-reviews.php?tab=' . rawurlencode(
        isset($tabs[$returnTab]) ? $returnTab : 'music'
    );

    if ($returnStudio !== null) {
        $redirect .= '&studio=' . $returnStudio;
    }

    adminRedirect($redirect, 'Решение сохранено, пользователь уведомлён.');
}

$tab = (string) ($_GET['tab'] ?? 'music');
if (!isset($tabs[$tab])) $tab = 'music';
$studioId = intParam($_GET, 'studio', 1);
$submissionId = intParam($_GET, 'submission', 1);

$countsStmt = $pdo->query(
    "SELECT kind, COUNT(*) AS pending_count
     FROM studio_submissions WHERE status = 'pending' GROUP BY kind"
);
$pendingCounts = ['music' => 0, 'album' => 0, 'playlist' => 0];
foreach ($countsStmt->fetchAll() ?: [] as $countRow) {
    $pendingCounts[(string) $countRow['kind']] = (int) $countRow['pending_count'];
}

$detail = null;
$studio = null;
$studioSubmissions = [];
$artists = [];

if ($submissionId !== null) {
    $stmt = $pdo->prepare(
        'SELECT s.*, st.name AS studio_name, st.bio AS studio_bio,
                st.avatar_path AS studio_avatar, u.username
         FROM studio_submissions s
         JOIN artist_studios st ON st.id = s.studio_id
         JOIN users u ON u.id = s.user_id
         WHERE s.id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $submissionId]);
    $detail = $stmt->fetch() ?: null;
    $tab = $detail && isset($tabs[$detail['kind']]) ? (string) $detail['kind'] : $tab;
} elseif ($studioId !== null) {
    $stmt = $pdo->prepare('SELECT * FROM artist_studios WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $studioId]);
    $studio = $stmt->fetch() ?: null;

    if ($studio !== null) {
        $stmt = $pdo->prepare(
            'SELECT id, title, artist, album, description, kind, status, review_note,
                    created_at, reviewed_at, cover_path
             FROM studio_submissions
             WHERE studio_id = :studio_id AND kind = :kind
             ORDER BY CASE WHEN status = "pending" THEN 0 ELSE 1 END, created_at DESC'
        );
        $stmt->execute(['studio_id' => $studioId, 'kind' => $tab]);
        $studioSubmissions = $stmt->fetchAll() ?: [];
    }
} else {
    $stmt = $pdo->prepare(
        'SELECT st.id, st.name, st.bio, st.avatar_path,
                COUNT(s.id) AS total,
                SUM(CASE WHEN s.status = "pending" THEN 1 ELSE 0 END) AS pending
         FROM artist_studios st
         JOIN studio_submissions s ON s.studio_id = st.id AND s.kind = :kind
         GROUP BY st.id, st.name, st.bio, st.avatar_path
         ORDER BY pending DESC, st.name ASC'
    );
    $stmt->execute(['kind' => $tab]);
    $artists = $stmt->fetchAll() ?: [];
}

renderAdminHeader('Редакция', $user, 'studio-reviews');
?>
<section class="panel studio-review-panel">
    <div class="panel-head">
        <div>
            <span class="studio-kicker">Центр проверки</span>
            <h2><?= $detail ? 'Материал исполнителя' : ($studio ? e($studio['name']) : 'Исполнители на проверке') ?></h2>
            <p class="muted">Сначала выберите исполнителя, затем материал, чтобы увидеть обложку, описание и прослушать трек.</p>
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

    <?php if ($detail): ?>
        <?php $backStudio = (int) $detail['studio_id']; ?>
        <div class="studio-review-back">
            <a href="studio-reviews.php?tab=<?= e($tab) ?>&studio=<?= $backStudio ?>">← К материалам исполнителя</a>
        </div>

        <article class="studio-material-detail">
            <div class="studio-material-hero">
                <?php if (!empty($detail['cover_path'])): ?>
                    <img src="../studio_media.php?type=cover&id=<?= (int) $detail['id'] ?>" alt="">
                <?php else: ?>
                    <span class="studio-review-cover--empty">—</span>
                <?php endif; ?>
                <div>
                    <span class="studio-review-type"><?= e($tabs[$detail['kind']] ?? 'Материал') ?></span>
                    <h3><?= e($detail['title']) ?></h3>
                    <p class="studio-material-artist"><?= e($detail['artist']) ?>
                        <?= $detail['album'] !== '' ? ' · ' . e($detail['album']) : '' ?>
                    </p>
                    <p class="muted">Студия: <?= e($detail['studio_name']) ?> · <?= e($detail['created_at']) ?></p>
                </div>
            </div>

            <?php if (!empty($detail['description'])): ?>
                <p class="studio-material-description"><?= nl2br(e($detail['description'])) ?></p>
            <?php endif; ?>

            <?php if (!empty($detail['lyrics'])): ?>
                <div class="studio-material-lyrics">
                    <strong>Текст песни</strong>
                    <pre><?= e($detail['lyrics']) ?></pre>
                </div>
            <?php endif; ?>

            <?php if ($detail['kind'] === 'music' && !empty($detail['audio_path'])): ?>
                <audio controls preload="metadata" src="../studio_audio.php?id=<?= (int) $detail['id'] ?>"></audio>
            <?php endif; ?>

            <?php if ($detail['status'] === 'pending'): ?>
                <form method="post" action="studio-reviews.php" class="studio-review-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="submission_id" value="<?= (int) $detail['id'] ?>">
                    <input type="hidden" name="return_tab" value="<?= e($tab) ?>">
                    <input type="hidden" name="return_studio" value="<?= $backStudio ?>">
                    <textarea name="review_note" maxlength="500" rows="3"
                              placeholder="Комментарий пользователю (причина решения)"></textarea>
                    <div class="form-actions">
                        <button class="btn studio-approve" name="decision" value="approve" type="submit">✓ Одобрить</button>
                        <button class="btn btn-danger" name="decision" value="reject" type="submit">Отклонить</button>
                    </div>
                </form>
            <?php else: ?>
                <span class="badge badge-<?= e($detail['status']) ?>">
                    <?= $detail['status'] === 'approved' ? 'Одобрено' : 'Отклонено' ?>
                </span>
                <?php if (!empty($detail['review_note'])): ?>
                    <p class="studio-review-comment">Комментарий: <?= e($detail['review_note']) ?></p>
                <?php endif; ?>
            <?php endif; ?>
        </article>

    <?php elseif ($studio): ?>
        <div class="studio-review-back">
            <a href="studio-reviews.php?tab=<?= e($tab) ?>">← Ко всем исполнителям</a>
        </div>

        <div class="studio-review-artist-head">
            <?php if (!empty($studio['avatar_path'])): ?>
                <img src="../studio_media.php?type=avatar&id=<?= (int) $studio['id'] ?>" alt="">
            <?php else: ?>
                <span class="studio-review-cover--empty">—</span>
            <?php endif; ?>
            <div>
                <h3><?= e($studio['name']) ?></h3>
                <?php if (!empty($studio['bio'])): ?><p><?= e($studio['bio']) ?></p><?php endif; ?>
            </div>
        </div>

        <?php if ($studioSubmissions === []): ?>
            <div class="studio-review-empty">
                <span class="studio-review-empty-mark">—</span>
                <h3>В этой вкладке пока пусто</h3>
                <p>Материалы этого исполнителя появятся здесь.</p>
            </div>
        <?php endif; ?>

        <div class="studio-review-list">
            <?php foreach ($studioSubmissions as $item): ?>
                <a class="studio-review-list-item"
                   href="studio-reviews.php?tab=<?= e($tab) ?>&studio=<?= (int) $studio['id'] ?>&submission=<?= (int) $item['id'] ?>">
                    <span class="studio-review-cover<?= empty($item['cover_path']) ? ' studio-review-cover--empty' : '' ?>">
                        <?php if (!empty($item['cover_path'])): ?>
                            <img src="../studio_media.php?type=cover&id=<?= (int) $item['id'] ?>" alt="">
                        <?php else: ?>—<?php endif; ?>
                    </span>
                    <span class="studio-review-list-copy">
                        <strong><?= e($item['title']) ?></strong>
                        <small><?= e($item['artist']) ?><?= $item['album'] !== '' ? ' · ' . e($item['album']) : '' ?></small>
                    </span>
                    <span class="badge badge-<?= e($item['status']) ?>">
                        <?= $item['status'] === 'pending' ? 'На проверке' : ($item['status'] === 'approved' ? 'Одобрено' : 'Отклонено') ?>
                    </span>
                    <span class="studio-review-arrow">›</span>
                </a>
            <?php endforeach; ?>
        </div>

    <?php else: ?>
        <?php if ($artists === []): ?>
            <div class="studio-review-empty">
                <span class="studio-review-empty-mark">—</span>
                <h3>Здесь пока пусто</h3>
                <p>Новые материалы этой категории появятся здесь автоматически.</p>
            </div>
        <?php endif; ?>

        <div class="studio-artists-grid">
            <?php foreach ($artists as $artist): ?>
                <a class="studio-artist-card"
                   href="studio-reviews.php?tab=<?= e($tab) ?>&studio=<?= (int) $artist['id'] ?>">
                    <?php if (!empty($artist['avatar_path'])): ?>
                        <img src="../studio_media.php?type=avatar&id=<?= (int) $artist['id'] ?>" alt="">
                    <?php else: ?>
                        <span class="studio-artist-avatar-empty">—</span>
                    <?php endif; ?>
                    <span>
                        <strong><?= e($artist['name']) ?></strong>
                        <small><?= (int) $artist['pending'] ?> на проверке · <?= (int) $artist['total'] ?> всего</small>
                    </span>
                    <span class="studio-review-arrow">›</span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php renderAdminFooter(); ?>

