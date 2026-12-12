<?php
declare(strict_types=1);

/**
 * История прослушивания пользователя.
 * GET    — список с пагинацией;
 * POST   — записать запуск трека;
 * DELETE — очистить историю.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

$user = requireAuth($pdo);
$userId = (int) $user['id'];
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

function historyJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($method === 'GET') {
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = min(100, max(10, (int) ($_GET['per_page'] ?? 30)));
    $offset = ($page - 1) * $perPage;

    $count = $pdo->prepare('SELECT COUNT(*) FROM listening_history WHERE user_id = ?');
    $count->execute([$userId]);
    $total = (int) $count->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT id, track_key, source, title, artist, album, cover_url, duration, audio_url, played_at
         FROM listening_history
         WHERE user_id = ?
         ORDER BY played_at DESC, id DESC
         LIMIT ' . $perPage . ' OFFSET ' . $offset
    );
    $stmt->execute([$userId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($items as &$item) {
        $item['id'] = (int) $item['id'];
        $item['duration'] = (int) $item['duration'];
        $item['played_at'] = (string) $item['played_at'];
        $item['cover'] = (string) ($item['cover_url'] ?? '');
        $item['audio'] = (string) ($item['audio_url'] ?? '');
    }
    unset($item);

    historyJson([
        'status' => 'ok',
        'items' => $items,
        'page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'pages' => max(1, (int) ceil($total / $perPage)),
        'has_more' => $offset + count($items) < $total,
    ]);
}

if ($method === 'POST') {
    requireCsrf();

    $raw = file_get_contents('php://input');
    $data = json_decode((string) $raw, true);

    if (!is_array($data)) {
        historyJson(['status' => 'error', 'error' => 'Некорректный JSON.'], 422);
    }

    $title = trim((string) ($data['title'] ?? ''));
    $artist = trim((string) ($data['artist'] ?? ''));
    $source = strtolower(trim((string) ($data['source'] ?? 'local')));
    $trackKey = trim((string) ($data['track_key'] ?? ''));
    $album = trim((string) ($data['album'] ?? ''));
    $cover = trim((string) ($data['cover'] ?? ''));
    $audio = trim((string) ($data['audio'] ?? ''));
    $duration = max(0, (int) ($data['duration'] ?? 0));

    if ($title === '' || $trackKey === '') {
        historyJson(['status' => 'error', 'error' => 'Недостаточно данных трека.'], 422);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO listening_history
         (user_id, track_key, source, title, artist, album, cover_url, duration, audio_url, played_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE
             id = LAST_INSERT_ID(id),
             source = VALUES(source),
             title = VALUES(title),
             artist = VALUES(artist),
             album = VALUES(album),
             cover_url = VALUES(cover_url),
             duration = VALUES(duration),
             audio_url = VALUES(audio_url),
             played_at = NOW()'
    );
    $stmt->execute([
        $userId,
        mb_substr($trackKey, 0, 191),
        mb_substr($source !== '' ? $source : 'local', 0, 32),
        mb_substr($title, 0, 255),
        mb_substr($artist, 0, 255),
        mb_substr($album, 0, 255),
        mb_substr($cover, 0, 1000),
        $duration,
        mb_substr($audio, 0, 2000),
    ]);

    historyJson(['status' => 'ok', 'id' => (int) $pdo->lastInsertId()]);
}

if ($method === 'DELETE') {
    requireCsrf();
    $stmt = $pdo->prepare('DELETE FROM listening_history WHERE user_id = ?');
    $stmt->execute([$userId]);
    historyJson(['status' => 'ok', 'deleted' => $stmt->rowCount()]);
}

historyJson(['status' => 'error', 'error' => 'Метод не поддерживается.'], 405);
