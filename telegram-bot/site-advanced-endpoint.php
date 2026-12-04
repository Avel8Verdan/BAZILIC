<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

function bazilic_site_advanced_respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$directory = dirname(__DIR__) . '/.bazilic-telegram';
$private = $directory . '/app/site-advanced-api.php';
if (!is_file($private) || !is_file($directory . '/app/runtime.php')) {
    bazilic_site_advanced_respond(404, ['error' => 'unavailable']);
}

try {
    require_once $private;
    $status = bazilic_site_advanced_http_status($directory, $_SERVER);
    if ($status !== 200) {
        bazilic_site_advanced_respond($status, ['error' => 'request']);
    }
    $raw = file_get_contents('php://input', false, null, 0, BAZILIC_SITE_ADVANCED_BODY_MAX + 1);
    if (!is_string($raw) || $raw === '') {
        bazilic_site_advanced_respond(400, ['error' => 'json']);
    }
    if (strlen($raw) > BAZILIC_SITE_ADVANCED_BODY_MAX) {
        bazilic_site_advanced_respond(413, ['error' => 'size']);
    }
    try {
        $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        bazilic_site_advanced_respond(400, ['error' => 'json']);
    }
    if (!is_array($body) || array_is_list($body)) {
        bazilic_site_advanced_respond(400, ['error' => 'json']);
    }
    require_once $directory . '/app/runtime.php';
    umask(0077);
    [$status, $response] = bazilic_site_advanced_api($directory, bazilic_telegram_config($directory), $body, time());
    bazilic_site_advanced_respond($status, $response);
} catch (Throwable) {
    error_log('BAZILIC site editor runner: request processing failed');
    bazilic_site_advanced_respond(503, ['error' => 'unavailable']);
}
