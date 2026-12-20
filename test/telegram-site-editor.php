<?php

declare(strict_types=1);

$source = realpath($argv[1] ?? __DIR__ . '/../dist');
$botApp = $argv[2] ?? __DIR__ . '/../telegram-bot';
require_once $botApp . '/site-editor-worker.php';
require_once $botApp . '/runtime.php';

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
    foreach ([...bazilicSiteEditorFiles($source), 'styles.css'] as $path) {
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
    $press = static function (array $record, string $action, int $sender = 901, ?array $cfg = null) use ($bot, $config, $telegram): void {
        editorialExpect(bazilic_site_editor_callback($bot, $cfg ?? $config, [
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

    $cfgDir = $fixture . '/cfg';
    mkdir($cfgDir, 0700);
    $writeCfg = static function (array $overrides) use ($cfgDir): void {
        $base = [
            'token' => '123456:ABCDEFGHIJabcdefghij',
            'webhook_secret' => str_repeat('s', 32),
            'admin_chat_id' => '-9001',
            'admin_user_id' => '901',
            'admin_user_ids' => [],
        ];
        file_put_contents($cfgDir . '/config.php', "<?php\nreturn " . var_export(array_replace($base, $overrides), true) . ";\n");
    };
    $writeCfg(['admin_user_id' => '', 'admin_user_ids' => [902, '903', 902]]);
    $loadedCfg = bazilic_telegram_config($cfgDir);
    editorialExpect($loadedCfg['admin_user_id'] === '902' && $loadedCfg['admin_user_ids'] === ['902', '903'],
        'Config normalizes admin_user_ids and sets primary admin_user_id');
    $writeCfg(['admin_user_id' => '901', 'admin_user_ids' => ['902', '901']]);
    $loadedCfg = bazilic_telegram_config($cfgDir);
    editorialExpect($loadedCfg['admin_user_id'] === '901' && $loadedCfg['admin_user_ids'] === ['901', '902'],
        'Config deduplicates admin_user_id and admin_user_ids');
    $writeCfg(['admin_user_id' => '901', 'admin_user_ids' => ['902', '-5']]);
    $invalidRejected = false;
    try {
        bazilic_telegram_config($cfgDir);
    } catch (RuntimeException) {
        $invalidRejected = true;
    }
    editorialExpect($invalidRejected, 'Config rejects invalid admin_user_ids entries');
    $writeCfg(['admin_chat_id' => '', 'admin_user_id' => '', 'admin_user_ids' => []]);
    $pairCfg = bazilic_telegram_config($cfgDir, false);
    editorialExpect($pairCfg['admin_user_id'] === null && $pairCfg['admin_user_ids'] === [],
        'Config allows empty operator list during pairing');

    editorialExpect(!bazilic_site_editor_advanced_enabled($editor, $config), 'Advanced mode is off without flag or file');
    $advancedConfig = $config + ['site_editor_advanced_enabled' => true];
    editorialExpect(bazilic_site_editor_advanced_enabled($editor, $advancedConfig), 'Config flag enables advanced /site mode without file');
    $menuDraft = null;
    $callsBeforeMenu = count($calls);
    editorialExpect(bazilic_site_editor_message($bot, $advancedConfig, $message(75, '/site', 901), $telegram), 'Advanced /site menu opens via config flag');
    foreach (array_slice($calls, $callsBeforeMenu) as [$method, $payload]) {
        if ($method === 'sendMessage') {
            $menuDraft = $payload['reply_markup']['inline_keyboard'] ?? [];
        }
    }
    $menuCallbacks = array_column(array_merge(...$menuDraft), 'callback_data');
    editorialExpect(in_array('site:' . substr(hash('sha256', '-9001/75'), 0, 24) . ':kind_advanced', $menuCallbacks, true),
        'Advanced button appears when site_editor_advanced_enabled is true');

    $multiConfig = $config + ['admin_user_ids' => ['901', '902'], 'site_editor_advanced_enabled' => true];
    editorialExpect(!bazilic_site_editor_message($bot, $multiConfig, $message(76, '/site', 903), $telegram),
        'Unlisted third user remains rejected when admin_user_ids is set');
    editorialExpect(bazilic_site_editor_message($bot, $multiConfig, $message(77, '/site about 1 → Территория с двумя операторами', 902), $telegram),
        'Secondary operator in admin_user_ids can submit /site edits');
    $secondDraft = bazilic_site_editor_read($editor . '/drafts/' . substr(hash('sha256', '-9001/77'), 0, 24) . '.json');
    $press($secondDraft, 'publish', 902, $multiConfig);
    bazilic_site_editor_worker($bot, $site, $multiConfig, $telegram);
    editorialExpect($load($secondDraft)['state'] === 'published' && str_contains(file_get_contents($site . '/index.html'), 'Территория с двумя операторами'),
        'Worker publishes drafts created by a secondary operator');

    editorialExpect(bazilic_site_editor_message($bot, $multiConfig, $message(78, '/site', 902), $telegram),
        'Secondary operator opens advanced /site menu');
    $advId = substr(hash('sha256', '-9001/78'), 0, 24);
    $advDraft = bazilic_site_editor_read($editor . '/drafts/' . $advId . '.json');
    editorialExpect(bazilic_site_editor_callback($bot, $multiConfig, [
        'id' => 'fixture-query-adv', 'data' => 'site:' . $advId . ':kind_advanced',
        'from' => ['id' => 902, 'is_bot' => false],
        'message' => ['message_id' => $advDraft['card_message_id'], 'chat' => ['id' => -9001, 'type' => 'group']],
    ], $telegram), 'Secondary operator enters advanced_input state');
    $advDraft = bazilic_site_editor_read($editor . '/drafts/' . $advId . '.json');
    editorialExpect(bazilic_site_editor_message($bot, $multiConfig, [
        'message_id' => 79,
        'caption' => 'Сделай подзаголовок компактнее',
        'photo' => [['file_id' => 'photo-file-id-123456', 'file_size' => 2048]],
        'chat' => ['id' => -9001, 'type' => 'group'],
        'from' => ['id' => 902, 'is_bot' => false],
        'reply_to_message' => ['message_id' => $advDraft['card_message_id'], 'from' => ['is_bot' => true]],
    ], $telegram), 'Caption reply without text is accepted in advanced_input');
    $advDraft = bazilic_site_editor_read($editor . '/drafts/' . $advId . '.json');
    editorialExpect(($advDraft['state'] ?? null) === 'advanced_queued' && ($advDraft['request'] ?? null) === 'Сделай подзаголовок компактнее',
        'Caption on advanced_input queues the request');
    $advDraft['question'] = 'Уточните размер шрифта';
    bazilic_site_editor_advanced_question($telegram, $advDraft);
    bazilic_site_editor_save_draft($editor, $advDraft);
    $advDraft = bazilic_site_editor_read($editor . '/drafts/' . $advId . '.json');
    editorialExpect(bazilic_site_editor_message($bot, $multiConfig, [
        'message_id' => 80,
        'caption' => '15 пикселей',
        'photo' => [['file_id' => 'photo-file-id-654321', 'file_size' => 2048]],
        'chat' => ['id' => -9001, 'type' => 'group'],
        'from' => ['id' => 902, 'is_bot' => false],
        'reply_to_message' => ['message_id' => $advDraft['card_message_id'], 'from' => ['is_bot' => true]],
    ], $telegram), 'Caption reply without text is accepted in advanced_question');
    $advDraft = bazilic_site_editor_read($editor . '/drafts/' . $advId . '.json');
    editorialExpect(($advDraft['state'] ?? null) === 'advanced_queued' && str_contains($advDraft['request'], '15 пикселей'),
        'Caption on advanced_question appends clarification and queues');

    $cliRoot = $fixture . '/cli';
    $cliSite = $cliRoot . '/public_html';
    $cliStage = $cliRoot . '/bazilic-staging/public_html';
    $cliBot = $cliRoot . '/bazilic-telegram/.bazilic-telegram';
    $cliApp = $cliBot . '/app';
    mkdir($cliSite, 0700, true);
    mkdir($cliStage, 0700, true);
    mkdir($cliApp, 0700, true);
    foreach ([...bazilicSiteEditorFiles($source), 'styles.css'] as $path) {
        $target = $cliSite . '/' . $path;
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0700, true);
        }
        copy($source . '/' . $path, $target);
    }
    copy($cliSite . '/index.html', $cliStage . '/index.html');
    foreach (glob($botApp . '/*.php') ?: [] as $phpFile) {
        copy($phpFile, $cliApp . '/' . basename($phpFile));
    }
    copy(is_file($botApp . '/leads.php') ? $botApp . '/leads.php' : __DIR__ . '/../staging/server/leads.php', $cliApp . '/leads.php');
    file_put_contents($cliBot . '/config.php', "<?php\nreturn " . var_export([
        'token' => '123456:ABCDEFGHIJabcdefghij',
        'webhook_secret' => str_repeat('s', 32),
        'admin_chat_id' => '-9001',
        'admin_user_id' => '901',
        'admin_user_ids' => ['901', '902'],
        'site_editor_advanced_enabled' => true,
    ], true) . ";\n");
    $cliState = $fixture . '/cli-curl-state.json';
    $cliLog = $fixture . '/cli-curl-log.jsonl';
    file_put_contents($cliState, '{}');
    file_put_contents($cliLog, '');
    $cliPrepend = $fixture . '/cli-curl.php';
    file_put_contents($cliPrepend, <<<'PHP'
<?php
function curl_init($url) { return (object) ['url' => $url]; }
function curl_setopt_array($handle, $options) { $handle->options = $options; return true; }
function curl_exec($handle) {
    $method = basename((string) parse_url($handle->url, PHP_URL_PATH));
    $payload = json_decode((string) ($handle->options[CURLOPT_POSTFIELDS] ?? '{}'), true) ?: [];
    file_put_contents(getenv('BAZILIC_CLI_LOG'), json_encode(['method' => $method, 'payload' => $payload]) . "\n", FILE_APPEND);
    $statePath = getenv('BAZILIC_CLI_STATE');
    $state = json_decode((string) file_get_contents($statePath), true) ?: [];
    $handle->status = 200;
    if ($method === 'getChat') {
        return json_encode(['ok' => true, 'result' => ['id' => -9001, 'type' => 'supergroup']]);
    }
    if ($method === 'getChatMember') {
        return json_encode(['ok' => true, 'result' => ['status' => 'administrator']]);
    }
    if ($method === 'setMyCommands') {
        $key = json_encode([$payload['scope'] ?? [], $payload['language_code'] ?? '']);
        $state[$key] = $payload['commands'] ?? [];
        file_put_contents($statePath, json_encode($state));
        return json_encode(['ok' => true, 'result' => true]);
    }
    if ($method === 'getMyCommands') {
        $key = json_encode([$payload['scope'] ?? [], $payload['language_code'] ?? '']);
        return json_encode(['ok' => true, 'result' => $state[$key] ?? []]);
    }
    return json_encode(['ok' => true, 'result' => true]);
}
function curl_getinfo($handle, $option) { return $handle->status ?? 200; }
PHP
    );
    $runManage = static function (string $subcommand) use ($cliApp, $cliPrepend, $cliState, $cliLog): void {
        $cmd = sprintf(
            'BAZILIC_CLI_STATE=%s BAZILIC_CLI_LOG=%s %s -d disable_functions=curl_init,curl_setopt_array,curl_exec,curl_getinfo -d auto_prepend_file=%s %s %s',
            escapeshellarg($cliState),
            escapeshellarg($cliLog),
            escapeshellarg(PHP_BINARY),
            escapeshellarg($cliPrepend),
            escapeshellarg($cliApp . '/manage.php'),
            escapeshellarg($subcommand),
        );
        exec($cmd, $output, $code);
        editorialExpect($code === 0, "manage.php $subcommand exited with $code: " . implode("\n", $output));
    };
    $runManage('site-editor-register');
    $registeredUsers = [];
    foreach (file($cliLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $entry = json_decode($line, true);
        if (($entry['method'] ?? null) === 'setMyCommands') {
            $registeredUsers[] = $entry['payload']['scope']['user_id'] ?? null;
        }
    }
    sort($registeredUsers);
    editorialExpect($registeredUsers === [901, 901, 902, 902], 'manage.php site-editor-register registers /site for all admin_user_ids');

    $cliVersion = bazilic_site_editor_version(bazilic_site_editor_snapshot(realpath($cliSite)));
    $cliDraftId = str_repeat('1', 24);
    bazilic_site_editor_lock($cliBot, static function (string $dir) use ($cliDraftId, $cliVersion): void {
        bazilic_site_editor_write($dir . '/drafts/' . $cliDraftId . '.json', [
            'id' => $cliDraftId,
            'chat_id' => '-9001',
            'user_id' => '902',
            'thread_id' => 0,
            'state' => 'advanced_queued',
            'base_version' => $cliVersion,
            'request' => 'Проверка запуска advanced worker через manage.php retry',
            'source_message_id' => 50,
            'card_message_id' => 51,
            'updated_at' => time(),
        ]);
    });
    $runManage('retry');
    $cliDraftAfter = bazilic_site_editor_read($cliBot . '/site-editor/drafts/' . $cliDraftId . '.json');
    editorialExpect(($cliDraftAfter['state'] ?? null) === 'advanced_available',
        'manage.php retry runs advanced worker via config flag without advanced-enabled.json');

    echo "Telegram site editor smoke checks passed\n";
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($fixture);
}
