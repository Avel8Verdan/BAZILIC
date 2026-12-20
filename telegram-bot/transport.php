<?php

declare(strict_types=1);

/** @return array{ok: bool, retry: bool, delay: int, code: int, message_id?: int} */
function bazilic_telegram_api_send(string $token, string $chatId, int $topicId, string $text, ?array $replyMarkup = null): array
{
    if (!preg_match('/\A[1-9]\d{5,19}:[A-Za-z0-9_-]{10,100}\z/', $token)) {
        return ['ok' => false, 'retry' => false, 'delay' => 0, 'code' => 401];
    }

    $temporaryFailure = ['ok' => false, 'retry' => true, 'delay' => 0, 'code' => 0];
    try {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'link_preview_options' => ['is_disabled' => true],
        ];
        if ($topicId > 0) {
            $payload['direct_messages_topic_id'] = $topicId;
        }
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        $connection = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
        if ($connection === false || !curl_setopt_array($connection, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => 1700,
            CURLOPT_TIMEOUT_MS => 2800,
        ])) {
            return $temporaryFailure;
        }

        $body = curl_exec($connection);
        if (!is_string($body)) {
            return $temporaryFailure;
        }
        $httpCode = curl_getinfo($connection, CURLINFO_RESPONSE_CODE);
        $reply = json_decode($body, true);
        $successfulResponse = $httpCode >= 200 && $httpCode < 300;
        if ($successfulResponse && ($reply['ok'] ?? false) === true) {
            $result = ['ok' => true, 'retry' => false, 'delay' => 0, 'code' => $httpCode];
            $messageId = $reply['result']['message_id'] ?? null;
            if (is_int($messageId) && $messageId > 0) {
                $result['message_id'] = $messageId;
            }
            return $result;
        }

        $telegramCode = $reply['error_code'] ?? null;
        $code = is_int($telegramCode) ? $telegramCode : $httpCode;
        $retryAfter = $reply['parameters']['retry_after'] ?? null;
        return [
            'ok' => false,
            'retry' => $code === 0 || $code === 408 || $code === 429 || $code >= 500
                || ($successfulResponse && !is_int($telegramCode)),
            'delay' => $code === 429 ? max(1, is_int($retryAfter) ? $retryAfter : 60) : 0,
            'code' => $code,
        ];
    } catch (Throwable) {
        return $temporaryFailure;
    }
}

function bazilic_telegram_outbox_flush(PDO $db, string $directory, callable $send, int $limit = 10, ?string $adminChatId = null): int
{
    if ($limit < 1) {
        return 0;
    }
    $lock = @fopen($directory . '/outbox.lock', 'c');
    if ($lock === false) {
        return 0;
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return 0;
    }

    try {
        $read = $db->prepare("SELECT id, chat_id, topic_id, message, attempts FROM outbox
            WHERE status = 'pending' AND available_at <= :now ORDER BY id LIMIT :limit");
        $read->bindValue(':now', time(), PDO::PARAM_INT);
        $read->bindValue(':limit', min($limit, 50), PDO::PARAM_INT);
        $read->execute();
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        $read->closeCursor();

        $delete = $db->prepare('DELETE FROM outbox WHERE id = ?');
        $fail = $db->prepare("UPDATE outbox SET attempts = ?, status = 'failed', message = '' WHERE id = ?");
        $reschedule = $db->prepare('UPDATE outbox SET attempts = ?, available_at = ? WHERE id = ?');
        $alertInsert = $db->prepare('INSERT INTO outbox (chat_id, topic_id, message, available_at, created_at) VALUES (?, 0, ?, ?, ?)');
        $delivered = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            try {
                $result = $send((string) $row['chat_id'], (int) $row['topic_id'], $row['message']);
            } catch (Throwable) {
                $result = ['ok' => false, 'retry' => true, 'delay' => 0, 'code' => 0];
            }
            if (($result['ok'] ?? false) === true) {
                $delete->execute([$id]);
                $delivered++;
                continue;
            }

            $attempts = (int) $row['attempts'] + 1;
            if (($result['retry'] ?? true) !== true || $attempts >= 7) {
                $fail->execute([$attempts, $id]);
                $code = (int) ($result['code'] ?? 0);
                error_log(sprintf('BAZILIC Telegram outbox permanent failure #%d (attempts=%d, code=%d)', $id, $attempts, $code));
                if ($adminChatId !== null && $adminChatId !== '' && (string) $row['chat_id'] !== $adminChatId) {
                    $now = time();
                    $alertText = sprintf(
                        "БАЗИЛИК · сообщение #%d не доставлено (попыток: %d, код: %d).\nПроверьте очередь: /queue",
                        $id,
                        $attempts,
                        $code
                    );
                    $alertInsert->execute([$adminChatId, $alertText, $now, $now]);
                }
                continue;
            }

            $backoff = 15 * (2 ** ($attempts - 1));
            $delay = max($backoff, min(86400, (int) ($result['delay'] ?? 0)));
            $reschedule->execute([$attempts, time() + $delay, $id]);
        }
        return $delivered;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
