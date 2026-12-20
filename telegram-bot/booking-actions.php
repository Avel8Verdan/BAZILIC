<?php

declare(strict_types=1);

require_once __DIR__ . '/service.php';
require_once __DIR__ . '/booking-call.php';

function bazilic_booking_actions_schema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS booking_actions (
        lead_id TEXT PRIMARY KEY REFERENCES telegram_receipts(lead_id) ON DELETE CASCADE,
        status TEXT NOT NULL DEFAULT 'new' CHECK (status IN ('new', 'working', 'confirmed', 'declined')),
        call_url TEXT,
        refresh_due INTEGER,
        refresh_attempts INTEGER NOT NULL DEFAULT 0
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS booking_actions_refresh ON booking_actions (refresh_due) WHERE refresh_due IS NOT NULL');
}

function bazilic_booking_https_url(?string $url): ?string
{
    return $url !== null
        && str_starts_with($url, 'https://')
        && filter_var($url, FILTER_VALIDATE_URL) !== false
        && parse_url($url, PHP_URL_USER) === null
        ? $url : null;
}

function bazilic_booking_record_actions(PDO $db, string $uuid, ?string $callUrl): void
{
    $insert = $db->prepare('INSERT INTO booking_actions (lead_id, call_url) VALUES (?, ?) ON CONFLICT(lead_id) DO NOTHING');
    $insert->execute([$uuid, bazilic_booking_https_url($callUrl)]);
}

function bazilic_booking_backfill_actions(PDO $db): int
{
    $now = time();
    $insert = $db->prepare("INSERT INTO booking_actions (lead_id, refresh_due)
        SELECT r.lead_id, ? FROM telegram_receipts r JOIN leads l ON l.id = r.lead_id
        WHERE l.completed >= ? AND r.chat_id LIKE '-%' AND r.message_id > 0
        ON CONFLICT(lead_id) DO NOTHING");
    $insert->execute([$now, $now - 604800]);
    return $insert->rowCount();
}

function bazilic_booking_status_label(string $status): string
{
    return match ($status) {
        'new' => 'Новая заявка',
        'working' => '⏳ В работе',
        'confirmed' => 'Бронь подтверждена',
        'declined' => 'Бронь не подтверждена',
    };
}

function bazilic_booking_keyboard(string $uuid, string $status = 'new', ?string $callUrl = null): array
{
    $button = static fn(string $text, string $action): array => ['text' => $text, 'callback_data' => "booking:$action:$uuid"];
    $rows = match ($status) {
        'new' => [[$button('Взять в работу', 'claim')]],
        'working' => [
            [$button(bazilic_booking_status_label($status), 'status')],
            [$button('Подтвердить бронь', 'confirmed'), $button('Не подтверждена', 'declined')],
        ],
        'confirmed', 'declined' => [[$button(bazilic_booking_status_label($status), 'status')]],
    };
    $callUrl = bazilic_booking_https_url($callUrl);
    if ($callUrl !== null) {
        $rows[] = [['text' => 'Позвонить гостю', 'url' => $callUrl]];
    }
    return ['inline_keyboard' => $rows];
}

/** @return array{status: ?string, changed: bool} */
function bazilic_booking_transition(PDO $db, string $uuid, string $chat, int $messageId, string $action): array
{
    // Reserve the write lock before reading so concurrent decisions cannot both see "working".
    $db->exec('BEGIN IMMEDIATE');
    try {
        $select = $db->prepare("SELECT COALESCE(a.status, 'new')
            FROM telegram_receipts r LEFT JOIN booking_actions a ON a.lead_id = r.lead_id
            WHERE r.lead_id = ? AND r.chat_id = ? AND r.message_id = ?");
        $select->execute([$uuid, $chat, $messageId]);
        $before = $select->fetchColumn();
        $select->closeCursor();
        $status = $before === false ? null : $before;
        $next = match (true) {
            $status === 'new' && $action === 'claim' => 'working',
            $status === 'working' && in_array($action, ['confirmed', 'declined'], true) => $action,
            default => null,
        };
        if ($next !== null) {
            $write = $db->prepare('INSERT INTO booking_actions (lead_id, status, refresh_due) VALUES (?, ?, ?)
                ON CONFLICT(lead_id) DO UPDATE SET status = excluded.status,
                    refresh_due = excluded.refresh_due, refresh_attempts = 0');
            $write->execute([$uuid, $next, time()]);
        }
        $db->exec('COMMIT');
        return ['status' => $next ?? $status, 'changed' => $next !== null];
    } catch (Throwable $exception) {
        $db->exec('ROLLBACK');
        throw $exception;
    }
}

function bazilic_booking_action(PDO $db, array $config, array $callback, callable $telegram): void
{
    $callbackId = $callback['id'] ?? null;
    if (!is_string($callbackId) || $callbackId === '') {
        return;
    }

    $answer = 'Действие недоступно.';
    $alert = true;
    try {
        $message = $callback['message'] ?? null;
        $chat = is_array($message) ? ($message['chat'] ?? null) : null;
        $sender = $callback['from'] ?? null;
        $chatId = is_array($chat) ? bazilic_telegram_id($chat['id'] ?? null) : null;
        $senderId = is_array($sender) ? bazilic_telegram_id($sender['id'] ?? null, true) : null;
        $messageId = is_array($message) ? ($message['message_id'] ?? null) : null;
        $data = $callback['data'] ?? null;
        if ($chatId === null || !str_starts_with($chatId, '-') || !in_array($chat['type'] ?? '', ['group', 'supergroup'], true)
            || $chatId !== bazilic_telegram_id($config['admin_chat_id'] ?? null)
            || $senderId === null || ($sender['is_bot'] ?? false) === true
            || !bazilic_telegram_is_admin($senderId, $config)
            || !is_int($messageId) || $messageId < 1
            || !is_string($data) || !preg_match('/\Abooking:(claim|confirmed|declined|status):([0-9a-f-]{36})\z/', $data, $match)
            || !bazilic_lead_request_id($match[2])) {
            return;
        }

        [, $action, $uuid] = $match;
        $result = bazilic_booking_transition($db, $uuid, $chatId, $messageId, $action);
        $status = $result['status'];
        if ($status === null) {
            return;
        }
        $alert = false;
        $answer = $status === 'new' && $action !== 'status'
            ? 'Сначала возьмите заявку в работу.'
            : bazilic_booking_status_label($status);
    } catch (Throwable $exception) {
        $answer = 'Не удалось обновить заявку. Попробуйте ещё раз.';
        throw $exception;
    } finally {
        try {
            $telegram('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => $answer, 'show_alert' => $alert]);
        } catch (Throwable) {
            // An expired callback does not prevent the card from reflecting a committed decision.
        }
    }

    if ($result['changed']) {
        bazilic_booking_refresh_action($db, $chatId, $uuid, $telegram, $config);
    }
}

function bazilic_booking_previous_call_url(array $message, array $config, string $uuid, string $chat, int $messageId): ?string
{
    if (($message['message_id'] ?? null) !== $messageId || bazilic_telegram_id($message['chat']['id'] ?? null) !== $chat
        || !is_string($message['text'] ?? null)) {
        return null;
    }
    $lines = explode("\n", $message['text']);
    if (($lines[0] ?? null) !== 'Новая заявка с сайта БАЗИЛИК' || ($lines[1] ?? null) !== '№ ' . $uuid
        || !preg_match('/ · (\+?[0-9]{7,15})\z/u', $lines[4] ?? '', $phone)) {
        return null;
    }
    return bazilic_booking_call_url($phone[1], $config);
}

function bazilic_booking_refresh_action(PDO $db, string $chat, string $uuid, callable $telegram, array $config): void
{
    $databases = $db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
    $database = $databases[array_search('main', array_column($databases, 'name'), true)]['file'];
    // Serialize edits in Telegram without holding a SQLite write lock across the network call.
    $lock = $database === '' ? tmpfile() : @fopen($database . '.keyboard.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Website booking keyboard lock is unavailable');
    }

    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        $select = $db->prepare('SELECT a.status, a.call_url, a.refresh_attempts, r.message_id
            FROM booking_actions a JOIN telegram_receipts r ON r.lead_id = a.lead_id
            WHERE a.lead_id = ? AND r.chat_id = ? AND a.refresh_due <= ?');
        $update = $db->prepare('UPDATE booking_actions SET refresh_due = ?, refresh_attempts = ?
            WHERE lead_id = ? AND status = ?');
        $setCall = $db->prepare('UPDATE booking_actions SET call_url = ? WHERE lead_id = ? AND call_url IS NULL');

        do {
            $select->execute([$uuid, $chat, time()]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            $select->closeCursor();
            if ($row === false) {
                return;
            }

            $due = null;
            $attempts = 0;
            if ((int) $row['refresh_attempts'] >= 10) {
                $attempts = (int) $row['refresh_attempts'];
                $update->execute([null, $attempts, $uuid, $row['status']]);
                error_log(sprintf('BAZILIC booking keyboard refresh abandoned for %s after %d attempts', $uuid, $attempts));
                if ($update->rowCount() > 0) {
                    return;
                }
                continue;
            }
            try {
                $edited = $telegram('editMessageReplyMarkup', [
                    'chat_id' => $chat,
                    'message_id' => (int) $row['message_id'],
                    'reply_markup' => bazilic_booking_keyboard($uuid, $row['status'], $row['call_url']),
                ]);
                if ($row['call_url'] === null) {
                    $callUrl = bazilic_booking_previous_call_url($edited, $config, $uuid, $chat, (int) $row['message_id']);
                    if ($callUrl !== null) {
                        $setCall->execute([$callUrl, $uuid]);
                        if ($setCall->rowCount() > 0) {
                            // The returned bot message lets recent cards gain a call link without retaining a phone number.
                            continue;
                        }
                    }
                }
            } catch (Throwable $exception) {
                if (!preg_match('/\A(?:Bad Request: )?message is not modified\b/i', $exception->getMessage())) {
                    $attempts = (int) $row['refresh_attempts'] + 1;
                    if ($attempts >= 10) {
                        $due = null;
                        error_log(sprintf('BAZILIC booking keyboard refresh abandoned for %s after %d attempts', $uuid, $attempts));
                    } else {
                        $due = time() + min(21600, 60 * 2 ** min($attempts - 1, 9));
                    }
                }
            }
            $update->execute([$due, $attempts, $uuid, $row['status']]);
            // A newer decision committed during the edit must render after the older one.
            if ($update->rowCount() > 0) {
                return;
            }
        } while (true);
    } finally {
        fclose($lock);
    }
}

function bazilic_booking_refresh_actions(PDO $db, array $config, callable $telegram): void
{
    $chat = bazilic_telegram_id($config['admin_chat_id'] ?? null);
    if ($chat === null || !str_starts_with($chat, '-')) {
        return;
    }

    $pending = $db->prepare('SELECT a.lead_id FROM booking_actions a
        JOIN telegram_receipts r ON r.lead_id = a.lead_id
        WHERE r.chat_id = ? AND a.refresh_due <= ?
        ORDER BY a.refresh_due, a.lead_id LIMIT 8');
    $pending->execute([$chat, time()]);
    $ids = $pending->fetchAll(PDO::FETCH_COLUMN);
    $pending->closeCursor();
    foreach ($ids as $uuid) {
        bazilic_booking_refresh_action($db, $chat, $uuid, $telegram, $config);
    }
}
