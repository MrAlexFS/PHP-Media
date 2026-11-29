<?php
declare(strict_types=1);

/**
 * API Яндекс.Музыки (серверный прокси для фронтенда).
 *
 * GET  yandex.php?action=search&q=...&page=0
 * GET  yandex.php?action=wave&queue=...
 * GET  yandex.php?action=podcasts[&force=1]
 * GET  yandex.php?action=podcast&id=<albumId>
 * GET  yandex.php?action=album&id=<albumId>
 * GET  yandex.php?action=artist&id=<artistId>&page=0
 * GET  yandex.php?action=status
 * POST action=feedback  {type, trackId, totalPlayedSeconds, endPositionSeconds, batchId}
 * POST action=settings  {mood, energy}
 * POST action=like      {track_id, value}
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Services/YandexMusicService.php';

$method = requireMethod('GET', 'POST');
$user = requireAuth($pdo);

$service = new YandexMusicService();

$input = requestData();
$action = strtolower(trim((string) (
    $method === 'POST'
        ? ($input['action'] ?? '')
        : ($_GET['action'] ?? '')
)));

// Долгие сетевые запросы к Яндексу не должны держать блокировку сессии:
// иначе параллельные AJAX-запросы интерфейса ждут друг друга.
session_write_close();

if (!$service->isConfigured()) {
    jsonOut([
        'status' => 'error',
        'code' => 'token_missing',
        'error' => 'Яндекс.Музыка не подключена: добавьте OAuth-токен в студии.',
    ], 503);
}

/**
 * Единый ответ об ошибке сервиса.
 */
$failFromService = static function (string $message, int $status = 502): never {
    jsonFail($status, $message);
};

if ($action === 'status') {
    $account = $service->account();

    jsonOut([
        'status' => 'ok',
        'configured' => true,
        'account' => [
            'uid' => $account['uid'] ?? '',
            'login' => $account['login'] ?? '',
            'name' => $account['displayName'] ?? '',
        ],
    ]);
}

if ($action === 'search') {
    $query = clip((string) ($_GET['q'] ?? ''), 120);

    if ($query === '') {
        jsonOut(['status' => 'ok', 'empty' => true, 'text' => '']);
    }

    $result = $service->search($query, intParam($_GET, 'page', 0) ?? 0);

    if (!$result['ok']) {
        $failFromService((string) $result['error']);
    }

    jsonOut(['status' => 'ok'] + $result);
}

if ($action === 'wave') {
    $queue = isset($_GET['queue']) ? trim((string) $_GET['queue']) : null;
    $station = isset($_GET['station'])
        ? trim((string) $_GET['station'])
        : 'user:onyourwave';

    $result = $service->rotorTracks($queue, $station);

    if (!$result['ok']) {
        $failFromService((string) $result['error']);
    }

    jsonOut([
        'status' => 'ok',
        'tracks' => $result['tracks'],
        'batchId' => $result['batchId'],
        'queue' => $result['queue'],
        'station' => $result['station'],
    ]);
}

if ($action === 'podcasts') {
    $items = $service->landingPodcasts(
        isset($_GET['force']) && $_GET['force'] !== '0'
    );

    jsonOut(['status' => 'ok', 'podcasts' => $items]);
}

if ($action === 'podcast' || $action === 'album') {
    $albumId = (string) ($_GET['id'] ?? '');

    $album = $service->albumWithTracks($albumId);

    if ($album === null) {
        jsonFail(404, 'Альбом/подкаст не найден.');
    }

    jsonOut(['status' => 'ok', 'album' => $album]);
}

if ($action === 'artist') {
    $artistId = (string) ($_GET['id'] ?? '');
    $tracks = $service->artistTracks(
        $artistId,
        intParam($_GET, 'page', 0) ?? 0
    );

    jsonOut(['status' => 'ok', 'tracks' => $tracks]);
}

// ==================== Изменения (POST) ====================

if ($method !== 'POST') {
    jsonFail(400, 'Неизвестное действие.');
}

requireCsrf();

if ($action === 'feedback') {
    $event = [
        'type' => (string) ($input['type'] ?? ''),
        'trackId' => isset($input['trackId'])
            ? (string) $input['trackId']
            : '',
        'totalPlayedSeconds' => (float) ($input['totalPlayedSeconds'] ?? 0),
        'endPositionSeconds' => (float) ($input['endPositionSeconds'] ?? 0),
        'batchId' => isset($input['batchId'])
            ? (string) $input['batchId']
            : '',
    ];

    $station = isset($input['station'])
        ? trim((string) $input['station'])
        : 'user:onyourwave';

    $result = $service->rotorFeedback($event, $station);

    if (!$result['ok']) {
        jsonFail(400, (string) $result['error']);
    }

    jsonOut(['status' => 'ok', 'station' => $result['station']]);
}

if ($action === 'settings') {
    $mood = clip((string) ($input['mood'] ?? ''), 32);
    $energy = clip((string) ($input['energy'] ?? ''), 32);

    $result = $service->rotorSettings($mood, $energy);

    if (!$result['ok']) {
        jsonFail(400, (string) $result['error']);
    }

    jsonOut(['status' => 'ok', 'mood' => $mood, 'energy' => $energy]);
}

if ($action === 'like') {
    $trackId = (string) ($input['track_id'] ?? '');
    $value = (int) ($input['value'] ?? 1) === 1;

    $result = $service->likeTrack($trackId, $value);

    if (!$result['ok']) {
        jsonFail(400, (string) $result['error']);
    }

    jsonOut([
        'status' => 'ok',
        'track_id' => $trackId,
        'liked' => $value,
    ]);
}

jsonFail(400, 'Неизвестное действие.');
