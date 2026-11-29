<?php
declare(strict_types=1);

/**
 * Устаревшая точка входа.
 * Аутентификация выполняется в модальном окне на главной странице,
 * поэтому здесь просто перенаправляем пользователя.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

if (currentUser($pdo) !== null) {
    redirect('admin/index.php');
}

redirect('index.php');
