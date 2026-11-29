<?php
declare(strict_types=1);

/**
 * API: загрузка и обработка аватара пользователя.
 * Принимает уже обрезанный квадрат (FormData), дополнительно
 * нормализует его до 256x256 и сохраняет в защищённую папку.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('POST');
$user = requireAuth($pdo);
requireCsrf();

if (!isset($_FILES['avatar']) || !is_array($_FILES['avatar'])) {
    jsonFail(422, 'Файл аватара не передан.');
}

$file = $_FILES['avatar'];

if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    jsonFail(422, 'Не удалось загрузить изображение.');
}

$size = (int) ($file['size'] ?? 0);

if ($size <= 0 || $size > 5 * 1024 * 1024) {
    jsonFail(422, 'Размер изображения не должен превышать 5 МБ.');
}

if (!is_uploaded_file((string) $file['tmp_name'])) {
    jsonFail(422, 'Некорректная загрузка файла.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = (string) $finfo->file((string) $file['tmp_name']);
$allowed = ['image/jpeg', 'image/png', 'image/webp'];

if (!in_array($mime, $allowed, true)) {
    jsonFail(422, 'Разрешены только JPEG, PNG и WebP.');
}

$info = @getimagesize((string) $file['tmp_name']);

if ($info === false || $info[0] < 16 || $info[1] < 16
    || $info[0] > 8000 || $info[1] > 8000
    || ((int) $info[0] * (int) $info[1]) > 25000000) {
    jsonFail(422, 'Некорректные размеры изображения.');
}

$isSquare = abs((int) $info[0] - (int) $info[1]) <= 2;

if (!$isSquare) {
    jsonFail(422, 'Аватар должен быть квадратным (кадрируйте фото).');
}

if (!is_dir(AVATAR_STORAGE_DIR)) {
    @mkdir(AVATAR_STORAGE_DIR, 0750, true);
}

if (!is_dir(AVATAR_STORAGE_DIR) || !is_writable(AVATAR_STORAGE_DIR)) {
    jsonFail(500, 'Хранилище аватаров недоступно.');
}

$saved = false;
$extension = 'jpg';

if (function_exists('imagecreatefromstring')) {
    $data = file_get_contents((string) $file['tmp_name']);
    $source = $data === false ? false : @imagecreatefromstring($data);

    if ($source === false) {
        jsonFail(422, 'Не удалось прочитать изображение.');
    }

    $width = imagesx($source);
    $height = imagesy($source);
    $side = min($width, $height);
    $srcX = (int) (($width - $side) / 2);
    $srcY = (int) (($height - $side) / 2);

    $targetSize = 256;
    $target = imagecreatetruecolor($targetSize, $targetSize);

    if ($target === false) {
        imagedestroy($source);
        jsonFail(500, 'Не удалось подготовить изображение.');
    }

    imagealphablending($target, false);
    imagesavealpha($target, true);
    $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
    imagefilledrectangle($target, 0, 0, $targetSize, $targetSize, $transparent);
    imagealphablending($target, true);

    imagecopyresampled(
        $target,
        $source,
        0,
        0,
        $srcX,
        $srcY,
        $targetSize,
        $targetSize,
        $side,
        $side
    );

    $extension = function_exists('imagewebp') ? 'webp' : 'jpg';
    $fileName = 'u' . (int) $user['id'] . '-'
        . bin2hex(random_bytes(8)) . '.' . $extension;
    $absolute = AVATAR_STORAGE_DIR . DIRECTORY_SEPARATOR . $fileName;

    if ($extension === 'webp') {
        $saved = imagewebp($target, $absolute, 86);
    } else {
        $saved = imagejpeg($target, $absolute, 88);
    }

    imagedestroy($source);
    imagedestroy($target);
} else {
    // GD может отсутствовать на хостинге. Клиент уже присылает
    // оптимизированный квадрат 256x256; сохраняем его как есть.
    if ((int) $info[0] > 1024 || (int) $info[1] > 1024) {
        jsonFail(422, 'Слишком большое изображение для аватара.');
    }

    $extension = match ($mime) {
        'image/png' => 'png',
        'image/webp' => 'webp',
        default => 'jpg',
    };
    $fileName = 'u' . (int) $user['id'] . '-'
        . bin2hex(random_bytes(8)) . '.' . $extension;
    $absolute = AVATAR_STORAGE_DIR . DIRECTORY_SEPARATOR . $fileName;
    $saved = move_uploaded_file((string) $file['tmp_name'], $absolute);
}

if (!$saved || !is_file($absolute)) {
    @unlink($absolute);
    jsonFail(500, 'Не удалось сохранить аватар.');
}

$oldPath = (string) ($user['avatar_path'] ?? '');

$stmt = $pdo->prepare(
    'UPDATE users SET avatar_path = :avatar WHERE id = :id'
);

try {
    $stmt->execute([
        'avatar' => $fileName,
        'id' => (int) $user['id'],
    ]);
} catch (PDOException $error) {
    @unlink($absolute);
    jsonFail(500, 'Не удалось сохранить аватар в профиле.');
}

if ($oldPath !== '') {
    $oldAbsolute = AVATAR_STORAGE_DIR . DIRECTORY_SEPARATOR . basename($oldPath);

    if (is_file($oldAbsolute)) {
        @unlink($oldAbsolute);
    }
}

$fresh = $user;
$fresh['avatar_path'] = $fileName;

jsonOut([
    'status' => 'ok',
    'message' => 'Фото профиля обновлено.',
    'avatar_url' => avatarUrl($fresh),
]);
