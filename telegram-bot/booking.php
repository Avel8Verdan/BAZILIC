<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Vary: Origin');

function bazilic_site_booking_respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

$secure = strtolower($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_HTTPS'] ?? '') === '1';
if (!$secure) {
    bazilic_site_booking_respond(403, ['ok' => false, 'error' => 'https']);
}
$origin = 'https://bazilic63.ru';
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
    bazilic_site_booking_respond(403, ['ok' => false, 'error' => 'origin']);
}
header('Access-Control-Allow-Origin: ' . $origin);

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'OPTIONS' && ($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] ?? '') === 'POST') {
    header('Access-Control-Allow-Methods: POST');
    header('Access-Control-Allow-Headers: Content-Type');
    http_response_code(204);
    exit;
}
if ($method !== 'POST') {
    header('Allow: OPTIONS, POST');
    bazilic_site_booking_respond(405, ['ok' => false, 'error' => 'method']);
}

$contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
if ($contentType !== 'application/json') {
    bazilic_site_booking_respond(415, ['ok' => false, 'error' => 'content_type']);
}
$raw = file_get_contents('php://input', false, null, 0, 4097);
if ($raw === false || $raw === '') {
    bazilic_site_booking_respond(400, ['ok' => false, 'error' => 'json']);
}
if (strlen($raw) > 4096) {
    bazilic_site_booking_respond(413, ['ok' => false, 'error' => 'size']);
}
try {
    $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    bazilic_site_booking_respond(400, ['ok' => false, 'error' => 'json']);
}
if (!is_array($body)) {
    bazilic_site_booking_respond(400, ['ok' => false, 'error' => 'json']);
}

try {
    $directory = dirname(__DIR__) . '/.bazilic-telegram';
    $app = $directory . '/app/booking-service.php';
    if (!is_file($app)) {
        throw new RuntimeException('Website booking service unavailable');
    }
    require_once $app;
    $lead = bazilic_validate_lead($body);
    $config = bazilic_telegram_config($directory);
    bazilic_site_booking_group($config);
    $db = bazilic_site_booking_db($directory);
    $queue = [
        'rate_key' => hash_hmac('sha256', 'bazilic/site-booking/rate/v1', $config['webhook_secret']),
        'telegram' => true,
        'sheets' => null,
    ];
    $outcome = bazilic_receive($db, $queue, $lead, $_SERVER['REMOTE_ADDR'] ?? '');
    if ($outcome === 'rate') {
        header('Retry-After: 3600');
        bazilic_site_booking_respond(429, ['ok' => false, 'error' => 'rate']);
    }
    if ($outcome === 'conflict') {
        bazilic_site_booking_respond(409, ['ok' => false, 'error' => 'conflict']);
    }
    if ($outcome === 'full') {
        bazilic_site_booking_respond(503, ['ok' => false, 'error' => 'unavailable']);
    }

    try {
        bazilic_site_booking_flush($db, $directory, $config, $lead['requestId']);
    } catch (Throwable) {
        error_log('BAZILIC website booking: immediate delivery deferred');
    }
    bazilic_site_booking_respond(202, ['ok' => true, 'status' => 'accepted', 'requestId' => $lead['requestId']]);
} catch (InvalidArgumentException $exception) {
    bazilic_site_booking_respond(422, ['ok' => false, 'error' => $exception->getMessage()]);
} catch (Throwable) {
    error_log('BAZILIC website booking: intake unavailable');
    bazilic_site_booking_respond(503, ['ok' => false, 'error' => 'unavailable']);
}
