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

    // (a) Multi-operator helpers and authorization via admin_user_ids
    telegramExpect(['901', '903', '904'],
        bazilic_telegram_admin_ids([
            'admin_user_id' => '901',
            'admin_user_ids' => ['901', 903, '0', '-5', 'bad', 903, '904'],
        ]),
        'Admin IDs are deduplicated and normalized');
    $multiConfig = array_replace($config, ['admin_user_ids' => ['903']]);
    telegramExpect(true, bazilic_telegram_is_admin('903', $multiConfig), 'Secondary operator is recognized as admin');
    telegramExpect(false, bazilic_telegram_is_admin('902', $multiConfig), 'Non-listed operator is rejected');

    $receiveMulti = static fn(array $update) => bazilic_telegram_receive($db, $multiConfig, $update, $now);
    $receiveMulti(telegramUpdate(31, 110, 110, '/human'));
    $messages = $flush();
    $swipeTicketId = (int) bazilic_telegram_ticket($db, '110', 0)['id'];
    $ownerNotice = $messages[1][2];

    $rejectedBot = telegramUpdate(32, -9001, 903, "/close $swipeTicketId");
    $rejectedBot['message']['from']['is_bot'] = true;
    $rejectedAnon = telegramUpdate(33, -9001, 903, "/close $swipeTicketId");
    $rejectedAnon['message']['sender_chat'] = ['id' => -9001];
    $receiveMulti($rejectedBot);
    $receiveMulti($rejectedAnon);
    $receiveMulti(telegramUpdate(34, -9001, 902, "/close $swipeTicketId"));
    telegramExpect([], $flush(), 'Bot and sender_chat operator messages are rejected even for admin IDs');
    telegramExpect('open', bazilic_telegram_ticket($db, '110', 0)['status'], 'Rejected multi-operator attempts keep ticket open');

    $receiveMulti(telegramUpdate(35, -9001, 903, "/ticket@Fixture_Bot $swipeTicketId"));
    $messages = $flush();
    telegramExpect(1, count($messages), 'Secondary operator can run /ticket');
    telegramExpect(true, str_contains($messages[0][2], "Запрос №$swipeTicketId · открыт"), 'Secondary operator receives ticket details');

    // (b) Swipe reply (reply_to_message) handling and safeguards
    $swipeUpdate = telegramUpdate(36, -9001, 903, 'Даты свободны, пишем вам');
    $swipeUpdate['message']['reply_to_message'] = [
        'from' => ['id' => 999, 'is_bot' => true],
        'text' => $ownerNotice,
    ];
    $receiveMulti($swipeUpdate);
    $messages = $flush();
    telegramExpect(['110', '-9001'], array_column($messages, 0), 'Swipe reply delivers answer to guest and receipt to operator chat');
    telegramExpect("Администратор БАЗИЛИКа · запрос №$swipeTicketId\n\nДаты свободны, пишем вам", $messages[0][2], 'Swipe reply formats guest answer like /reply');
    telegramExpect(true, str_contains($messages[1][2], "Ответ по запросу №$swipeTicketId поставлен в очередь отправки"), 'Swipe reply confirms queuing to operator');

    $captionSwipe = telegramUpdate(37, -9001, 901, 'Уточнение по caption');
    $captionSwipe['message']['reply_to_message'] = ['caption' => "Номер запроса №$swipeTicketId"];
    $receiveMulti($captionSwipe);
    $messages = $flush();
    telegramExpect(['110', '-9001'], array_column($messages, 0), 'Swipe reply supports reply_to_message caption with ticket marker');

    $leadSwipe = telegramUpdate(38, -9001, 903, 'Не должно уходить гостю');
    $leadSwipe['message']['reply_to_message'] = [
        'from' => ['id' => 999, 'is_bot' => true],
        'text' => "Заявка №550e8400-e29b-41d4-a716-446655440000\nДом 01",
    ];
    $realLeadSwipe = telegramUpdate(110, -9001, 903, 'Не должно уходить с карточки заявки');
    $realLeadSwipe['message']['reply_to_message'] = [
        'from' => ['id' => 999, 'is_bot' => true],
        'text' => "Новая заявка с сайта БАЗИЛИК\n№ 550e8400-e29b-41d4-a716-446655440000\nЗапрос №$swipeTicketId\n/reply $swipeTicketId",
    ];
    $siteSwipe = telegramUpdate(111, -9001, 903, 'Не должно уходить с карточки /site');
    $siteSwipe['message']['reply_to_message'] = [
        'from' => ['id' => 999, 'is_bot' => true],
        'text' => "Правки сайта БАЗИЛИК\nЗапрос №$swipeTicketId\n/reply $swipeTicketId",
    ];
    $outboxAlertSwipe = telegramUpdate(112, -9001, 903, 'Не должно уходить с алерта outbox');
    $outboxAlertSwipe['message']['reply_to_message'] = [
        'from' => ['id' => 999, 'is_bot' => true],
        'text' => "БАЗИЛИК · сообщение #7 не доставлено (попыток: 7, код: 500).\nЗапрос №$swipeTicketId\n/reply $swipeTicketId",
    ];
    $humanSwipe = telegramUpdate(39, -9001, 903, 'Комментарий коллеге');
    $humanSwipe['message']['reply_to_message'] = [
        'from' => ['id' => 901, 'is_bot' => false],
        'text' => "Посмотри Запрос №$swipeTicketId",
    ];
    $receiveMulti($leadSwipe);
    $receiveMulti($realLeadSwipe);
    $receiveMulti($siteSwipe);
    $receiveMulti($outboxAlertSwipe);
    $receiveMulti($humanSwipe);
    telegramExpect([], $flush(), 'Swipe reply ignores booking lead cards, /site cards, outbox alerts, and human colleague messages');

    // Direct swipe-parser regression checks for card collisions and anchored ticket extraction
    $swipeFrom = static fn(string $text): array => ['reply_to_message' => ['from' => ['id' => 999, 'is_bot' => true], 'text' => $text]];
    foreach ([
        "Новая заявка с сайта БАЗИЛИК\n№ 550e8400-e29b-41d4-a716-446655440000\nЗапрос №1\n/reply 1",
        "Новая заявка БАЗИЛИК\r\n№ 550e8400-e29b-41d4-a716-446655440000\r\nДом 01\r\n2026-07-01 — 2026-07-03\r\nЗапрос №1 · +79990001122",
        "Правки сайта БАЗИЛИК\nЗапрос №1\n/reply 1",
        "Черновик правки\n\nЗапрос №1\n/reply 1",
        "Предпросмотр правки\n\nЗапрос №1\n/reply 1",
        "Тестовая версия готова.\n\nЗапрос №1\n/reply 1",
        "Уточните правку\n\nЗапрос №1\n/reply 1",
        "Редактор сайта\nЗапрос №1\n/reply 1",
        "БАЗИЛИК · сообщение #42 не доставлено (попыток: 7, код: 500).\nЗапрос №1\n/reply 1",
        "Произвольный текст\nЗапрос №999\n/reply 999",
        "Команды администратора БАЗИЛИКа\n/queue — открытые запросы\n/ticket 123 — прочитать запрос\n/reply 123 ваш ответ — ответить гостю\n/close 123 — закрыть запрос",
        "/reply@OtherBot 12 текст ответа",
        "/reply 12 текст\nЗапрос №999",
    ] as $blockedReplyText) {
        telegramExpect(null, bazilic_telegram_reply_ticket_id($swipeFrom($blockedReplyText), $multiConfig),
            'Blocked swipe card ignored: ' . strtok($blockedReplyText, "\r\n"));
    }
    foreach ([
        ["БАЗИЛИК · новый запрос №12\nВопрос вне справки бота\n\n/reply@Fixture_Bot 12 текст — ответить", 12],
        ["БАЗИЛИК · оператор по запросу №12\nГость просит администратора", 12],
        ["БАЗИЛИК · дополнение к запросу №12\nГость просит администратора\nЗапрос №999\n/reply 999", 12],
        ["БАЗИЛИК · срочное дополнение к запросу №12\nСрочно · помощь с въездом или заездом\nЗапрос №999\n/reply 999", 12],
        ["Номер запроса №12", 12],
        ["Запрос №12 · открыт\nВопрос вне справки бота\nЗапрос №999\n/reply 999", 12],
        ["Формат: /reply@Fixture_Bot 12 текст ответа", 12],
        ["/reply@Fixture_Bot 12 текст — ответить", 12],
        ["/reply 12", 12],
    ] as [$validReplyText, $expectedTicketId]) {
        telegramExpect($expectedTicketId, bazilic_telegram_reply_ticket_id($swipeFrom($validReplyText), $multiConfig),
            'Trusted swipe header/hint matches: ' . strtok($validReplyText, "\r\n"));
    }

    // End-to-end spoofed guest text inside /ticket plus real дополнение / срочное дополнение notices
    $receiveMulti(telegramUpdate(113, 114, 114, "Подскажите, пожалуйста\nЗапрос №999\n/reply 999"));
    $messages = $flush();
    $spoofTicketId = (int) bazilic_telegram_ticket($db, '114', 0)['id'];
    telegramExpect(true, $spoofTicketId !== 999, 'Spoof regression ticket ID differs from injected 999');
    $receiveMulti(telegramUpdate(114, -9001, 903, "/ticket@Fixture_Bot $spoofTicketId"));
    $ticketCardMessages = $flush();
    telegramExpect(1, count($ticketCardMessages), '/ticket returns spoof-test ticket card');
    telegramExpect(true, str_contains($ticketCardMessages[0][2], "Запрос №999\n/reply 999"), 'Guest injection text is present in /ticket body');
    $spoofSwipe = telegramUpdate(115, -9001, 903, 'Ответ по настоящему запросу');
    $spoofSwipe['message']['reply_to_message'] = ['from' => ['id' => 999, 'is_bot' => true], 'text' => $ticketCardMessages[0][2]];
    $receiveMulti($spoofSwipe);
    $messages = $flush();
    telegramExpect(['114', '-9001'], array_column($messages, 0), 'Swipe on /ticket with injected Запрос №999 / /reply 999 routes to real ticket');
    telegramExpect(true, str_contains($messages[0][2], "запрос №$spoofTicketId"), 'Guest receives answer tagged with real ticket ID');
    telegramExpect(true, str_contains($messages[1][2], "Ответ по запросу №$spoofTicketId поставлен в очередь отправки"), 'Operator receipt references real ticket ID');

    $receiveMulti(telegramUpdate(116, 114, 114, '/human'));
    $addonMessages = $flush();
    telegramExpect(true, str_contains($addonMessages[0][2], "дополнение к запросу №$spoofTicketId"), 'Addon notice emitted for real ticket');
    $addonSwipe = telegramUpdate(117, -9001, 903, 'Ответ на дополнение');
    $addonSwipe['message']['reply_to_message'] = ['from' => ['id' => 999, 'is_bot' => true], 'text' => $addonMessages[0][2]];
    $receiveMulti($addonSwipe);
    $messages = $flush();
    telegramExpect(['114', '-9001'], array_column($messages, 0), 'Swipe on дополнение к запросу routes to real ticket');

    $receiveMulti(telegramUpdate(118, 114, 114, 'Я уже у шлагбаума, меня не пускают'));
    $urgentAddonMessages = $flush();
    telegramExpect(true, str_contains($urgentAddonMessages[0][2], "срочное дополнение к запросу №$spoofTicketId"), 'Urgent addon notice emitted for real ticket');
    $urgentAddonSwipe = telegramUpdate(119, -9001, 903, 'Уже идём встречать');
    $urgentAddonSwipe['message']['reply_to_message'] = ['from' => ['id' => 999, 'is_bot' => true], 'text' => $urgentAddonMessages[0][2]];
    $receiveMulti($urgentAddonSwipe);
    $messages = $flush();
    telegramExpect(['114', '-9001'], array_column($messages, 0), 'Swipe on срочное дополнение к запросу routes to real ticket');
    $receiveMulti(telegramUpdate(120, -9001, 903, "/close@Fixture_Bot $spoofTicketId"));
    $flush();

    $commandWithReply = telegramUpdate(40, -9001, 903, "/ticket $swipeTicketId");
    $commandWithReply['message']['reply_to_message'] = [
        'from' => ['id' => 999, 'is_bot' => true],
        'text' => $ownerNotice,
    ];
    $receiveMulti($commandWithReply);
    $messages = $flush();
    telegramExpect(['-9001'], array_column($messages, 0), 'Slash command with reply_to_message executes command instead of sending to guest');

    $receiveMulti(telegramUpdate(41, -9001, 903, "/close@Fixture_Bot $swipeTicketId"));
    $flush();
    $closedSwipe = telegramUpdate(42, -9001, 903, 'Запоздалый ответ');
    $closedSwipe['message']['reply_to_message'] = ['from' => ['id' => 999, 'is_bot' => true], 'text' => $ownerNotice];
    $missingSwipe = telegramUpdate(43, -9001, 903, 'Ответ несуществующему');
    $missingSwipe['message']['reply_to_message'] = ['from' => ['id' => 999, 'is_bot' => true], 'text' => 'Запрос №999999 · открыт'];
    $receiveMulti($closedSwipe);
    $receiveMulti($missingSwipe);
    $messages = $flush();
    telegramExpect(['-9001', '-9001'], array_column($messages, 0), 'Swipe reply to closed or missing ticket notifies operator only');
    telegramExpect(true, str_contains($messages[0][2], "Запрос №$swipeTicketId уже закрыт"), 'Closed swipe reply informs operator');
    telegramExpect(true, str_contains($messages[1][2], 'Запрос №999999 не найден'), 'Missing swipe reply informs operator');

    // (c) Photo attachment with caption and empty attachment fallback
    $photoWithCaption = [
        'update_id' => 44,
        'message' => [
            'chat' => ['id' => 111, 'type' => 'private'],
            'from' => ['id' => 111, 'is_bot' => false],
            'photo' => [['file_id' => 'fixture-photo-1']],
            'caption' => 'Сколько стоит на 12.06?',
        ],
    ];
    $emptyPhoto = [
        'update_id' => 45,
        'message' => [
            'chat' => ['id' => 112, 'type' => 'private'],
            'from' => ['id' => 112, 'is_bot' => false],
            'photo' => [['file_id' => 'fixture-photo-2']],
        ],
    ];
    $receiveMulti($photoWithCaption);
    $receiveMulti($emptyPhoto);
    $messages = $flush();
    telegramExpect('booking', bazilic_telegram_ticket($db, '111', 0)['category'] ?? null, 'Photo with booking date caption routes via caption text');
    telegramExpect('attachment', bazilic_telegram_ticket($db, '112', 0)['category'] ?? null, 'Photo without text or caption keeps attachment fallback');
    $receiveMulti(telegramUpdate(46, -9001, 901, '/close ' . bazilic_telegram_ticket($db, '111', 0)['id']));
    $receiveMulti(telegramUpdate(47, -9001, 901, '/close ' . bazilic_telegram_ticket($db, '112', 0)['id']));
    $flush();

    // (d) Conversation facts & $hasDate range false-positives
    telegramExpect('houses', bazilic_telegram_decide('2-3 гостя')['category'], '2-3 guests classifies as houses, not booking');
    telegramExpect('unknown', bazilic_telegram_decide('на 1-2 дня')['category'], '1-2 days does not trigger booking date classification');
    telegramExpect('unknown', bazilic_telegram_decide('на 2-3 дня')['category'], '2-3 days does not trigger booking date classification');
    telegramExpect('price', bazilic_telegram_decide('Сколько стоит на 2-3 дня?')['category'], 'Price question for 2-3 days stays on price FAQ');
    telegramExpect('houses', bazilic_telegram_decide('3-4 человека')['category'], '3-4 people classifies as houses, not booking');
    telegramExpect('price', bazilic_telegram_decide('Сколько стоит на 10-12 гостей?')['category'], '10-12 guests does not falsely classify as a date');
    foreach (['12.06', '05/07', '2026-07-10', '14 июня', 'на 12-06', 'Сколько стоит на 12-06?'] as $realDateText) {
        telegramExpect('booking', bazilic_telegram_decide($realDateText)['category'], "Real date routes to booking: $realDateText");
    }
    $amenitiesDecision = bazilic_telegram_decide('Есть ли бассейн?');
    telegramExpect('amenities', $amenitiesDecision['category'], 'Pool query stays in amenities');
    telegramExpect(false, str_contains($amenitiesDecision['text'], 'детская площадка'), 'Amenities response omits unverified playground claim');
    $playgroundDecision = bazilic_telegram_decide('Есть ли детская площадка?');
    telegramExpect('unknown', $playgroundDecision['category'], 'Playground query escalates instead of answering falsely');
    telegramExpect(false, str_contains($playgroundDecision['text'], 'детская площадка'), 'Playground response does not confirm playground');

    // (e) attempts >= 7 permanent failure alert, no PII, /queue enhancement, and no loop on adminChatId
    bazilic_telegram_queue($db, '113', 0, 'Секретный текст гостя +79990001122', $now);
    $guestOutboxId = (int) $db->lastInsertId();
    $db->prepare('UPDATE outbox SET attempts = 6 WHERE id = ?')->execute([$guestOutboxId]);
    $fail500 = static fn() => ['ok' => false, 'retry' => true, 'delay' => 15, 'code' => 500];
    telegramExpect(0, bazilic_telegram_outbox_flush($db, $directory, $fail500, 10, '-9001'), '7th attempt marks item permanently failed');
    $failedRow = $db->query("SELECT attempts, status, message FROM outbox WHERE id = $guestOutboxId")->fetch(PDO::FETCH_ASSOC);
    telegramExpect(7, (int) $failedRow['attempts'], '7th attempt updates attempt counter');
    telegramExpect('failed', $failedRow['status'], '7th attempt sets failed status');
    telegramExpect('', $failedRow['message'], '7th attempt clears message content');

    $adminAlerts = $db->query("SELECT chat_id, topic_id, message, status FROM outbox WHERE status = 'pending'")->fetchAll(PDO::FETCH_ASSOC);
    telegramExpect(1, count($adminAlerts), 'Permanent failure enqueues a single admin alert');
    telegramExpect('-9001', $adminAlerts[0]['chat_id'], 'Admin alert targets admin_chat_id');
    telegramExpect(0, (int) $adminAlerts[0]['topic_id'], 'Admin alert targets topic 0');
    telegramExpect(true, str_contains($adminAlerts[0]['message'], "#$guestOutboxId"), 'Admin alert includes failed outbox ID');
    telegramExpect(true, str_contains($adminAlerts[0]['message'], '500'), 'Admin alert includes HTTP/error code');
    telegramExpect(true, str_contains($adminAlerts[0]['message'], '/queue'), 'Admin alert references /queue');
    telegramExpect(false, str_contains($adminAlerts[0]['message'], '+79990001122'), 'Admin alert omits phone PII');
    telegramExpect(false, str_contains($adminAlerts[0]['message'], 'Секретный текст'), 'Admin alert omits guest message PII');
    telegramExpect(false, str_contains($adminAlerts[0]['message'], '113'), 'Admin alert omits guest chat ID');

    $receiveMulti(telegramUpdate(48, -9001, 903, '/queue@Fixture_Bot'));
    $messages = $flush();
    telegramExpect(2, count($messages), 'Flushing delivers the pending admin alert and /queue reply');
    telegramExpect(true, str_contains($messages[1][2], 'Ошибок отправки'), '/queue reports failed outbox items');
    telegramExpect(true, str_contains($messages[1][2], "#$guestOutboxId"), '/queue includes failed outbox ID');

    bazilic_telegram_queue($db, '-9001', 0, 'Admin alert that fails', $now);
    $adminOutboxId = (int) $db->lastInsertId();
    $db->prepare('UPDATE outbox SET attempts = 6 WHERE id = ?')->execute([$adminOutboxId]);
    telegramExpect(0, bazilic_telegram_outbox_flush($db, $directory, $fail500, 10, '-9001'), 'Admin chat failure marks item failed');
    telegramExpect(0, (int) $db->query("SELECT COUNT(*) FROM outbox WHERE status = 'pending'")->fetchColumn(), 'Failure on adminChatId does not enqueue an alert loop');
} finally {
    unset($db, $receive, $flush, $readOutbox, $flushRetry);
    foreach (glob($directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($directory);
}

fwrite(STDOUT, "Telegram bot integration tests passed.\n");
