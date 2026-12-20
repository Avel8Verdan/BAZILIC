<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/runtime.php';

$command = $argv[1] ?? '';
$directory = dirname(__DIR__);
umask(0077);

function bazilic_site_editor_cli(string $directory, array $config): void
{
    require_once __DIR__ . '/site-editor-worker.php';
    $botRoot = realpath($directory);
    $siteRoot = $botRoot === false ? false : realpath(dirname($botRoot, 2) . '/public_html');
    if ($siteRoot === false || !is_file($siteRoot . '/index.html')) {
        throw new RuntimeException('Не найден каталог сайта для редактора.');
    }
    bazilic_site_editor_worker($directory, $siteRoot, $config,
        static fn(string $method, array $payload): array => bazilic_telegram_control($config, $method, $payload));
}

function bazilic_site_advanced_cli(string $directory, array $config): void
{
    require_once __DIR__ . '/site-advanced-worker.php';
    $botRoot = realpath($directory);
    $hostingRoot = $botRoot === false ? '' : dirname($botRoot, 2);
    if ($hostingRoot === '' || !is_file($hostingRoot . '/public_html/index.html')
        || !is_file($hostingRoot . '/bazilic-staging/public_html/index.html')) {
        throw new RuntimeException('Не найдены боевой и тестовый каталоги сайта.');
    }
    bazilic_site_advanced_worker($directory, $hostingRoot . '/public_html',
        $hostingRoot . '/bazilic-staging/public_html', $config,
        static fn(string $method, array $payload): array => bazilic_telegram_control($config, $method, $payload));
}

function bazilic_site_cloud_cli(string $directory, array $config): string
{
    require_once __DIR__ . '/site-cloud-worker.php';
    return bazilic_site_cloud_worker($directory, $config);
}

function bazilic_site_cloud_configure(string $directory, string $model): void
{
    require_once __DIR__ . '/site-cloud-worker.php';
    $root = realpath($directory);
    $node = $root === false ? '' : dirname($root, 2) . '/.bazilic-node/node';
    if (realpath($node) !== $node || !is_executable($node)
        || !bazilic_site_cloud_js_check($node, 'export const ready = true;')) {
        throw new RuntimeException('Проверка Node.js на хостинге не прошла.');
    }
    if (preg_match('~\A[A-Za-z0-9][A-Za-z0-9_.:/-]{0,119}\z~', $model) !== 1) {
        throw new RuntimeException('Укажите идентификатор модели из AI Gateway.');
    }
    $input = stream_get_contents(STDIN, 514);
    $key = is_string($input) ? rtrim($input, "\r\n") : '';
    if (preg_match('/\A[\x21-\x7E]{8,512}\z/', $key) !== 1) {
        throw new RuntimeException('Передайте ключ AI Gateway через стандартный ввод.');
    }
    bazilic_site_editor_lock($directory, static function (string $editor) use ($model, $node, $key): void {
        bazilic_site_editor_write($editor . '/cloud-config.json', [
            'enabled' => false, 'api_key' => $key, 'model' => $model, 'node_binary' => $node,
        ]);
    });
    echo "Ключ сохранён в закрытом файле. Облачный сборщик ждёт проверки.\n";
}

function bazilic_site_cloud_enable(string $directory): void
{
    require_once __DIR__ . '/site-cloud-worker.php';
    $settings = bazilic_site_cloud_settings($directory, true);
    if ($settings === null) {
        throw new RuntimeException('Сначала сохраните ключ AI Gateway.');
    }
    $job = [
        'request' => 'В тестовом файле index.html замени заголовок «Проба» на «Проверка».',
        'files' => ['index.html' => '<h1>Проба</h1>', 'styles.css' => 'body {}', 'app.js' => 'export {};'],
    ];
    $proposal = bazilic_site_cloud_validate($job, bazilic_site_gateway_generate($settings, $job), $settings['node_binary']);
    if (($proposal['status'] ?? null) !== 'ready' || count($proposal['edits']) !== 1
        || ($edit = $proposal['edits'][0])['file'] !== 'index.html'
        || str_replace($edit['find'], $edit['replace'], $job['files']['index.html']) !== '<h1>Проверка</h1>') {
        throw new RuntimeException('AI Gateway не прошёл проверку тестовой правки.');
    }
    bazilic_site_editor_lock($directory, static function (string $editor) use ($directory, $settings): void {
        if (bazilic_site_cloud_settings($directory, true) !== $settings) {
            throw new RuntimeException('Настройки сборщика изменились во время проверки.');
        }
        bazilic_site_editor_write($editor . '/cloud-hold.json', ['until' => 0]);
        bazilic_site_editor_write($editor . '/cloud-config.json', ['enabled' => true] + $settings);
    });
    echo "AI Gateway проверен. Серверный сборщик включён.\n";
}

function bazilic_site_editor_register_command(array $config): void
{
    $chatId = $config['admin_chat_id'];
    $group = bazilic_telegram_control($config, 'getChat', ['chat_id' => $chatId]);
    if (!in_array($group['type'] ?? '', ['group', 'supergroup'], true)
        || bazilic_telegram_id($group['id'] ?? null) !== $chatId) {
        throw new RuntimeException('Редактор можно зарегистрировать только в привязанной группе.');
    }
    $adminIds = bazilic_telegram_admin_ids($config);
    if ($adminIds === [] && isset($config['admin_user_id']) && $config['admin_user_id'] !== '') {
        $adminIds = [(string) $config['admin_user_id']];
    }
    foreach ($adminIds as $adminId) {
        $scope = ['type' => 'chat_member', 'chat_id' => $chatId, 'user_id' => (int) $adminId];
        $member = bazilic_telegram_control($config, 'getChatMember', [
            'chat_id' => $chatId, 'user_id' => (int) $adminId,
        ]);
        $fallback = [['type' => 'chat', 'chat_id' => $chatId], ['type' => 'all_group_chats'], ['type' => 'default']];
        if (in_array($member['status'] ?? '', ['creator', 'administrator'], true)) {
            array_unshift($fallback, ['type' => 'chat_administrators', 'chat_id' => $chatId], ['type' => 'all_chat_administrators']);
        }
        foreach (['', 'ru'] as $language) {
            $arguments = ['scope' => $scope];
            if ($language !== '') {
                $arguments['language_code'] = $language;
            }
            $commands = bazilic_telegram_control($config, 'getMyCommands', $arguments);
            foreach ($fallback as $otherScope) {
                if ($commands !== []) {
                    break;
                }
                $commands = bazilic_telegram_control($config, 'getMyCommands', array_replace($arguments, ['scope' => $otherScope]));
            }
            $commands = array_values(array_filter($commands, static fn(array $item): bool => ($item['command'] ?? '') !== 'site'));
            $commands[] = ['command' => 'site', 'description' => 'Редактировать сайт БАЗИЛИК'];
            bazilic_telegram_control($config, 'setMyCommands', $arguments + ['commands' => $commands]);
            if (bazilic_telegram_control($config, 'getMyCommands', $arguments) !== $commands) {
                throw new RuntimeException('Telegram не подтвердил список команд редактора.');
            }
        }
    }
    echo "Команда /site доступна оператору в рабочей группе.\n";
}

try {
    $config = bazilic_telegram_config($directory, $command !== 'pair');
    switch ($command) {
        case 'pair':
            $code = $argv[2] ?? '';
            if (!preg_match('/\A[0-9a-f]{16}\z/i', $code)) {
                throw new RuntimeException('Передайте 16 символов из openssl rand -hex 8.');
            }
            $bot = bazilic_telegram_control($config, 'getMe');
            $username = $bot['username'] ?? '';
            if (!preg_match('/\A[A-Za-z0-9_]{5,32}\z/', $username)
                || strcasecmp($username, (string) ($config['bot_username'] ?? '')) !== 0) {
                throw new RuntimeException('This token belongs to another bot');
            }
            $hook = bazilic_telegram_control($config, 'getWebhookInfo');
            if (!empty($hook['url'])) {
                throw new RuntimeException('У бота уже настроен вебхук. Текущая интеграция сохранена.');
            }
            $updates = bazilic_telegram_control($config, 'getUpdates', ['limit' => 100, 'timeout' => 0]);
            $matches = bazilic_telegram_group_pair($updates, $username, $code, time());
            if (count($matches) !== 1) {
                throw new RuntimeException('Нужна одна свежая команда от оператора: /pair@' . $username . ' КОД');
            }
            $match = $matches[0];
            printf("Проверьте группу и отправителя перед внесением ID.\nГруппа: %s\nОтправитель: %s\nadmin_chat_id = %s\nadmin_user_id = %s\n",
                $match['title'], $match['sender'], $match['chat_id'], $match['user_id']);
            break;
        case 'retry':
            try {
                $db = bazilic_telegram_open($directory);
                bazilic_telegram_outbox_flush($db, $directory, static fn(string $chat, int $topic, string $message) =>
                    bazilic_telegram_api_send($config['token'], $chat, $topic, $message), 20, $config['admin_chat_id'] ?? null);
                bazilic_telegram_prune($db, time());
            } finally {
                try {
                    require_once __DIR__ . '/booking-service.php';
                    if (is_file($directory . '/' . BAZILIC_SITE_BOOKING_DATABASE)) {
                        $bookings = bazilic_site_booking_db($directory);
                        bazilic_site_booking_flush($bookings, $directory, $config);
                        bazilic_booking_refresh_actions($bookings, $config,
                            static fn(string $method, array $payload): array => bazilic_telegram_control($config, $method, $payload));
                        bazilic_prune_leads($bookings, time());
                    }
                } finally {
                    try {
                        if (is_file($directory . '/site-editor/catalog.json')) {
                            bazilic_site_editor_cli($directory, $config);
                        }
                    } finally {
                        if (is_file(__DIR__ . '/site-editor.php')) {
                            require_once __DIR__ . '/site-editor.php';
                            if (bazilic_site_editor_advanced_enabled($directory . '/site-editor', $config)) {
                                bazilic_site_advanced_cli($directory, $config);
                                if (is_file($directory . '/site-editor/cloud-config.json')
                                    && bazilic_site_cloud_cli($directory, $config) === 'submitted') {
                                    bazilic_site_advanced_cli($directory, $config);
                                }
                            }
                        }
                    }
                }
            }
            break;
        case 'site-editor':
            bazilic_site_editor_cli($directory, $config);
            break;
        case 'site-editor-register':
            bazilic_site_editor_register_command($config);
            break;
        case 'site-advanced':
            bazilic_site_advanced_cli($directory, $config);
            break;
        case 'site-cloud':
            printf("Состояние облачного сборщика: %s\n", bazilic_site_cloud_cli($directory, $config));
            break;
        case 'site-cloud-configure':
            bazilic_site_cloud_configure($directory, $argv[2] ?? '');
            break;
        case 'site-cloud-enable':
            bazilic_site_cloud_enable($directory);
            break;
        case 'booking-status':
            require_once __DIR__ . '/booking-service.php';
            $id = $argv[2] ?? '';
            if (!bazilic_lead_request_id($id)
                && filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new RuntimeException('Укажите UUID заявки или ID сообщения Telegram.');
            }
            $result = is_file($directory . '/' . BAZILIC_SITE_BOOKING_DATABASE)
                ? bazilic_site_booking_status(bazilic_site_booking_db($directory), $id, bazilic_site_booking_group($config))
                : null;
            echo json_encode($result ?? ['status' => 'not_found'], JSON_THROW_ON_ERROR) . "\n";
            exit($result === null ? 3 : 0);
        case 'booking-refresh-existing':
            require_once __DIR__ . '/booking-service.php';
            $bookings = bazilic_site_booking_db($directory);
            $scheduled = bazilic_booking_backfill_actions($bookings);
            bazilic_booking_refresh_actions($bookings, $config,
                static fn(string $method, array $payload): array => bazilic_telegram_control($config, $method, $payload));
            printf("Карточек поставлено на обновление: %d\n", $scheduled);
            break;
        case 'status':
            $bot = bazilic_telegram_control($config, 'getMe');
            $hook = bazilic_telegram_control($config, 'getWebhookInfo');
            $rightUrl = ($hook['url'] ?? '') === ($config['webhook_url'] ?? null);
            printf("Бот @%s\nВебхук: %s\nВ очереди Telegram: %d\nБыла ошибка доставки вебхука: %s\nPrivacy Mode: %s\n",
                $bot['username'] ?? '—', $rightUrl ? 'назначен' : 'не совпадает с настройкой',
                (int) ($hook['pending_update_count'] ?? 0), isset($hook['last_error_date']) ? 'да' : 'нет',
                !empty($bot['can_read_all_group_messages']) ? 'выключен' : 'включён');
            break;
        case 'register':
            $url = $config['webhook_url'] ?? '';
            if (!is_string($url) || !preg_match('~\Ahttps://(?:telegram\.)?bazilic63\.ru/[A-Za-z0-9_/-]*webhook\.php\z~', $url)) {
                throw new RuntimeException('Invalid HTTPS webhook URL');
            }
            $bot = bazilic_telegram_control($config, 'getMe');
            if (($bot['username'] ?? null) !== ($config['bot_username'] ?? null)) {
                throw new RuntimeException('This token belongs to another bot');
            }
            $hook = bazilic_telegram_control($config, 'getWebhookInfo');
            if (!empty($hook['url']) && $hook['url'] !== $url) {
                throw new RuntimeException('This bot already has a different webhook');
            }
            if ($config['channel_dm_chat_id'] !== null) {
                $direct = bazilic_telegram_control($config, 'getChat', ['chat_id' => $config['channel_dm_chat_id']]);
                if (bazilic_telegram_id($direct['parent_chat']['id'] ?? null) !== $config['channel_id']) {
                    throw new RuntimeException('Direct-message chat does not belong to the configured channel');
                }
            }
            bazilic_telegram_control($config, 'setWebhook', [
                'url' => $url, 'secret_token' => $config['webhook_secret'],
                'allowed_updates' => ['message', 'callback_query'], 'max_connections' => 8,
            ]);
            printf("Вебхук назначен для @%s.\n", $bot['username']);
            break;
        default:
            fwrite(STDERR, "Команды: pair КОД, status, register, retry, booking-status ID, booking-refresh-existing, site-editor, site-editor-register, site-advanced, site-cloud, site-cloud-configure МОДЕЛЬ, site-cloud-enable.\n");
            exit(2);
    }
} catch (Throwable $exception) {
    $message = $exception instanceof RuntimeException && !$exception instanceof PDOException
        ? $exception->getMessage() : 'Telegram service failed';
    fwrite(STDERR, $message . "\n");
    exit(1);
}
