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

// История всегда динамическая: не отдаём браузеру закэшированный список.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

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

    $trackKey = mb_substr($trackKey, 0, 191);
    $source = mb_substr($source !== '' ? $source : 'local', 0, 32);
    $title = mb_substr($title, 0, 255);
    $artist = mb_substr($artist, 0, 255);
    $album = mb_substr($album, 0, 255);
    $cover = mb_substr($cover, 0, 1000);
    $audio = mb_substr($audio, 0, 2000);

    // Сначала обновляем существующую запись, затем создаём новую.
    // Совпадение по ключу или по source+title+artist покрывает старые
    // записи, созданные до унификации track_key.
    $existing = $pdo->prepare(
        'SELECT id FROM listening_history
         WHERE user_id = ?
           AND (
               track_key = ?
               OR (source = ? AND title = ? AND artist = ?)
           )
         ORDER BY played_at DESC, id DESC LIMIT 1'
    );
    $existing->execute([
        $userId, $trackKey, $source, $title, $artist,
    ]);
    $existingId = $existing->fetchColumn();

    if ($existingId !== false) {
        $update = $pdo->prepare(
            'UPDATE listening_history
             SET source = ?, title = ?, artist = ?, album = ?,
                 cover_url = ?, duration = ?, audio_url = ?, played_at = NOW()
             WHERE user_id = ? AND id = ?'
        );
        $update->execute([
            $source, $title, $artist, $album, $cover, $duration,
            $audio, $userId, (int) $existingId,
        ]);
        $historyId = (int) $existingId;
    } else {
        $insert = $pdo->prepare(
            'INSERT INTO listening_history
             (user_id, track_key, source, title, artist, album, cover_url,
              duration, audio_url, played_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $insert->execute([
            $userId, $trackKey, $source, $title, $artist, $album, $cover,
            $duration, $audio,
        ]);
        $historyId = (int) $pdo->lastInsertId();
    }

    historyJson(['status' => 'ok', 'id' => $historyId]);
}

if ($method === 'DELETE') {
    requireCsrf();
    $stmt = $pdo->prepare('DELETE FROM listening_history WHERE user_id = ?');
    $stmt->execute([$userId]);
    historyJson(['status' => 'ok', 'deleted' => $stmt->rowCount()]);
}

historyJson(['status' => 'error', 'error' => 'Метод не поддерживается.'], 405);
