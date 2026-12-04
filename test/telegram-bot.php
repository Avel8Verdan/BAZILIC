<?php

declare(strict_types=1);

require_once __DIR__ . '/../telegram-bot/runtime.php';

function telegramExpect(mixed $expected, mixed $actual, string $description): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($description . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function telegramUpdate(int $id, int $chat, int $sender, string $text, int $topic = 0): array
{
    $message = [
        'chat' => ['id' => $chat, 'type' => $chat > 0 ? 'private' : 'supergroup'],
        'from' => ['id' => $sender, 'is_bot' => false],
        'text' => $text,
    ];
    if ($topic > 0) {
        $message['chat']['is_direct_messages'] = true;
        $message['direct_messages_topic'] = ['topic_id' => $topic];
    }
    return ['update_id' => $id, 'message' => $message];
}

$directory = sys_get_temp_dir() . '/bazilic-telegram-test-' . bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Temporary test directory could not be created');
}

try {
    $db = bazilic_telegram_open($directory);
    $config = [
        'admin_chat_id' => '-9001',
        'admin_user_id' => '901',
        'bot_username' => 'Fixture_Bot',
        'channel_id' => '-1000050001',
        'channel_dm_chat_id' => '-1000050002',
        'webhook_secret' => 'bazilic-fixture-webhook-secret-only',
    ];
    $now = time() - 60;
    $receive = static fn(array $update) => bazilic_telegram_receive($db, $config, $update, $now);
    $ok = ['ok' => true, 'retry' => false, 'delay' => 0, 'code' => 200];
    $flush = static function () use ($db, $directory, $ok): array {
        $messages = [];
        $send = static function (string $chat, int $topic, string $text) use (&$messages, $ok): array {
            $messages[] = [$chat, $topic, $text];
            return $ok;
        };
        $delivered = bazilic_telegram_outbox_flush($db, $directory, $send, 50);
        telegramExpect(count($messages), $delivered, 'Successful sends count');
        return $messages;
    };

    $receive(telegramUpdate(1, 101, 101, '/route'));
    $messages = $flush();
    telegramExpect(1, count($messages), 'Private FAQ sends one reply');
    telegramExpect(['101', 0], array_slice($messages[0], 0, 2), 'Private FAQ replies to the requester');
    telegramExpect(true, str_contains($messages[0][2], 'https://yandex.ru/maps/org/bazilik/114920761862/'), 'FAQ reply contains the official map');
    telegramExpect(null, bazilic_telegram_ticket($db, '101', 0), 'FAQ creates no ticket');

    $request = telegramUpdate(2, 101, 101, '/human');
    $receive($request);
    $receive($request);
    $receive(telegramUpdate(3, 101, 101, '/human'));
    $messages = $flush();
    $ticket = bazilic_telegram_ticket($db, '101', 0);
    telegramExpect('open', $ticket['status'] ?? null, 'Handoff opens a ticket');
    $ticketId = (int) $ticket['id'];
    telegramExpect(['101', '-9001', '101'], array_column($messages, 0), 'Duplicate update is ignored and repeated handoff alerts the owner only once');
    telegramExpect(true, str_contains($messages[1][2], "новый запрос №$ticketId"), 'Owner alert identifies the ticket');
    telegramExpect(true, str_contains($messages[1][2], "/ticket@Fixture_Bot $ticketId"), 'Owner alert addresses this bot in groups with Privacy Mode');
    telegramExpect(1, (int) $db->query('SELECT COUNT(*) FROM tickets')->fetchColumn(), 'Repeated handoffs create only one ticket');

    $receive(telegramUpdate(4, 101, 101, '/status'));
    $receive(telegramUpdate(5, 102, 102, '/status'));
    $messages = $flush();
    telegramExpect(['101', '102'], array_column($messages, 0), 'Status replies to each requester');
    telegramExpect(true, str_contains($messages[0][2], "№$ticketId открыт"), 'Requester can read own ticket status');
    telegramExpect(true, str_contains($messages[1][2], 'Запросов администратору ещё нет'), 'Another private chat cannot read the ticket');

    $nativeChat = (int) $config['channel_dm_chat_id'];
    $nativeTopic = 2147483800;
    $receive(telegramUpdate(6, $nativeChat, 103, '/human', $nativeTopic));
    $receive(telegramUpdate(7, $nativeChat - 1, 103, '/human', $nativeTopic));
    $messages = $flush();
    telegramExpect([$config['channel_dm_chat_id'], '-9001'], array_column($messages, 0), 'The configured channel inbox alone can create a direct message ticket');
    telegramExpect([$nativeTopic, 0], array_column($messages, 1), 'Channel replies preserve the topic and owner alerts go to the operator chat');
    telegramExpect(null, bazilic_telegram_ticket($db, (string) ($nativeChat - 1), $nativeTopic), 'Unknown direct message inbox creates no ticket');
    $nativeTicketId = (int) bazilic_telegram_ticket($db, (string) $nativeChat, $nativeTopic)['id'];
    $receive(telegramUpdate(8, $nativeChat, 103, '/status', $nativeTopic));
    $receive(telegramUpdate(9, $nativeChat, 104, '/status', $nativeTopic + 1));
    $messages = $flush();
    telegramExpect([$nativeTopic, $nativeTopic + 1], array_column($messages, 1), 'Status replies remain in their direct messages topics');
    telegramExpect(true, str_contains($messages[0][2], "№$nativeTicketId открыт"), 'The ticket owner topic can read its status');
    telegramExpect(true, str_contains($messages[1][2], 'Запросов администратору ещё нет'), 'A different topic in the same inbox cannot read the ticket');

    $receive(telegramUpdate(10, -9001, 902, "/reply $nativeTicketId Неавторизованный ответ"));
    $receive(telegramUpdate(11, -9001, 902, "/close $nativeTicketId"));
    $receive(telegramUpdate(12, -9002, 901, "/close $nativeTicketId"));
    telegramExpect([], $flush(), 'Operator actions require both the authorized chat and sender');
    telegramExpect('open', bazilic_telegram_ticket($db, (string) $nativeChat, $nativeTopic)['status'], 'Rejected commands leave the ticket open');
    $receive(telegramUpdate(102, -9001, 901, "/close@DifferentBot $nativeTicketId"));
    $receive(telegramUpdate(103, -9001, 901, 'Обсуждение в рабочей группе'));
    telegramExpect([], $flush(), 'An operator group ignores messages and commands addressed to another bot');
    $receive(telegramUpdate(104, -9001, 901, '/queue@FIXTURE_BOT'));
    $messages = $flush();
    telegramExpect(true, str_contains($messages[0][2], "№$nativeTicketId"), 'Privacy Mode commands accept the bot username case-insensitively');

    $receive(telegramUpdate(13, -9001, 901, "/reply@Fixture_Bot $nativeTicketId Даты проверены"));
    $messages = $flush();
    telegramExpect([(string) $nativeChat, $nativeTopic], array_slice($messages[0], 0, 2), 'Operator reply targets the correct channel topic');
    telegramExpect(true, str_contains($messages[0][2], 'Даты проверены'), 'Operator answer is delivered verbatim');
    telegramExpect('-9001', $messages[1][0], 'Operator gets a reply receipt');

    $receive(telegramUpdate(14, -9001, 901, "/close@Fixture_Bot $nativeTicketId"));
    $messages = $flush();
    telegramExpect('closed', bazilic_telegram_ticket($db, (string) $nativeChat, $nativeTopic)['status'], 'Authorized close changes ticket status');
    telegramExpect([(string) $nativeChat, $nativeTopic], array_slice($messages[0], 0, 2), 'Close notification targets the correct channel topic');
    $receive(telegramUpdate(15, $nativeChat, 103, '/status', $nativeTopic));
    $messages = $flush();
    telegramExpect(true, str_contains($messages[0][2], "№$nativeTicketId закрыт"), 'The requester sees the closed status');

    $sensitive = '172839';
    $receive(telegramUpdate(16, 105, 105, "Код из СМС $sensitive"));
    $secretTicket = bazilic_telegram_ticket($db, '105', 0);
    telegramExpect('sensitive', $secretTicket['category'] ?? null, 'Verification code is categorized as sensitive');
    telegramExpect(true, str_contains($secretTicket['question'], 'Текст скрыт'), 'Sensitive ticket stores a placeholder');
    $receive(telegramUpdate(17, -9001, 901, '/ticket ' . $secretTicket['id']));
    $messages = $flush();
    telegramExpect(false, str_contains($secretTicket['question'] . implode('', array_column($messages, 2)), $sensitive), 'Verification code is absent from stored and outbound content');

    $phone = '+1 (202) 555-0147';
    $email = 'guest-fixture@example.test';
    $receive(telegramUpdate(18, 106, 106, "/human Мои сведения $phone и $email"));
    $contactTicket = bazilic_telegram_ticket($db, '106', 0);
    $receive(telegramUpdate(19, -9001, 901, '/ticket ' . $contactTicket['id']));
    $messages = $flush();
    $contactOutput = $contactTicket['question'] . implode('', array_column($messages, 2));
    telegramExpect(false, str_contains($contactOutput, $phone), 'Stored question and owner messages hide phone numbers');
    telegramExpect(false, str_contains($contactOutput, $email), 'Stored question and owner messages hide email addresses');
    telegramExpect(true, str_contains($messages[2][2], '[номер скрыт] и [адрес скрыт]'), 'Redacted ticket retains its non-sensitive context');

    $receive(telegramUpdate(20, 107, 107, '/price'));
    $attempts = [];
    $send = static function (string $chat, int $topic, string $message) use (&$attempts, $ok): array {
        $attempts[] = [$chat, $topic, $message];
        if (count($attempts) === 1) {
            throw new RuntimeException('Synthetic transient failure');
        }
        return count($attempts) === 2 ? ['ok' => false, 'retry' => true, 'delay' => 180, 'code' => 429] : $ok;
    };
    $readOutbox = static fn() => $db->query('SELECT attempts, available_at, status, message FROM outbox')->fetch(PDO::FETCH_ASSOC);
    $flushRetry = static fn() => bazilic_telegram_outbox_flush($db, $directory, $send, 1);
    telegramExpect(0, $flushRetry(), 'A transient exception leaves the attempt pending');
    telegramExpect(1, $readOutbox()['attempts'], 'Transient failure increments the attempt counter');
    telegramExpect(0, $flushRetry(), 'The pending message is not retried before its due time');
    $db->exec('UPDATE outbox SET available_at = 0');
    $before = time();
    telegramExpect(0, $flushRetry(), 'A 429 response leaves the attempt pending');
    $pending = $readOutbox();
    telegramExpect(2, $pending['attempts'], '429 increments the attempt counter');
    telegramExpect('pending', $pending['status'], '429 keeps the message pending');
    telegramExpect(true, $pending['available_at'] >= $before + 180, 'Retries respect Telegram retry_after');
    $db->exec('UPDATE outbox SET available_at = 0');
    telegramExpect(1, $flushRetry(), 'Deferred send succeeds after recovery');
    telegramExpect([$attempts[0], $attempts[0], $attempts[0]], $attempts, 'Each retry uses the original recipient, topic, and text');
    telegramExpect(false, $readOutbox(), 'Successful delivery removes the outbox item');

    bazilic_telegram_queue($db, '108', 0, 'Synthetic failed delivery', $now);
    $reject = static fn() => ['ok' => false, 'retry' => false, 'delay' => 0, 'code' => 403];
    telegramExpect(0, bazilic_telegram_outbox_flush($db, $directory, $reject), 'A permanent Telegram rejection fails delivery');
    $failed = $readOutbox();
    telegramExpect('failed', $failed['status'], 'Permanent failure records failed status');
    telegramExpect('', $failed['message'], 'Permanent failure discards message content');

    $secretHeader = 'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN';
    $server = ['HTTPS' => 'on', $secretHeader => $config['webhook_secret'], 'CONTENT_TYPE' => 'application/json; charset=utf-8'];
    telegramExpect(404, bazilic_telegram_http_status(array_replace($server, ['HTTPS' => 'off']), $config), 'Webhook requires HTTPS');
    telegramExpect(403, bazilic_telegram_http_status(array_diff_key($server, [$secretHeader => true]), $config), 'Webhook requires the Telegram secret header');
    telegramExpect(403, bazilic_telegram_http_status(array_replace($server, [$secretHeader => 'wrong-fixture']), $config), 'Webhook rejects mismatched secret');
    telegramExpect(415, bazilic_telegram_http_status(array_replace($server, ['CONTENT_TYPE' => 'text/plain']), $config), 'Webhook rejects non-JSON content');
    telegramExpect(200, bazilic_telegram_http_status($server, $config), 'Webhook accepts JSON with a charset over HTTPS');
    telegramExpect(200, bazilic_telegram_http_status(array_replace($server, ['HTTPS' => 'off', 'HTTP_X_HTTPS' => '1']), $config), 'Webhook accepts the hosting HTTPS marker');

    $receive(telegramUpdate(21, 109, 109, 'Расскажите про квантовые вихри'));
    $messages = $flush();
    $unexpectedId = (int) bazilic_telegram_ticket($db, '109', 0)['id'];
    telegramExpect(['109', '-9001'], array_column($messages, 0), 'An unknown question reaches the owner');
    telegramExpect(true, str_contains($messages[1][2], '(Самара)'), 'Owner notices include local time');

    $receive(telegramUpdate(22, 109, 109, '/human'));
    $receive(telegramUpdate(23, 109, 109, 'Хочу с человеком'));
    $messages = $flush();
    telegramExpect(['-9001', '109', '109'], array_column($messages, 0), 'The first explicit handoff after an automatic one sends a single additional notice');
    telegramExpect(true, str_contains($messages[0][2], "дополнение к запросу №$unexpectedId"), 'The handoff notice references the existing ticket');

    $receive(telegramUpdate(24, 109, 109, 'Я уже у шлагбаума, меня не пускают'));
    $receive(telegramUpdate(25, 109, 109, 'Я у въезда'));
    $messages = $flush();
    telegramExpect(['-9001', '109', '109'], array_column($messages, 0), 'An arrival problem prioritizes the existing case without repeated alerts');
    telegramExpect(true, str_contains($messages[0][2], 'Срочно · помощь с въездом'), 'The urgent notice names the problem');
    telegramExpect(true, str_contains($messages[1][2], '+7 (927) 688-15-00'), 'The guest receives the contact number immediately');
    telegramExpect('arrival', bazilic_telegram_ticket($db, '109', 0)['category'], 'The ticket retains its urgent category');

    $code = '6388b92caec16ddf';
    $pair = telegramUpdate(30, -9001, 901, "/pair@Fixture_Bot $code");
    $pair['message']['date'] = $now;
    $pair['message']['chat']['title'] = 'Test operator group';
    $pair['message']['from']['username'] = 'fixture_operator';
    $old = $pair;
    $old['message']['date'] = $now - 601;
    $wrongBot = $pair;
    $wrongBot['message']['text'] = "/pair@DifferentBot $code";
    $anonymous = $pair;
    $anonymous['message']['sender_chat'] = ['id' => -9001];
    telegramExpect([['chat_id' => '-9001', 'user_id' => '901', 'title' => 'Test operator group', 'sender' => 'fixture_operator']],
        bazilic_telegram_group_pair([$old, $wrongBot, $anonymous, $pair, $pair], 'Fixture_Bot', $code, $now),
        'Pairing accepts a fresh command to this bot with a visible sender, deduplicating the result');
} finally {
    unset($db, $receive, $flush, $readOutbox, $flushRetry);
    foreach (glob($directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($directory);
}

fwrite(STDOUT, "Telegram bot integration tests passed.\n");
