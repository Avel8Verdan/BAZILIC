<?php

declare(strict_types=1);

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(404);
    exit;
}

$directory = dirname(__DIR__) . '/.bazilic-telegram';
if (!is_file($directory . '/app/runtime.php') || !is_file($directory . '/config.php')) {
    http_response_code(503);
    exit;
}

try {
    require_once $directory . '/app/runtime.php';
    $config = bazilic_telegram_config($directory);
    $status = bazilic_telegram_http_status($_SERVER, $config);
    if ($status !== 200) {
        http_response_code($status);
        exit;
    }
    $body = file_get_contents('php://input', false, null, 0, 131073);
    if (!is_string($body) || strlen($body) > 131072) {
        http_response_code(413);
        exit;
    }
    try {
        $update = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        http_response_code(400);
        exit;
    }
    if (!is_array($update)) {
        http_response_code(400);
        exit;
    }
    bazilic_telegram_process($directory, $config, $update);
    http_response_code(204);
} catch (Throwable) {
    error_log('BAZILIC Telegram webhook: processing failed');
    http_response_code(503);
}
