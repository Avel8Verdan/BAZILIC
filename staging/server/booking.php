<?php

declare(strict_types=1);

define('BAZILIC_LEADS_ENTRY', true);
require __DIR__ . '/leads.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

function respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, ['ok' => false, 'error' => 'method']);
}

$contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
if ($contentType !== 'application/json') {
    respond(415, ['ok' => false, 'error' => 'content_type']);
}

$raw = file_get_contents('php://input', false, null, 0, 4097);
if ($raw === false || $raw === '') {
    respond(400, ['ok' => false, 'error' => 'json']);
}
if (strlen($raw) > 4096) {
    respond(413, ['ok' => false, 'error' => 'size']);
}

try {
    $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    respond(400, ['ok' => false, 'error' => 'json']);
}
if (!is_array($body)) {
    respond(400, ['ok' => false, 'error' => 'json']);
}

try {
    $directory = bazilic_lead_directory();
    $config = bazilic_lead_config($directory);
    $https = strtolower($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_HTTPS'] ?? '') === '1';
    if (!$https) {
        respond(403, ['ok' => false, 'error' => 'https']);
    }
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $config['origin']) {
        respond(403, ['ok' => false, 'error' => 'origin']);
    }

    $lead = bazilic_validate_lead($body);
    $outcome = bazilic_receive(bazilic_lead_db($directory), $config, $lead, $_SERVER['REMOTE_ADDR'] ?? '');
    if ($outcome === 'rate') {
        header('Retry-After: 3600');
        respond(429, ['ok' => false, 'error' => $outcome]);
    }
    if ($outcome === 'conflict') {
        respond(409, ['ok' => false, 'error' => $outcome]);
    }
    if ($outcome === 'full') {
        respond(503, ['ok' => false, 'error' => 'unavailable']);
    }
    respond(202, ['ok' => true, 'status' => 'accepted']);
} catch (InvalidArgumentException $exception) {
    respond(422, ['ok' => false, 'error' => $exception->getMessage()]);
} catch (Throwable) {
    // Error details from PDO or provider configuration may contain private data.
    respond(503, ['ok' => false, 'error' => 'unavailable']);
}
