<?php

declare(strict_types=1);

header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');

function bazilic_preview_asset_missing(): never
{
    http_response_code(404);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$secure = strtolower((string) ($_SERVER['HTTPS'] ?? '')) === 'on' || ($_SERVER['HTTP_X_HTTPS'] ?? '') === '1';
$draft = $_GET['draft'] ?? null;
$asset = $_GET['asset'] ?? null;
if (!$secure || !in_array($method, ['GET', 'HEAD'], true) || !is_string($draft) || !is_string($asset)
    || preg_match('/\A[a-f0-9]{32}\z/', $draft) !== 1 || strlen($asset) > 256
    || preg_match('~\A(?:[A-Za-z0-9][A-Za-z0-9_-]*/)*[A-Za-z0-9][A-Za-z0-9_-]*\.(?<extension>js|woff2)\z~', $asset, $match) !== 1) {
    bazilic_preview_asset_missing();
}

$root = __DIR__ . '/site-preview/' . $draft;
$marker = $root . '/.htaccess';
if (realpath($root) !== $root || !is_file($root . '/index.html') || !is_file($marker) || is_link($marker)
    || filemtime($marker) < time() - 172800
    || !str_starts_with((string) file_get_contents($marker, false, null, 0, 32), '# BAZILIC editor preview')) {
    bazilic_preview_asset_missing();
}
$path = $root . '/' . $asset;
if (realpath($path) !== $path || !is_file($path)) {
    bazilic_preview_asset_missing();
}
$size = filesize($path);
if (!is_int($size) || $size < 1 || $size > 2_000_000) {
    bazilic_preview_asset_missing();
}

// Timeweb serves ordinary static files before Apache can attach the CORS header.
header('Access-Control-Allow-Origin: null');
header('Cross-Origin-Resource-Policy: cross-origin');
header('Content-Type: ' . ($match['extension'] === 'js' ? 'text/javascript; charset=utf-8' : 'font/woff2'));
header('Content-Length: ' . $size);
if ($method === 'GET') {
    readfile($path);
}
