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
            WHERE d.channel = 'telegram' AND d.sent IS NULL AND d.due <= :now AND l.payload IS NOT NULL
                AND (:id IS NULL OR d.lead_id = :id)
            ORDER BY d.due, l.received LIMIT 8");
        $query->execute(['now' => time(), 'id' => $requestId]);
        $jobs = $query->fetchAll(PDO::FETCH_ASSOC);
        $query->closeCursor();

        foreach ($jobs as $job) {
            $lead = json_decode($job['payload'], true, 8, JSON_THROW_ON_ERROR);
            $text = bazilic_lead_telegram_text($lead, 'Новая заявка с сайта БАЗИЛИК');
            $callUrl = bazilic_booking_call_url($lead['phone'], $config);
            $keyboard = bazilic_booking_keyboard($job['lead_id'], 'new', $callUrl);
            $result = bazilic_telegram_api_send($config['token'], $chat, 0, $text, $keyboard);
            $attempts = (int) $job['attempts'] + 1;
            $now = time();
            $messageId = $result['message_id'] ?? null;
            if ($result['ok'] !== true || $messageId === null) {
                $backoff = min(21600, 60 * 2 ** min($attempts - 1, 9));
                $delay = max($backoff, $result['delay'], $result['retry'] ? 0 : 3600);
                $defer = $db->prepare("UPDATE deliveries SET attempts = ?, due = ? WHERE lead_id = ? AND channel = 'telegram'");
                $defer->execute([$attempts, $now + $delay, $job['lead_id']]);
                continue;
            }

            $db->beginTransaction();
            try {
                $receipt = $db->prepare('INSERT INTO telegram_receipts (lead_id, chat_id, message_id) VALUES (?, ?, ?)');
                $receipt->execute([$job['lead_id'], $chat, $messageId]);
                bazilic_booking_record_actions($db, $job['lead_id'], $callUrl);
                $sent = $db->prepare("UPDATE deliveries SET attempts = ?, sent = ? WHERE lead_id = ? AND channel = 'telegram'");
                $sent->execute([$attempts, $now, $job['lead_id']]);
                $complete = $db->prepare('UPDATE leads SET completed = ?, payload = NULL WHERE id = ?');
                $complete->execute([$now, $job['lead_id']]);
                $db->commit();
            } catch (Throwable $exception) {
                $db->rollBack();
                throw $exception;
            }
        }
    } finally {
        fclose($lock);
    }
}

function bazilic_site_booking_status(PDO $db, string $id, string $chat): ?array
{
    $query = $db->prepare("SELECT d.lead_id, d.attempts, d.due, d.sent, r.message_id, COALESCE(a.status, 'new') AS booking_status
        FROM deliveries d LEFT JOIN telegram_receipts r ON r.lead_id = d.lead_id
        LEFT JOIN booking_actions a ON a.lead_id = d.lead_id
        WHERE d.channel = 'telegram' AND (d.lead_id = :id OR (r.chat_id = :chat AND r.message_id = :id))");
    $query->execute(['id' => strtolower($id), 'chat' => $chat]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    $result = ['requestId' => $row['lead_id'], 'attempts' => (int) $row['attempts']];
    if ($row['sent'] === null) {
        return $result + ['status' => 'queued', 'nextAttemptAt' => gmdate('c', (int) $row['due'])];
    }
    return $result + [
        'status' => 'delivered', 'telegramMessageId' => (int) $row['message_id'],
        'deliveredAt' => gmdate('c', (int) $row['sent']),
        'bookingStatus' => $row['booking_status'],
    ];
}
