<?php

declare(strict_types=1);

require_once __DIR__ . '/site-editor.php';

const BAZILIC_SITE_ADVANCED_BODY_MAX = 512_000;
const BAZILIC_SITE_ADVANCED_LEASE_SECONDS = 900;
const BAZILIC_SITE_ADVANCED_FILES = ['index.html', 'styles.css', 'app.js'];
const BAZILIC_SITE_ADVANCED_EDITS_MAX = 16;
const BAZILIC_SITE_ADVANCED_FIND_MAX = 24_000;
const BAZILIC_SITE_ADVANCED_REPLACE_MAX = 32_000;

function bazilic_site_advanced_hex(mixed $value, int $length): bool
{
    return is_string($value) && strlen($value) === $length && ctype_xdigit($value) && $value === strtolower($value);
}

function bazilic_site_advanced_http_status(string $directory, array $server): int
{
    $secure = strtolower((string) ($server['HTTPS'] ?? '')) === 'on' || ($server['HTTP_X_HTTPS'] ?? '') === '1';
    if (!$secure || ($server['REQUEST_METHOD'] ?? '') !== 'POST') {
        return 404;
    }
    // The Timeweb proxy does not forward Authorization to this PHP endpoint.
    $token = $server['HTTP_X_BAZILIC_RUNNER_KEY'] ?? '';
    if (!bazilic_site_advanced_hex($token, 64)) {
        return 403;
    }
    $config = bazilic_site_editor_read($directory . '/site-editor/advanced-config.json');
    $hash = $config['runner_key_hash'] ?? null;
    if (!bazilic_site_advanced_hex($hash, 64) || !hash_equals($hash, hash('sha256', $token))) {
        return 403;
    }
    $type = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''), 2)[0]));
    if ($type !== 'application/json') {
        return 415;
    }
    return (int) ($server['CONTENT_LENGTH'] ?? 0) <= BAZILIC_SITE_ADVANCED_BODY_MAX ? 200 : 413;
}

function bazilic_site_advanced_owned(array $draft, string $id, array $config): bool
{
    $chat = bazilic_telegram_id($config['admin_chat_id'] ?? null);
    $user = bazilic_telegram_id($draft['user_id'] ?? null, true);
    return $chat !== null && str_starts_with($chat, '-')
        && ($draft['id'] ?? null) === $id
        && bazilic_telegram_id($draft['chat_id'] ?? null) === $chat
        && $user !== null
        && bazilic_telegram_is_admin($user, $config);
}

function bazilic_site_advanced_base(string $editor, array $draft): ?array
{
    $filename = $editor . '/advanced/' . $draft['id'] . '/base.json';
    if (is_link($filename)) {
        return null;
    }
    $base = bazilic_site_editor_read($filename);
    $version = $draft['base_version'] ?? null;
    $request = $draft['request'] ?? null;
    $files = $base['files'] ?? null;
    if (!bazilic_site_advanced_hex($version, 64) || ($base['base_version'] ?? null) !== $version
        || ($base['id'] ?? null) !== $draft['id'] || !is_string($request) || trim($request) === ''
        || mb_strlen($request, 'UTF-8') > 2000 || !is_array($files) || count($files) !== count(BAZILIC_SITE_ADVANCED_FILES)) {
        return null;
    }
    foreach (BAZILIC_SITE_ADVANCED_FILES as $name) {
        $contents = $files[$name] ?? null;
        if (!is_string($contents) || $contents === '' || strlen($contents) > 250_000 || str_contains($contents, "\0")) {
            return null;
        }
    }
    return ['id' => $draft['id'], 'base_version' => $version, 'request' => $request, 'files' => $files];
}

function bazilic_site_advanced_claim(string $editor, array $config, int $now): ?array
{
    $eligible = [];
    foreach (glob($editor . '/drafts/*.json') ?: [] as $path) {
        $id = basename($path, '.json');
        if (!bazilic_site_advanced_hex($id, 24) || is_link($path)) {
            continue;
        }
        $draft = bazilic_site_editor_read($path);
        $state = $draft['state'] ?? null;
        if ($state !== 'advanced_available'
            && ($state !== 'advanced_processing' || (int) ($draft['advanced_lease_until'] ?? 0) > $now)) {
            continue;
        }
        if (bazilic_site_advanced_owned($draft, $id, $config)) {
            $eligible[] = ['draft' => $draft, 'path' => $path];
        }
    }
    usort($eligible, static fn(array $left, array $right): int =>
        ((int) ($left['draft']['updated_at'] ?? 0) <=> (int) ($right['draft']['updated_at'] ?? 0))
        ?: ($left['draft']['id'] <=> $right['draft']['id']));
    foreach ($eligible as ['draft' => $draft, 'path' => $path]) {
        $job = bazilic_site_advanced_base($editor, $draft);
        if ($job === null) {
            continue;
        }
        $job['lease'] = bin2hex(random_bytes(24));
        $draft['state'] = 'advanced_processing';
        $draft['advanced_lease'] = $job['lease'];
        $draft['advanced_lease_until'] = $now + BAZILIC_SITE_ADVANCED_LEASE_SECONDS;
        bazilic_site_editor_write($path, $draft);
        return $job;
    }
    return null;
}

function bazilic_site_advanced_result(mixed $result): ?array
{
    if (!is_array($result)) {
        return null;
    }
    $status = $result['status'] ?? null;
    $summary = $result['summary'] ?? null;
    $edits = $result['edits'] ?? [];
    if (!in_array($status, ['ready', 'question', 'unsupported', 'failed'], true)
        || !is_string($summary) || trim($summary) === '' || !mb_check_encoding($summary, 'UTF-8')
        || mb_strlen($summary, 'UTF-8') > 600 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\p{Cf}]/u', $summary) !== 0
        || !is_array($edits) || !array_is_list($edits) || count($edits) > BAZILIC_SITE_ADVANCED_EDITS_MAX
        || ($status === 'ready') !== ($edits !== [])) {
        return null;
    }
    $normalized = [];
    foreach ($edits as $edit) {
        $file = $edit['file'] ?? null;
        $find = $edit['find'] ?? null;
        $replace = $edit['replace'] ?? null;
        if (!in_array($file, BAZILIC_SITE_ADVANCED_FILES, true)
            || !is_string($find) || $find === '' || strlen($find) > BAZILIC_SITE_ADVANCED_FIND_MAX
            || !is_string($replace) || strlen($replace) > BAZILIC_SITE_ADVANCED_REPLACE_MAX || $find === $replace
            || str_contains($find, "\0") || str_contains($replace, "\0")
            || !mb_check_encoding($find, 'UTF-8') || !mb_check_encoding($replace, 'UTF-8')) {
            return null;
        }
        $normalized[] = ['file' => $file, 'find' => $find, 'replace' => $replace];
    }
    return ['status' => $status, 'summary' => trim($summary), 'edits' => $normalized];
}

function bazilic_site_advanced_submit(string $editor, array $config, array $body, int $now): array
{
    $id = $body['id'] ?? null;
    $lease = $body['lease'] ?? null;
    $version = $body['base_version'] ?? null;
    $result = bazilic_site_advanced_result($body['result'] ?? null);
    if (!bazilic_site_advanced_hex($id, 24) || !bazilic_site_advanced_hex($lease, 48)
        || !bazilic_site_advanced_hex($version, 64) || $result === null) {
        return [400, ['error' => 'result']];
    }
    $path = $editor . '/drafts/' . $id . '.json';
    $draft = is_link($path) ? null : bazilic_site_editor_read($path);
    if ($draft === null || !bazilic_site_advanced_owned($draft, $id, $config) || ($draft['state'] ?? null) === 'cancelled'
        || ($draft['base_version'] ?? null) !== $version) {
        return [409, ['error' => 'job']];
    }
    $candidate = ['id' => $id, 'lease' => $lease, 'base_version' => $version, 'result' => $result];
    $digest = hash('sha256', json_encode($candidate, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if (($draft['advanced_submitted_lease'] ?? null) === $lease && ($draft['advanced_result_hash'] ?? null) === $digest) {
        return [200, ['accepted' => true]];
    }
    if (($draft['state'] ?? null) !== 'advanced_processing' || ($draft['advanced_lease'] ?? null) !== $lease
        || (int) ($draft['advanced_lease_until'] ?? 0) <= $now || bazilic_site_advanced_base($editor, $draft) === null) {
        return [409, ['error' => 'lease']];
    }
    bazilic_site_editor_write($editor . '/advanced/' . $id . '/candidate.json', $candidate);
    $draft['state'] = 'advanced_candidate';
    $draft['advanced_submitted_lease'] = $lease;
    $draft['advanced_result_hash'] = $digest;
    $draft['updated_at'] = $now;
    bazilic_site_editor_write($path, $draft);
    return [200, ['accepted' => true]];
}

function bazilic_site_advanced_api(string $directory, array $config, array $body, int $now): array
{
    $action = $body['action'] ?? null;
    if (!in_array($action, ['claim', 'submit'], true)) {
        return [400, ['error' => 'action']];
    }
    return bazilic_site_editor_lock($directory, static fn(string $editor): array => $action === 'claim'
        ? [200, ['job' => bazilic_site_advanced_claim($editor, $config, $now)]]
        : bazilic_site_advanced_submit($editor, $config, $body, $now));
}
