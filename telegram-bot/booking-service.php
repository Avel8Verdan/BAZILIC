<?php

declare(strict_types=1);

require_once __DIR__ . '/runtime.php';
require_once __DIR__ . '/booking-actions.php';

define('BAZILIC_LEADS_ENTRY', true);
require_once __DIR__ . '/leads.php';

const BAZILIC_SITE_BOOKING_DATABASE = 'site-booking.sqlite';

function bazilic_site_booking_db(string $directory): PDO
{
    $db = bazilic_lead_db($directory, BAZILIC_SITE_BOOKING_DATABASE);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('CREATE TABLE IF NOT EXISTS telegram_receipts (
        lead_id TEXT PRIMARY KEY REFERENCES leads(id) ON DELETE CASCADE,
        chat_id TEXT NOT NULL, message_id INTEGER NOT NULL,
        UNIQUE(chat_id, message_id)
    )');
    bazilic_booking_actions_schema($db);
    return $db;
}

function bazilic_site_booking_group(array $config): string
{
    $chat = $config['admin_chat_id'] ?? '';
    if (!str_starts_with($chat, '-')) {
        throw new RuntimeException('The operator group for website bookings is not configured');
    }
    return $chat;
}

function bazilic_site_booking_dead_letter(PDO $db, string $chat, array $config, string $uuid, int $attempts, int $now, string $reason): void
{
    $db->beginTransaction();
    try {
        $fail = $db->prepare("UPDATE deliveries SET attempts = ?, failed = ? WHERE lead_id = ? AND channel = 'telegram'");
        $fail->execute([$attempts, $now, $uuid]);
        $complete = $db->prepare('UPDATE leads SET completed = ?, payload = NULL WHERE id = ?');
        $complete->execute([$now, $uuid]);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }

    error_log(sprintf('BAZILIC website booking delivery dead-lettered for %s after %d attempts (%s)', $uuid, $attempts, $reason));
    try {
        bazilic_telegram_api_send(
            $config['token'],
            $chat,
            0,
            "Заявка №$uuid не доставлена в Telegram после $attempts попыток"
        );
    } catch (Throwable) {
        // Alert delivery failure must never break queue processing or leak PII.
    }
}

function bazilic_site_booking_flush(PDO $db, string $directory, array $config, ?string $requestId = null): void
{
    $chat = bazilic_site_booking_group($config);
    $lock = @fopen($directory . '/site-booking-delivery.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Website booking delivery lock is unavailable');
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return;
    }

    try {
        $query = $db->prepare("SELECT d.lead_id, d.attempts, l.payload
            FROM deliveries d JOIN leads l ON l.id = d.lead_id
            WHERE d.channel = 'telegram' AND d.sent IS NULL AND d.failed IS NULL AND d.due <= :now AND l.payload IS NOT NULL
                AND (:id IS NULL OR d.lead_id = :id)
            ORDER BY d.due, l.received LIMIT 8");
        $query->execute(['now' => time(), 'id' => $requestId]);
        $jobs = $query->fetchAll(PDO::FETCH_ASSOC);
        $query->closeCursor();

        foreach ($jobs as $job) {
            $uuid = (string) $job['lead_id'];
            $priorAttempts = (int) $job['attempts'];
            $stage = 'prepare';
            try {
                $now = time();
                if ($priorAttempts >= 7) {
                    bazilic_site_booking_dead_letter($db, $chat, $config, $uuid, $priorAttempts, $now, 'attempts_exhausted');
                    continue;
                }

                $lead = json_decode((string) $job['payload'], true, 8, JSON_THROW_ON_ERROR);
                if (!is_array($lead)
                    || !is_string($lead['requestId'] ?? null)
                    || !is_string($lead['house'] ?? null)
                    || !is_string($lead['checkin'] ?? null)
                    || !is_string($lead['checkout'] ?? null)
                    || !is_string($lead['name'] ?? null)
                    || !is_string($lead['phone'] ?? null)
                    || !is_array($lead['addons'] ?? null)) {
                    throw new InvalidArgumentException('Malformed stored lead payload');
                }
                $text = bazilic_lead_telegram_text($lead, 'Новая заявка с сайта БАЗИЛИК');
                $callUrl = bazilic_booking_call_url($lead['phone'], $config);
                $keyboard = bazilic_booking_keyboard($uuid, 'new', $callUrl);

                $stage = 'send';
                $result = bazilic_telegram_api_send($config['token'], $chat, 0, $text, $keyboard);
                $attempts = $priorAttempts + 1;
                $now = time();
                $messageId = $result['message_id'] ?? null;
                if ($result['ok'] !== true || $messageId === null) {
                    $code = (int) ($result['code'] ?? 0);
                    $permanent = ($result['ok'] !== true && ($result['retry'] ?? true) !== true)
                        || in_array($code, [400, 401, 403, 404], true);
                    if ($permanent || $attempts >= 7) {
                        bazilic_site_booking_dead_letter($db, $chat, $config, $uuid, $attempts, $now, 'code=' . $code);
                        continue;
                    }
                    $backoff = min(21600, 60 * 2 ** min($attempts - 1, 9));
                    $delay = max($backoff, min(86400, max(0, (int) ($result['delay'] ?? 0))), $result['retry'] ? 0 : 3600);
                    $defer = $db->prepare("UPDATE deliveries SET attempts = ?, due = ? WHERE lead_id = ? AND channel = 'telegram'");
                    $defer->execute([$attempts, $now + $delay, $uuid]);
                    continue;
                }

                $db->beginTransaction();
                try {
                    $receipt = $db->prepare('INSERT INTO telegram_receipts (lead_id, chat_id, message_id) VALUES (?, ?, ?)');
                    $receipt->execute([$uuid, $chat, $messageId]);
                    bazilic_booking_record_actions($db, $uuid, $callUrl);
                    $sent = $db->prepare("UPDATE deliveries SET attempts = ?, sent = ? WHERE lead_id = ? AND channel = 'telegram'");
                    $sent->execute([$attempts, $now, $uuid]);
                    $complete = $db->prepare('UPDATE leads SET completed = ?, payload = NULL WHERE id = ?');
                    $complete->execute([$now, $uuid]);
                    $db->commit();
                } catch (Throwable $exception) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $exception;
                }
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                error_log(sprintf('BAZILIC website booking delivery failed for %s (%s)', $uuid, $exception::class));
                if ($stage === 'prepare'
                    || $exception instanceof JsonException
                    || $exception instanceof InvalidArgumentException
                    || $exception instanceof TypeError) {
                    try {
                        bazilic_site_booking_dead_letter($db, $chat, $config, $uuid, $priorAttempts + 1, time(), $exception::class);
                    } catch (Throwable) {
                        // Never allow one broken row to stop remaining deliveries.
                    }
                }
            }
        }
    } finally {
        fclose($lock);
    }
}

function bazilic_site_booking_status(PDO $db, string $id, string $chat): ?array
{
    $query = $db->prepare("SELECT d.lead_id, d.attempts, d.due, d.sent, d.failed, r.message_id, COALESCE(a.status, 'new') AS booking_status
        FROM deliveries d LEFT JOIN telegram_receipts r ON r.lead_id = d.lead_id
        LEFT JOIN booking_actions a ON a.lead_id = d.lead_id
        WHERE d.channel = 'telegram' AND (d.lead_id = :id OR (r.chat_id = :chat AND r.message_id = :id))");
    $query->execute(['id' => strtolower($id), 'chat' => $chat]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    $result = ['requestId' => $row['lead_id'], 'attempts' => (int) $row['attempts']];
    if ($row['failed'] !== null) {
        return $result + ['status' => 'failed', 'failedAt' => gmdate('c', (int) $row['failed'])];
    }
    if ($row['sent'] === null) {
        return $result + ['status' => 'queued', 'nextAttemptAt' => gmdate('c', (int) $row['due'])];
    }
    return $result + [
        'status' => 'delivered', 'telegramMessageId' => (int) $row['message_id'],
        'deliveredAt' => gmdate('c', (int) $row['sent']),
        'bookingStatus' => $row['booking_status'],
    ];
}
