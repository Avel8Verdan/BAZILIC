<?php

declare(strict_types=1);

require_once __DIR__ . '/service.php';
require_once __DIR__ . '/transport.php';

function bazilic_telegram_config(string $directory, bool $requireOperator = true): array
{
    if (!is_dir($directory) || !is_readable($directory . '/config.php')) {
        throw new RuntimeException('Telegram configuration is missing');
    }
    $config = require $directory . '/config.php';
    if (!is_array($config)) {
        throw new RuntimeException('Telegram configuration must return an array');
    }
    $token = $config['token'] ?? '';
    $secret = $config['webhook_secret'] ?? '';
    $adminChat = bazilic_telegram_id($config['admin_chat_id'] ?? null);
    $rawAdminUser = $config['admin_user_id'] ?? null;
    $adminUser = bazilic_telegram_id($rawAdminUser, true);
    $invalidAdminUser = $rawAdminUser !== null && $rawAdminUser !== '' && $adminUser === null;
    $rawAdminUsers = $config['admin_user_ids'] ?? [];
    $adminUsers = $adminUser !== null ? [$adminUser] : [];
    $invalidAdminUsers = !is_array($rawAdminUsers);
    if (!$invalidAdminUsers) {
        foreach ($rawAdminUsers as $candidate) {
            $normalized = bazilic_telegram_id($candidate, true);
            if ($normalized === null) {
                $invalidAdminUsers = true;
                break;
            }
            $adminUsers[] = $normalized;
        }
    }
    $adminUsers = array_values(array_unique($adminUsers, SORT_STRING));
    $adminUser = $adminUsers[0] ?? null;
    $channelId = bazilic_telegram_id($config['channel_id'] ?? null);
    $directChat = bazilic_telegram_id($config['channel_dm_chat_id'] ?? null);
    if (!is_string($token) || !preg_match('/\A[1-9]\d{5,19}:[A-Za-z0-9_-]{10,100}\z/', $token)
        || !is_string($secret) || !preg_match('/\A[A-Za-z0-9_-]{32,256}\z/', $secret)
        || $invalidAdminUser || $invalidAdminUsers
        || ($requireOperator && (!$adminChat || !$adminUser))
        || (($config['channel_id'] ?? null) !== null && !$channelId)
        || (($config['channel_dm_chat_id'] ?? null) !== null && !$directChat)
        || ($directChat !== null && ($channelId === null || $directChat === $adminChat))) {
        throw new RuntimeException('Telegram configuration is incomplete');
    }
    if (!extension_loaded('curl') || !extension_loaded('pdo_sqlite') || !extension_loaded('mbstring')) {
        throw new RuntimeException('Telegram requires PHP cURL, PDO SQLite and mbstring');
    }
    return array_replace($config, [
        'token' => $token,
        'webhook_secret' => $secret,
        'admin_chat_id' => $adminChat,
        'admin_user_id' => $adminUser,
        'admin_user_ids' => $adminUsers,
        'channel_id' => $channelId,
        'channel_dm_chat_id' => $directChat,
    ]);
}

/** Find only the explicitly addressed pairing message. */
function bazilic_telegram_group_pair(array $updates, string $username, string $code, int $now): array
{
    $pattern = '/\A\/pair@' . preg_quote($username, '/') . '[ \t]+' . preg_quote($code, '/') . '\z/i';
    $matches = [];
    foreach ($updates as $update) {
        $message = $update['message'] ?? [];
        $seenAt = $message['date'] ?? null;
        $chat = $message['chat'] ?? [];
        $sender = $message['from'] ?? [];
        $text = $message['text'] ?? '';
        if (!is_string($text) || !preg_match($pattern, $text)
            || !is_int($seenAt) || $seenAt < $now - 600 || $seenAt > $now + 5
            || isset($message['sender_chat']) || ($sender['is_bot'] ?? false)
            || !in_array($chat['type'] ?? '', ['group', 'supergroup'], true)) {
            continue;
        }
        $chatId = bazilic_telegram_id($chat['id'] ?? null);
        $userId = bazilic_telegram_id($sender['id'] ?? null, true);
        if ($chatId !== null && str_starts_with($chatId, '-') && $userId !== null) {
            $matches[$chatId . '/' . $userId] = [
                'chat_id' => $chatId,
                'user_id' => $userId,
                'title' => bazilic_telegram_clip((string) ($chat['title'] ?? ''), 100),
                'sender' => bazilic_telegram_clip((string) ($sender['username'] ?? $sender['first_name'] ?? ''), 100),
            ];
        }
    }
    return array_values($matches);
}

function bazilic_telegram_http_status(array $server, array $config): int
{
    $secure = strtolower((string) ($server['HTTPS'] ?? '')) === 'on' || ($server['HTTP_X_HTTPS'] ?? '') === '1';
    if (!$secure) {
        return 404;
    }
    $header = $server['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? null;
    if (!is_string($header) || !hash_equals($config['webhook_secret'], $header)) {
        return 403;
    }
    $type = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''), 2)[0]));
    return $type === 'application/json' ? 200 : 415;
}

function bazilic_telegram_process(string $directory, array $config, array $update): void
{
    umask(0077);
    $telegram = static fn(string $method, array $payload): array => bazilic_telegram_control($config, $method, $payload);
    $editorReady = is_file($directory . '/site-editor/catalog.json');
    if ($editorReady) {
        require_once __DIR__ . '/site-editor.php';
    }
    if (is_array($update['callback_query'] ?? null)) {
        if ($editorReady && bazilic_site_editor_callback($directory, $config, $update['callback_query'], $telegram)) {
            return;
        }
        require_once __DIR__ . '/booking-service.php';
        bazilic_booking_action(bazilic_site_booking_db($directory), $config, $update['callback_query'], $telegram);
        return;
    }
    if ($editorReady && is_array($update['message'] ?? null)
        && bazilic_site_editor_message($directory, $config, $update['message'], $telegram)) {
        return;
    }
    $db = bazilic_telegram_open($directory);
    bazilic_telegram_receive($db, $config, $update, time());
    bazilic_telegram_outbox_flush($db, $directory, static fn(string $chat, int $topic, string $message) =>
        bazilic_telegram_api_send($config['token'], $chat, $topic, $message), 3, $config['admin_chat_id'] ?? null);
}

/** Control-plane requests used by the CLI. No raw Telegram response is printed. */
function bazilic_telegram_control(array $config, string $method, array $arguments = []): array
{
    $connection = curl_init('https://api.telegram.org/bot' . $config['token'] . '/' . $method);
    if ($connection === false || !curl_setopt_array($connection, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode((object) $arguments, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
    ])) {
        throw new RuntimeException('Telegram is unavailable');
    }
    $body = curl_exec($connection);
    $reply = is_string($body) ? json_decode($body, true) : null;
    if (!is_array($reply) || ($reply['ok'] ?? false) !== true) {
        $http = curl_getinfo($connection, CURLINFO_RESPONSE_CODE);
        if ($method === 'editMessageReplyMarkup' && $http === 400
            && str_starts_with((string) ($reply['description'] ?? ''), 'Bad Request: message is not modified')) {
            return ['unchanged' => true];
        }
        throw new RuntimeException("Telegram rejected $method (HTTP $http)");
    }
    return is_array($reply['result']) ? $reply['result'] : ['ok' => $reply['result'] === true];
}
