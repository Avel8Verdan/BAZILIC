<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/site-advanced-api.php';
require_once __DIR__ . '/site-gateway.php';

function bazilic_site_cloud_settings(string $directory, bool $includeDisabled = false): ?array
{
    $path = $directory . '/site-editor/cloud-config.json';
    if (!file_exists($path) && !is_link($path)) {
        return null;
    }
    $stat = lstat($path);
    if ($stat === false || is_link(dirname($path)) || is_link($path) || !is_file($path) || ($stat['mode'] & 0777) !== 0600
        || (function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid())) {
        throw new RuntimeException('Закрытые настройки облачного сборщика должны принадлежать оператору и иметь права 0600.');
    }
    if ($stat['size'] > 8192) {
        throw new RuntimeException('Проверьте закрытые настройки облачного сборщика.');
    }
    try {
        $settings = bazilic_site_editor_read($path);
    } catch (JsonException | RuntimeException) {
        throw new RuntimeException('Проверьте закрытые настройки облачного сборщика.');
    }
    if (!$includeDisabled && ($settings['enabled'] ?? false) !== true) {
        return null;
    }
    $key = $settings['api_key'] ?? null;
    $model = $settings['model'] ?? null;
    $node = $settings['node_binary'] ?? null;
    if (!is_string($key) || preg_match('/\A[\x21-\x7E]{8,512}\z/', $key) !== 1
        || !is_string($model) || preg_match('~\A[A-Za-z0-9][A-Za-z0-9._:/-]{0,119}\z~', $model) !== 1
        || !is_string($node) || strlen($node) > 512 || preg_match('~\A/[^\x00-\x1f\x7f]+/node\z~', $node) !== 1
        || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $node) === 1
        || ($node = realpath($node)) === false || basename($node) !== 'node' || !is_file($node) || !is_executable($node)) {
        throw new RuntimeException('Для облачного сборщика укажите ключ AI Gateway, модель и абсолютный путь к Node.js.');
    }
    return ['api_key' => $key, 'model' => $model, 'node_binary' => $node];
}

function bazilic_site_cloud_js_check(string $node, string $source): bool
{
    if (!function_exists('proc_open')) {
        return false;
    }
    $input = tmpfile();
    if ($input === false) {
        return false;
    }
    try {
        if (fwrite($input, $source) !== strlen($source) || !rewind($input)) {
            return false;
        }
        $process = proc_open([$node, '--check', '--input-type=module'], [
            0 => $input,
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes, null, ['PATH' => '/usr/bin:/bin', 'LC_ALL' => 'C']);
        if ($process === false) {
            return false;
        }
        $deadline = hrtime(true) + 8_000_000_000;
        $status = proc_get_status($process);
        while ($status['running'] && hrtime(true) < $deadline) {
            usleep(20_000);
            $status = proc_get_status($process);
        }
        if ($status['running']) {
            proc_terminate($process, 9);
            proc_close($process);
            return false;
        }
        $exit = proc_close($process);
        return ($status['exitcode'] >= 0 ? $status['exitcode'] : $exit) === 0;
    } finally {
        fclose($input);
    }
}

function bazilic_site_cloud_validate(#[SensitiveParameter] array $job, #[SensitiveParameter] array $candidate, string $node): ?array
{
    $result = bazilic_site_advanced_result($candidate);
    if ($result === null || count($result['edits']) > 12) {
        return null;
    }
    $files = $job['files'];
    foreach ($result['edits'] as $edit) {
        $file = $edit['file'];
        if (substr_count($files[$file], $edit['find']) !== 1) {
            return null;
        }
        $files[$file] = str_replace($edit['find'], $edit['replace'], $files[$file]);
        if (strlen($files[$file]) > 500_000) {
            return null;
        }
    }
    return $files['app.js'] === $job['files']['app.js'] || bazilic_site_cloud_js_check($node, $files['app.js'])
        ? $result : null;
}

/** Preserve the shared queue contract when this particular runner cannot proceed. */
function bazilic_site_cloud_defer(string $directory, #[SensitiveParameter] array $config, #[SensitiveParameter] array $job, int $now, string $category): string
{
    return bazilic_site_editor_lock($directory, static function (string $editor) use ($config, $job, $now, $category): string {
        $path = $editor . '/drafts/' . $job['id'] . '.json';
        $draft = is_link($path) ? null : bazilic_site_editor_read($path);
        if ($draft === null || !bazilic_site_advanced_owned($draft, $job['id'], $config)
            || ($draft['state'] ?? null) !== 'advanced_processing' || ($draft['base_version'] ?? null) !== $job['base_version']
            || ($draft['advanced_lease'] ?? null) !== $job['lease'] || (int) ($draft['advanced_lease_until'] ?? 0) <= $now) {
            return 'cancelled';
        }
        if ($category === 'configuration' || $category === 'quota') {
            $delay = $category === 'configuration' ? 3600 : 900;
            bazilic_site_editor_write($editor . '/cloud-hold.json', ['category' => $category, 'until' => $now + $delay]);
            $draft['state'] = 'advanced_available';
            unset($draft['advanced_lease'], $draft['advanced_lease_until']);
            bazilic_site_editor_write($path, $draft);
            error_log('BAZILIC AI Gateway temporarily paused: ' . $category);
            return 'paused';
        }

        $requestVersion = hash('sha256', $job['base_version'] . "\n" . $job['request']);
        $previous = ($draft['advanced_cloud_request_version'] ?? null) === $requestVersion
            ? (int) ($draft['advanced_cloud_attempts'] ?? 0) : 0;
        $attempt = $previous + 1;
        if ($attempt >= 3) {
            return 'exhausted';
        }
        $delay = 120 * $attempt;
        $draft['advanced_cloud_request_version'] = $requestVersion;
        $draft['advanced_cloud_attempts'] = $attempt;
        $draft['advanced_lease_until'] = $now + $delay;
        bazilic_site_editor_write($path, $draft);
        bazilic_site_editor_write($editor . '/cloud-hold.json', ['category' => 'transient', 'until' => $now + $delay]);
        return 'retry';
    });
}

function bazilic_site_cloud_worker(string $directory, #[SensitiveParameter] array $config, ?callable $generate = null, ?callable $clock = null): string
{
    $settings = bazilic_site_cloud_settings($directory);
    if ($settings === null || !bazilic_site_editor_advanced_enabled($directory . '/site-editor', $config)) {
        return 'disabled';
    }

    $lockPath = $directory . '/site-editor/.cloud-worker.lock';
    if (is_link($lockPath) || ($lock = fopen($lockPath, 'c')) === false) {
        throw new RuntimeException('Не удалось открыть очередь облачного сборщика.');
    }
    $clock ??= time(...);
    $generate ??= bazilic_site_gateway_generate(...);
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            return 'busy';
        }
        $now = $clock();
        $holdPath = $directory . '/site-editor/cloud-hold.json';
        if (is_link($holdPath)) {
            throw new RuntimeException('Не удалось прочитать состояние облачного сборщика.');
        }
        $hold = bazilic_site_editor_read($holdPath);
        if ((int) ($hold['until'] ?? 0) > $now) {
            return 'paused';
        }
        [$code, $response] = bazilic_site_advanced_api($directory, $config, ['action' => 'claim'], $now);
        if ($code !== 200) {
            throw new RuntimeException('Не удалось получить черновик из очереди.');
        }
        $job = $response['job'];
        if ($job === null) {
            return 'empty';
        }

        $result = null;
        try {
            $result = bazilic_site_cloud_validate($job, $generate($settings, $job), $settings['node_binary']);
        } catch (BazilicSiteGatewayError $error) {
            if (in_array($error->category, ['configuration', 'quota', 'transient'], true)) {
                $decision = bazilic_site_cloud_defer($directory, $config, $job, $clock(), $error->category);
                if ($decision !== 'exhausted') {
                    return $decision;
                }
            }
        }
        $result ??= [
            'status' => 'failed',
            'summary' => 'Облачный сборщик не подготовил подходящую правку. Попробуйте уточнить запрос и отправить его повторно.',
            'edits' => [],
        ];
        [$code, $response] = bazilic_site_advanced_api($directory, $config, [
            'action' => 'submit',
            'id' => $job['id'],
            'lease' => $job['lease'],
            'base_version' => $job['base_version'],
            'result' => $result,
        ], $clock());
        if ($code === 409) {
            return 'cancelled';
        }
        if ($code !== 200 || ($response['accepted'] ?? null) !== true) {
            throw new RuntimeException('Не удалось сохранить результат облачного сборщика.');
        }
        return 'submitted';
    } finally {
        fclose($lock);
    }
}
