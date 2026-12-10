<?php
declare(strict_types=1);

/**
 * Автономная визуальная CAPTCHA VARO SOUND.
 * Требует расширение PHP GD (extension=gd).
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

header('Content-Type: image/png');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
    http_response_code(503);
    exit;
}

$code = visualCaptchaGenerate();
$width = 180;
$height = 56;
$image = imagecreatetruecolor($width, $height);

$background = imagecolorallocate($image, 24, 24, 29);
$grid = imagecolorallocate($image, 34, 36, 43);
$noise = [
    imagecolorallocate($image, 45, 72, 58),
    imagecolorallocate($image, 40, 52, 47),
    imagecolorallocate($image, 63, 91, 74),
];
$ink = [
    imagecolorallocate($image, 232, 255, 241),
    imagecolorallocate($image, 110, 231, 160),
    imagecolorallocate($image, 190, 255, 218),
];

imagefilledrectangle($image, 0, 0, $width, $height, $background);

// Лёгкая сетка и шумовые линии.
for ($i = 0; $i < 6; $i++) {
    imageline($image, random_int(0, $width), random_int(0, $height), random_int(0, $width), random_int(0, $height), $grid);
}
for ($i = 0; $i < 34; $i++) {
    $color = $noise[array_rand($noise)];
    imagesetpixel($image, random_int(1, $width - 2), random_int(1, $height - 2), $color);
}

// Крупные символы: рисуем встроенным шрифтом и увеличиваем без сглаживания,
// чтобы не зависеть от наличия TTF-файлов на сервере.
$slot = 28;
$startX = 12;

for ($i = 0, $len = strlen($code); $i < $len; $i++) {
    $char = $code[$i];
    $small = imagecreatetruecolor(9, 15);
    imagefilledrectangle($small, 0, 0, 9, 15, $background);
    imagechar($small, 5, 0, 0, $char, $ink[array_rand($ink)]);
    $charWidth = 21;
    $charHeight = 32;
    $x = $startX + ($i * $slot) + random_int(-2, 2);
    $y = random_int(11, 15);
    imagecopyresized($image, $small, $x, $y, 0, 0, $charWidth, $charHeight, 9, 15);
    imagedestroy($small);
}

// Тонкая нижняя линия — часть фирменного стиля.
imagefilledrectangle($image, 0, $height - 2, $width, $height - 1, imagecolorallocate($image, 48, 86, 64));

imagepng($image);
imagedestroy($image);
