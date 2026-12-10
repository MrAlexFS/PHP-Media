<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/Services/RecaptchaService.php';

$redirect = (string) ($_GET['redirect'] ?? '/');

if (
    $redirect === ''
    || $redirect[0] !== '/'
    || str_starts_with($redirect, '//')
    || str_contains($redirect, "\n")
    || str_contains($redirect, "\r")
    || str_contains($redirect, '\\')
    || str_starts_with($redirect, '/login.php')
    || str_starts_with($redirect, '/register.php')
) {
    $redirect = '/';
}

$user = currentUser($pdo);

if ($user !== null) {
    header('Location: ' . $redirect, true, 302);
    exit;
}

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, private');

$authMode = 'register';
$authRedirect = $redirect;
$recaptchaService = new RecaptchaService();
$recaptchaConfig = $recaptchaService->getPublicConfig();
$recaptchaFallbackToken = $recaptchaService->issueFallbackToken();

require dirname(__DIR__) . '/app/Views/auth_page.php';
