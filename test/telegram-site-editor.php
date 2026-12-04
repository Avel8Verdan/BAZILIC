<?php

declare(strict_types=1);

$source = realpath($argv[1] ?? __DIR__ . '/../dist');
require_once ($argv[2] ?? __DIR__ . '/../telegram-bot') . '/site-editor-worker.php';

function editorialExpect(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

$fixture = sys_get_temp_dir() . '/bazilic-site-editor-' . bin2hex(random_bytes(8));
$site = $fixture . '/public';
$bot = $fixture . '/bot';
editorialExpect($source !== false && mkdir($site, 0700, true) && mkdir($bot, 0700), 'Fixture needs a production build');

try {
    foreach (bazilicSiteEditorFiles($source) as $path) {
        $target = $site . '/' . $path;
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0700, true);
        }
        copy($source . '/' . $path, $target);
    }
    $config = ['admin_chat_id' => '-9001', 'admin_user_id' => '901', 'bot_username' => 'Fixture_Bot'];
    $editor = $bot . '/site-editor';
    $calls = [];
    $telegram = static function (string $method, array $payload) use (&$calls): array {
        $calls[] = [$method, $payload];
        return ['message_id' => 1000 + count($calls)];
    };
    $tick = static fn() => bazilic_site_editor_worker($bot, $site, $config, $telegram);
    $message = static fn(int $id, string $text, int $sender = 901, int $chat = -9001): array => [
        'message_id' => $id, 'text' => $text, 'chat' => ['id' => $chat, 'type' => 'group'],
        'from' => ['id' => $sender, 'is_bot' => false],
    ];
    $draft = static function (int $id, string $text) use ($message, $config, $telegram, $bot, $editor): array {
        editorialExpect(bazilic_site_editor_message($bot, $config, $message($id, $text), $telegram), 'The editor consumes /site');
        $records = array_map('bazilic_site_editor_read', glob($editor . '/drafts/*.json') ?: []);
        foreach ($records as $record) {
            if (($record['source_message_id'] ?? null) === $id) {
                return $record;
            }
        }
        throw new RuntimeException('The editor did not save the draft');
    };
    $press = static function (array $record, string $action, int $sender = 901) use ($bot, $config, $telegram): void {
        editorialExpect(bazilic_site_editor_callback($bot, $config, [
            'id' => 'fixture-query', 'data' => 'site:' . $record['id'] . ':' . $action,
            'from' => ['id' => $sender, 'is_bot' => false],
            'message' => ['message_id' => $record['card_message_id'], 'chat' => ['id' => -9001, 'type' => 'group']],
        ], $telegram), 'Editor callback is handled');
    };
    $load = static fn(array $record): array => bazilic_site_editor_read($editor . '/drafts/' . $record['id'] . '.json');

    $tick();
    editorialExpect(!bazilic_site_editor_message($bot, $config, $message(70, '/site', 902), $telegram), 'Only the configured operator may use the editor');
    editorialExpect(!bazilic_site_editor_message($bot, $config, $message(70, '/site', 901, -9002), $telegram), 'The editor only runs in the configured group');
    $initial = file_get_contents($site . '/index.html');
    $cancelled = $draft(71, '/site hero 1 → Пробный заголовок');
    $press($cancelled, 'preview');
    $press($cancelled, 'publish', 902);
    editorialExpect($load($cancelled)['state'] === 'draft', 'Preview and unauthorised publish leave the draft intact');
    $press($cancelled, 'cancel');
    $tick();
    editorialExpect($load($cancelled)['state'] === 'cancelled' && file_get_contents($site . '/index.html') === $initial,
        'Cancelled drafts do not touch the site');

    $text = $draft(72, '/site@Fixture_Bot hero 1 → БАЗИЛИК · Чай & кофе');
    $stale = $draft(73, '/site about 1 → Устаревшая версия');
    editorialExpect(str_contains($text['preview'], 'Было') && str_contains($text['preview'], 'Будет'), 'Text draft contains the real before and after');
    $press($text, 'publish');
    $press($text, 'publish');
    $press($stale, 'publish');
    editorialExpect($load($text)['state'] === 'queued' && file_get_contents($site . '/index.html') === $initial,
        'Approval queues the publication for CLI');
    $tick();
    $tick();
    $new = file_get_contents($site . '/index.html');
    editorialExpect(str_contains($new, 'БАЗИЛИК · Чай &amp; кофе') && str_contains($new, 'id="bookingForm"'), 'Publishing escapes text and preserves the booking form');
    editorialExpect($load($text)['state'] === 'published' && $load($stale)['state'] === 'conflict', 'A newer publication prevents stale patches');
    [, $historyCount] = bazilic_site_editor_git($editor . '/history', ['rev-list', '--count', 'HEAD']);
    editorialExpect($historyCount === '2', 'Duplicate callbacks produce one commit after the baseline');

    $catalog = bazilic_site_editor_read($editor . '/catalog.json');
    $previousPhotos = $catalog['targets']['house3_photos']['items'];
    $photo = $draft(74, '/site фото 75 переместить 2 | 1');
    $press($photo, 'publish');
    $tick();
    $actual = bazilic_site_editor_read($editor . '/catalog.json')['targets']['house3_photos']['items'];
    editorialExpect($load($photo)['state'] === 'published' && $actual[0]['src'] === $previousPhotos[1]['src'], 'Photo order updates the active release');
    foreach (bazilicSiteEditorFiles($site) as $path) {
        editorialExpect(is_file($site . '/' . $path), 'Every entry point of the published release exists');
    }
    echo "Telegram site editor smoke checks passed\n";
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($fixture);
}
