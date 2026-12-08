<?php
declare(strict_types=1);

/**
 * Автономная математическая CAPTCHA для формы обратной связи.
 * Ответ хранится только в текущей PHP-сессии.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('GET');

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$a = random_int(2, 9);
$b = random_int(2, 9);
$usePlus = random_int(0, 1) === 1;

if ($usePlus) {
    $answer = $a + $b;
    $question = $a . ' + ' . $b;
} else {
    if ($a < $b) {
        [$a, $b] = [$b, $a];
    }
    $answer = $a - $b;
    $question = $a . ' − ' . $b;
}

$_SESSION['feedback_captcha'] = [
    'answer' => $answer,
    'created_at' => time(),
];

jsonOut([
    'status' => 'ok',
    'question' => $question,
]);
