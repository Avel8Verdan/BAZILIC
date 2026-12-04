<?php

declare(strict_types=1);

require_once ($argv[1] ?? __DIR__ . '/../telegram-bot') . '/site-cloud-worker.php';

function cloudExpect(bool $success, string $note): void
{
    if (!$success) {
        throw new RuntimeException($note);
    }
}

$node = realpath($argv[2] ?? trim((string) shell_exec('command -v node')));
cloudExpect($node !== false, 'A Node.js binary is needed for the syntax checks');
$directory = sys_get_temp_dir() . '/bazilic-cloud-test-' . bin2hex(random_bytes(8));
cloudExpect(mkdir($directory, 0700), 'Private fixture directory exists');

try {
    $settings = ['enabled' => true, 'api_key' => 'fixture-key-only', 'model' => 'openai/gpt-4.1-mini', 'node_binary' => $node];
    $config = ['admin_chat_id' => '-9001', 'admin_user_id' => '901'];
    $editor = $directory . '/site-editor';
    cloudExpect(bazilic_site_cloud_worker($directory, $config) === 'disabled', 'Absent config leaves the existing runner in use');
    bazilic_site_editor_lock($directory, static function (string $path): void {
        bazilic_site_editor_write($path . '/advanced-enabled.json', ['enabled' => true]);
    });
    $settingsFile = $editor . '/cloud-config.json';
    bazilic_site_editor_write($settingsFile, ['enabled' => false] + $settings);
    cloudExpect(bazilic_site_cloud_worker($directory, $config) === 'disabled', 'Staged credentials do not start consuming tasks');
    bazilic_site_editor_write($settingsFile, $settings);

    $make = static function (string $id) use ($editor): string {
        $version = str_repeat('a', 64);
        $request = 'В тестовом файле поменяй значение переменной';
        mkdir($editor . '/advanced/' . $id, 0700, true);
        bazilic_site_editor_write($editor . '/advanced/' . $id . '/base.json', [
            'id' => $id, 'base_version' => $version, 'request' => $request,
            'files' => ['index.html' => '<h1>БАЗИЛИК</h1>', 'styles.css' => 'body {}', 'app.js' => 'export const value = 1;'],
        ]);
        $draft = $editor . '/drafts/' . $id . '.json';
        bazilic_site_editor_write($draft, [
            'id' => $id, 'state' => 'advanced_available', 'base_version' => $version, 'request' => $request,
            'chat_id' => '-9001', 'user_id' => '901', 'updated_at' => time(),
        ]);
        return $draft;
    };
    $id = str_repeat('b', 24);
    $draft = $make($id);
    $result = ['status' => 'ready', 'summary' => 'Обновил тестовую переменную', 'edits' => [[
        'file' => 'app.js', 'find' => 'export const value = 1;',
        'replace' => 'export const value = 2; throw new Error("Must never execute during validation");',
    ]]];
    $generate = static function (array $current, array $job) use ($result): array {
        return bazilic_site_gateway_generate($current, $job, static function (string $key, array $payload) use ($result): array {
            cloudExpect($key === 'fixture-key-only' && $payload['model'] === 'openai/gpt-4.1-mini', 'Transport gets only the configured key and model');
            $input = json_decode($payload['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
            cloudExpect(array_keys($input) === ['request', 'files'], 'Transport receives the public files and request without queue or account credentials');
            return ['status' => 200, 'body' => json_encode(['choices' => [['finish_reason' => 'stop',
                'message' => ['content' => json_encode($result, JSON_THROW_ON_ERROR)]]]], JSON_THROW_ON_ERROR)];
        });
    };
    cloudExpect(bazilic_site_cloud_worker($directory, $config, $generate) === 'submitted', 'A checked proposal is delivered via the shared queue');
    cloudExpect(bazilic_site_editor_read($draft)['state'] === 'advanced_candidate', 'Cloud prepares a candidate for the existing review step');
    cloudExpect(bazilic_site_editor_read($editor . '/advanced/' . $id . '/candidate.json')['result'] === $result, 'Candidate preserves the validated edit');

    $draft = $make(str_repeat('c', 24));
    $failure = static fn() => throw new BazilicSiteGatewayError('quota', 402);
    cloudExpect(bazilic_site_cloud_worker($directory, $config, $failure) === 'paused', 'A billing hold pauses cloud requests');
    cloudExpect(bazilic_site_editor_read($draft)['state'] === 'advanced_available', 'Billing hold leaves the task available to the existing runner');
    cloudExpect(bazilic_site_cloud_worker($directory, $config, static fn() => throw new LogicException('Must not call provider')) === 'paused',
        'Scheduled retries respect the billing hold');
    echo "Cloud runner and AI Gateway contract checks passed\n";
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($directory);
}
