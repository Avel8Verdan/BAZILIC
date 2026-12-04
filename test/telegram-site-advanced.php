<?php

declare(strict_types=1);

$source = realpath($argv[1] ?? __DIR__ . '/../dist');
$app = $argv[2] ?? __DIR__ . '/../telegram-bot';
require_once $app . '/site-advanced-worker.php';
require_once $app . '/site-advanced-api.php';

function advancedExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$workspace = sys_get_temp_dir() . '/bazilic-advanced-test-' . bin2hex(random_bytes(8));
$site = $workspace . '/public';
$stage = $workspace . '/stage';
$bot = $workspace . '/bot';
advancedExpect($source !== false && mkdir($site, 0700, true) && mkdir($bot, 0700) && mkdir($stage, 0700), 'A built site is required');

try {
    $input = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($input as $entry) {
        $target = $site . substr($entry->getPathname(), strlen($source));
        if ($entry->isDir()) {
            mkdir($target, 0700);
        } elseif ($entry->isFile() && !$entry->isLink()) {
            copy($entry->getPathname(), $target);
        }
    }
    file_put_contents($stage . '/index.html', 'Existing stage');
    $config = ['admin_chat_id' => '-9001', 'admin_user_id' => '901', 'bot_username' => 'Fixture_Bot'];
    $calls = [];
    $telegram = static function (string $method, array $payload) use (&$calls): array {
        $calls[] = [$method, $payload];
        return ['message_id' => 1000 + count($calls)];
    };
    bazilic_site_editor_worker($bot, $site, $config, $telegram);
    $directory = $bot . '/site-editor';
    bazilic_site_editor_write($directory . '/advanced-enabled.json', ['enabled' => true]);
    $token = bin2hex(random_bytes(32));
    bazilic_site_editor_write($directory . '/advanced-config.json', ['runner_key_hash' => hash('sha256', $token)]);
    $headers = ['HTTPS' => 'on', 'REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'];
    advancedExpect(bazilic_site_advanced_http_status($bot, $headers) === 403, 'Runner requests require an authentication header');
    advancedExpect(bazilic_site_advanced_http_status($bot, $headers + ['HTTP_X_BAZILIC_RUNNER_KEY' => $token]) === 200,
        'Timeweb can pass the dedicated key header');
    $tick = static fn() => bazilic_site_advanced_worker($bot, $site, $stage, $config, $telegram);
    $web = static fn(array $input): array => bazilic_site_advanced_api($bot, $config, $input, time());
    $send = static function (int $id, string $text) use ($bot, $config, $telegram): void {
        advancedExpect(bazilic_site_editor_message($bot, $config, [
            'message_id' => $id, 'text' => $text,
            'from' => ['id' => 901, 'is_bot' => false], 'chat' => ['id' => -9001, 'type' => 'group'],
        ], $telegram), 'The Telegram editor consumes the request');
    };
    $load = static fn(string $id): array => bazilic_site_editor_read($directory . '/drafts/' . $id . '.json');
    $press = static function (array $draft, string $action, int $sender = 901) use ($bot, $config, $telegram): void {
        advancedExpect(bazilic_site_editor_callback($bot, $config, [
            'id' => 'fixture-advanced', 'data' => 'site:' . $draft['id'] . ':' . $action,
            'from' => ['id' => $sender, 'is_bot' => false],
            'message' => ['message_id' => $draft['card_message_id'], 'chat' => ['id' => -9001, 'type' => 'group']],
        ], $telegram), 'The Telegram editor handles callback');
    };
    $before = file_get_contents($site . '/index.html');
    $stageBefore = file_get_contents($stage . '/index.html');
    $send(70, '/site Поставь фото террасы первым в галерее дома 75 м²');
    $photo = $load(substr(hash('sha256', '-9001/70'), 0, 24));
    advancedExpect(in_array($photo['state'], ['draft', 'input'], true) && $photo['kind'] === 'photo' && $photo['target'] === 'house3_photos',
        'A natural request about photo order uses the gallery workflow with confirmation or clarification');
    $send(71, '/site Уточни первый заголовок, добавь слово «приватные».');
    $tick();
    [$accepted, $response] = $web(['action' => 'claim']);
    $job = $response['job'] ?? null;
    advancedExpect($accepted === 200 && is_array($job) && count($job['files']) === 3, 'Runner can claim one candidate and receives the three public files');
    [, $empty] = $web(['action' => 'claim']);
    advancedExpect($empty === ['job' => null], 'An active lease prevents a duplicate generation');
    preg_match('~<h1>([^<]+)</h1>~u', $job['files']['index.html'], $match);
    advancedExpect(isset($match[0]), 'Fixture has editable H1');
    preg_match('~\.site-header\.is-scrolled \.brand-name \{[^\n]+\}~', $job['files']['styles.css'], $style);
    advancedExpect(isset($style[0]), 'Fixture has the compact header styles');
    $submit = ['action' => 'submit', 'id' => $job['id'], 'lease' => $job['lease'], 'base_version' => $job['base_version'], 'result' => [
        'status' => 'ready', 'summary' => 'Уточнил первый заголовок', 'edits' => [[
            'file' => 'index.html', 'find' => $match[0], 'replace' => '<h1>БАЗИЛИК · Приватные дома у Волги</h1>',
        ], [
            'file' => 'styles.css', 'find' => $style[0], 'replace' => '.site-header.is-scrolled .brand-name { font-size: 16px; }',
        ]],
    ]];
    [$accepted] = $web($submit);
    advancedExpect($accepted === 200, 'Proposed edits are accepted');
    $tick();
    $ready = $load($job['id']);
    advancedExpect(($ready['state'] ?? '') === 'advanced_ready', 'A review card is delivered');
    advancedExpect(preg_match('~\Ahttps://staging\.bazilic63\.ru/site-preview/([a-f0-9]{32})/\z~', $ready['preview_url'], $preview) === 1,
        'Preview lives in a per-draft staging directory');
    advancedExpect(str_contains(file_get_contents($stage . '/site-preview/' . $preview[1] . '/index.html'), 'Приватные дома у Волги'), 'Preview contains the change');
    $previewStyles = glob($stage . '/site-preview/' . $preview[1] . '/site-editor-advanced-*.css');
    advancedExpect(count($previewStyles) === 1 && str_contains(file_get_contents($previewStyles[0]), 'font-size: 16px'), 'Preview serves the proposed stylesheet');
    advancedExpect(file_get_contents($site . '/index.html') === $before && file_get_contents($stage . '/index.html') === $stageBefore,
        'Review leaves existing stage and production intact');
    $press($ready, 'approve_advanced', 902);
    advancedExpect($load($job['id'])['state'] === 'advanced_ready', 'Only the operator may approve');
    $press($ready, 'approve_advanced');
    advancedExpect($load($job['id'])['state'] === 'advanced_approved', 'Confirmation queues a publication');
    $tick();
    advancedExpect(str_contains(file_get_contents($site . '/index.html'), 'Приватные дома у Волги'), 'The same reviewed edit is now active');
    advancedExpect(is_file($site . '/' . basename($previewStyles[0])), 'Release activates the immutable stylesheet validated by the preview');
    bazilic_site_editor_worker($bot, $site, $config, $telegram);
    advancedExpect(isset(bazilic_site_editor_read($directory . '/catalog.json')['targets']['hero']), 'The existing text and photo editor survives a freeform release');
    echo "Telegram freeform preview and confirmed release checks passed\n";
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($workspace);
}
