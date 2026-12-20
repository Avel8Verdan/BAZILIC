<?php

declare(strict_types=1);

require_once __DIR__ . '/../telegram-bot/service.php';
define('BAZILIC_LEADS_ENTRY', true);
require_once __DIR__ . '/../staging/server/leads.php';

function bookingExpect(mixed $expected, mixed $actual, string $description): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($description . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function bookingCallback(string $uuid, string $action, int $message = 245, int $sender = 901, int $chat = -9001): array
{
    return [
        'id' => 'test-query-id',
        'from' => ['id' => $sender, 'is_bot' => false],
        'message' => ['message_id' => $message, 'chat' => ['id' => $chat, 'type' => 'supergroup']],
        'data' => "booking:$action:$uuid",
    ];
}

$module = __DIR__ . '/../telegram-bot/booking-actions.php';
bookingExpect(true, is_file($module), 'Booking actions module is available');
require_once $module;

$dir = sys_get_temp_dir() . '/bazilic-booking-actions-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Could not create test database directory');
}

try {
    $db = bazilic_lead_db($dir);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('CREATE TABLE telegram_receipts (
        lead_id TEXT PRIMARY KEY REFERENCES leads(id) ON DELETE CASCADE,
        chat_id TEXT NOT NULL, message_id INTEGER NOT NULL, UNIQUE(chat_id, message_id)
    )');
    bazilic_booking_actions_schema($db);
    bazilic_booking_actions_schema($db);

    $now = time();
    $uuid = 'a013f445-8fce-49ee-9baf-28bb118e19e1';
    $legacyId = 'f29292d1-d20c-4afc-8afb-516dd8f6b106';
    $outdatedId = '03442a83-6fea-4dc8-9283-651397b6ad5f';
    $raceId = 'a126b991-56b2-4c87-906b-24a50b2cde7d';
    $contact = 'https://booking.example.test/call/?token=opaque-test-value';
    $lead = $db->prepare("INSERT INTO leads (id, digest, received, completed) VALUES (?, '', ?, ?)");
    $receipt = $db->prepare("INSERT INTO telegram_receipts (lead_id, chat_id, message_id) VALUES (?, '-9001', ?)");
    $db->beginTransaction();
    foreach ([[$uuid, 245, $now], [$legacyId, 246, $now], [$outdatedId, 247, $now - 604801], [$raceId, 248, $now]] as [$id, $message, $completed]) {
        $lead->execute([$id, $completed, $completed]);
        $receipt->execute([$id, $message]);
    }
    bazilic_booking_record_actions($db, $uuid, $contact);
    bazilic_booking_record_actions($db, $raceId, $contact);
    $db->commit();

    $config = ['admin_chat_id' => '-9001', 'admin_user_id' => '901', 'webhook_secret' => str_repeat('x', 64)];
    $calls = [];
    $editFailure = null;
    $telegram = static function (string $method, array $payload) use (&$calls, &$editFailure, $legacyId): array {
        $calls[] = [$method, $payload];
        if ($method === 'editMessageReplyMarkup' && $editFailure !== null) {
            throw new RuntimeException($editFailure);
        }
        if ($method === 'editMessageReplyMarkup' && $payload['message_id'] === 246) {
            return ['message_id' => 246, 'chat' => ['id' => -9001],
                'text' => "Новая заявка с сайта БАЗИЛИК\n№ $legacyId\nДом\nДаты\nТест · +12025550147"];
        }
        return ['ok' => true];
    };
    $receive = static fn(array $callback) => bazilic_booking_action($db, $config, $callback, $telegram);
    $state = static function (string $id) use ($db): array|false {
        $query = $db->prepare('SELECT status, call_url, refresh_due FROM booking_actions WHERE lead_id = ?');
        $query->execute([$id]);
        return $query->fetch(PDO::FETCH_ASSOC);
    };

    $initial = bazilic_booking_keyboard($uuid, 'new', $contact)['inline_keyboard'];
    bookingExpect([$contact], array_column(array_merge(...$initial), 'url'), 'New card links to the trusted HTTPS call page');
    $withoutCall = bazilic_booking_keyboard($uuid, 'new', 'tel:+70000000000')['inline_keyboard'];
    bookingExpect([], array_column(array_merge(...$withoutCall), 'url'), 'Telegram receives no unsupported tel URL');
    bookingExpect(["booking:claim:$uuid"], array_column(array_merge(...$initial), 'callback_data'), 'New cards require claiming before a decision');

    foreach ([
        bookingCallback($uuid, 'claim', 245, 902),
        bookingCallback($uuid, 'claim', 245, 901, -9002),
        bookingCallback($uuid, 'claim', 246),
        bookingCallback($uuid, 'unknown'),
        bookingCallback($uuid, 'confirmed'),
    ] as $callback) {
        $calls = [];
        $receive($callback);
        bookingExpect(['answerCallbackQuery'], array_column($calls, 0), 'Rejected actions clear the Telegram callback spinner');
        bookingExpect('test-query-id', $calls[0][1]['callback_query_id'], 'Rejection targets the original query');
        bookingExpect('new', $state($uuid)['status'], 'Rejected actions preserve the original workflow state');
    }

    $calls = [];
    $receive(bookingCallback($uuid, 'claim'));
    bookingExpect(['answerCallbackQuery', 'editMessageReplyMarkup'], array_column($calls, 0), 'Claim acknowledges before editing the existing Telegram card');
    bookingExpect('-9001', $calls[1][1]['chat_id'], 'Edit targets the receipt chat');
    bookingExpect(245, $calls[1][1]['message_id'], 'Edit targets the receipt message');
    $working = array_merge(...$calls[1][1]['reply_markup']['inline_keyboard']);
    bookingExpect(["booking:status:$uuid", "booking:confirmed:$uuid", "booking:declined:$uuid"], array_column($working, 'callback_data'), 'Working card displays status and the two possible decisions');
    bookingExpect([$contact], array_column($working, 'url'), 'Claim keeps the original secure call link');

    $editFailure = 'Telegram unavailable';
    $receive(bookingCallback($uuid, 'confirmed'));
    bookingExpect('confirmed', $state($uuid)['status'], 'Temporary error editing the Telegram card preserves the committed decision');
    bookingExpect(true, is_int($state($uuid)['refresh_due']), 'Failed card edit is scheduled for retry');
    $calls = [];
    $receive(bookingCallback($uuid, 'declined'));
    bookingExpect(['answerCallbackQuery'], array_column($calls, 0), 'A conflicting decision does not trigger another edit');
    bookingExpect('confirmed', $state($uuid)['status'], 'The first terminal decision wins');

    $db->exec("UPDATE booking_actions SET refresh_due = 0 WHERE refresh_due IS NOT NULL");
    $calls = [];
    $editFailure = 'Bad Request: message is not modified: specified reply markup is exactly the same';
    bazilic_booking_refresh_actions($db, $config, $telegram);
    bookingExpect(['editMessageReplyMarkup'], array_column($calls, 0), 'Cron retries the failed edit');
    $terminal = array_merge(...$calls[0][1]['reply_markup']['inline_keyboard']);
    bookingExpect(["booking:status:$uuid"], array_column($terminal, 'callback_data'), 'Terminal card offers status display with no transition buttons');
    bookingExpect('Бронь подтверждена', $terminal[0]['text'], 'Confirmation is visible on the Telegram card');
    bookingExpect(null, $state($uuid)['refresh_due'], 'An already up-to-date Telegram card is no longer retried');

    bookingExpect(1, bazilic_booking_backfill_actions($db), 'Backfill prepares only missing in-retention receipts');
    bookingExpect(0, bazilic_booking_backfill_actions($db), 'Backfill is idempotent');
    bookingExpect(false, $state($outdatedId), 'Earlier receipts outside the retention period stay untouched');
    bookingExpect(null, $state($legacyId)['call_url'], 'Backfill does not recreate the discarded phone number');
    $calls = [];
    $editFailure = null;
    bazilic_booking_refresh_actions($db, $config, $telegram);
    bookingExpect([246, 246], array_column(array_column($calls, 1), 'message_id'), 'Backfill adds status and then a call link to the same legacy card');
    $legacyCall = $state($legacyId)['call_url'];
    bookingExpect(false, str_contains($legacyCall, '+12025550147'), 'A legacy call link never stores a plaintext phone');
    bookingExpect('+12025550147', bazilic_booking_call_phone(parse_url($legacyCall, PHP_URL_FRAGMENT), $config), 'The old message gains a working call link');
    $receive(bookingCallback($legacyId, 'claim', 246));
    $receive(bookingCallback($legacyId, 'declined', 246));
    bookingExpect('declined', $state($legacyId)['status'], 'A legacy card supports a terminal decline');

    $other = bazilic_lead_db($dir);
    $other->exec('PRAGMA foreign_keys = ON');
    $betweenEdits = [];
    $racingTelegram = static function (string $method, array $payload) use ($other, $config, $raceId, $telegram, &$betweenEdits): array {
        if ($method === 'editMessageReplyMarkup') {
            $buttons = array_merge(...$payload['reply_markup']['inline_keyboard']);
            $betweenEdits[] = array_column($buttons, 'callback_data');
            if (count($betweenEdits) === 1) {
                bazilic_booking_action($other, $config, bookingCallback($raceId, 'confirmed', 248), $telegram);
            }
        }
        return ['ok' => true];
    };
    bazilic_booking_action($db, $config, bookingCallback($raceId, 'claim', 248), $racingTelegram);
    bookingExpect([
        ["booking:status:$raceId", "booking:confirmed:$raceId", "booking:declined:$raceId"],
        ["booking:status:$raceId"],
    ], $betweenEdits, 'A newer committed status renders after an in-flight edit');
    bookingExpect('confirmed', $state($raceId)['status'], 'Concurrent callback retains the newer decision');
    bookingExpect(null, $state($raceId)['refresh_due'], 'Latest rendered status is the one marked synchronized');

    // Multi-operator support via admin_user_ids.
    $multiId = 'b1111111-1111-4111-8111-111111111111';
    $lead->execute([$multiId, $now, $now]);
    $receipt->execute([$multiId, 249]);
    bazilic_booking_record_actions($db, $multiId, $contact);
    $multiConfig = $config + ['admin_user_ids' => ['903', 904]];

    $calls = [];
    bazilic_booking_action($db, $multiConfig, bookingCallback($multiId, 'claim', 249, 902), $telegram);
    bookingExpect(['answerCallbackQuery'], array_column($calls, 0), 'Unlisted operator remains rejected');
    bookingExpect('new', $state($multiId)['status'], 'Rejected callback leaves multi-operator lead unchanged');

    $calls = [];
    $botCallback = bookingCallback($multiId, 'claim', 249, 903);
    $botCallback['from']['is_bot'] = true;
    bazilic_booking_action($db, $multiConfig, $botCallback, $telegram);
    bookingExpect(['answerCallbackQuery'], array_column($calls, 0), 'Bot flag overrides admin_user_ids membership');

    $calls = [];
    bazilic_booking_action($db, $multiConfig, bookingCallback($multiId, 'claim', 249, 903), $telegram);
    bookingExpect(['answerCallbackQuery', 'editMessageReplyMarkup'], array_column($calls, 0), 'Secondary string operator can claim booking');
    bookingExpect('working', $state($multiId)['status'], 'Secondary operator claim transitions status to working');

    $calls = [];
    bazilic_booking_action($db, $multiConfig, bookingCallback($multiId, 'confirmed', 249, 904), $telegram);
    bookingExpect(['answerCallbackQuery', 'editMessageReplyMarkup'], array_column($calls, 0), 'Secondary integer operator can confirm booking');
    bookingExpect('confirmed', $state($multiId)['status'], 'Secondary operator decision transitions status to confirmed');

    // Bounded refresh_attempts (cap at 10) with non-PII logging.
    $errorLogFile = $dir . '/php-errors.log';
    $previousErrorLog = ini_set('error_log', $errorLogFile);
    $capId = 'c2222222-2222-4222-8222-222222222222';
    $preCapId = 'd3333333-3333-4333-8333-333333333333';
    $lead->execute([$capId, $now, $now]);
    $receipt->execute([$capId, 250]);
    $db->prepare("INSERT INTO booking_actions (lead_id, status, call_url, refresh_due, refresh_attempts) VALUES (?, 'working', ?, 0, 8)")
        ->execute([$capId, $contact]);
    $readRefresh = static function (string $id) use ($db): array {
        $q = $db->prepare('SELECT refresh_due, refresh_attempts FROM booking_actions WHERE lead_id = ?');
        $q->execute([$id]);
        return $q->fetch(PDO::FETCH_ASSOC);
    };

    $editFailure = 'Telegram unavailable';
    $calls = [];
    bazilic_booking_refresh_actions($db, $multiConfig, $telegram);
    bookingExpect(['editMessageReplyMarkup'], array_column($calls, 0), 'Ninth failed refresh attempts Telegram edit');
    $ninth = $readRefresh($capId);
    bookingExpect(9, (int) $ninth['refresh_attempts'], 'Ninth failure increments refresh_attempts to 9');
    bookingExpect(true, is_int($ninth['refresh_due']) && $ninth['refresh_due'] > time(), 'Ninth failure schedules one final retry');

    $db->prepare('UPDATE booking_actions SET refresh_due = 0 WHERE lead_id = ?')->execute([$capId]);
    $calls = [];
    bazilic_booking_refresh_actions($db, $multiConfig, $telegram);
    bookingExpect(['editMessageReplyMarkup'], array_column($calls, 0), 'Tenth attempt tries Telegram edit once more');
    $tenth = $readRefresh($capId);
    bookingExpect(10, (int) $tenth['refresh_attempts'], 'Tenth failure records refresh_attempts = 10');
    bookingExpect(null, $tenth['refresh_due'], 'Tenth failure stops retrying by clearing refresh_due');

    $calls = [];
    bazilic_booking_refresh_actions($db, $multiConfig, $telegram);
    bookingExpect([], $calls, 'Capped row is never retried again on subsequent cron ticks');

    $lead->execute([$preCapId, $now, $now]);
    $receipt->execute([$preCapId, 251]);
    $db->prepare("INSERT INTO booking_actions (lead_id, status, call_url, refresh_due, refresh_attempts) VALUES (?, 'working', ?, 0, 10)")
        ->execute([$preCapId, $contact]);
    $calls = [];
    bazilic_booking_refresh_actions($db, $multiConfig, $telegram);
    bookingExpect([], $calls, 'Pre-capped row (attempts >= 10) makes no Telegram API call');
    bookingExpect(null, $readRefresh($preCapId)['refresh_due'], 'Pre-capped row has refresh_due cleared');

    $logged = file_get_contents($errorLogFile) ?: '';
    bookingExpect(true, str_contains($logged, $capId) && str_contains($logged, $preCapId), 'Refresh cutoff logs affected lead UUIDs');
    bookingExpect(false, str_contains($logged, '12025550147') || str_contains($logged, 'Тест'), 'Refresh cutoff logs contain no PII');
} finally {
    if (isset($previousErrorLog) && $previousErrorLog !== false) {
        ini_set('error_log', $previousErrorLog);
    } else {
        ini_restore('error_log');
    }
    foreach (glob($dir . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($dir);
}

echo "Telegram booking actions OK\n";
