<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BAZILIC_LEADS_ENTRY', true);
require __DIR__ . '/leads.php';

/** @return array{ok: bool, retry: bool, delay: int, code: int} */
function bazilic_post_json(string $url, array $body, bool $followRedirects): array
{
    $temporaryFailure = ['ok' => false, 'retry' => true, 'delay' => 0, 'code' => 0];
    $retryAfterHeader = 0;
    $connection = curl_init($url);
    if ($connection === false || !curl_setopt_array($connection, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $followRedirects,
        CURLOPT_MAXREDIRS => 2,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $headerLine) use (&$retryAfterHeader): int {
            if (preg_match('/\ARetry-After:\s*(\d+)\s*\z/i', $headerLine, $match)) {
                $retryAfterHeader = (int) $match[1];
            }
            return strlen($headerLine);
        },
    ])) {
        return $temporaryFailure;
    }
    $response = curl_exec($connection);
    $status = (int) curl_getinfo($connection, CURLINFO_RESPONSE_CODE);
    curl_close($connection);
    if (!is_string($response)) {
        return $temporaryFailure;
    }
    if (strlen($response) > 16000) {
        return [
            'ok' => false,
            'retry' => $status === 0 || $status === 408 || $status === 429 || $status >= 500,
            'delay' => $status === 429 ? min(86400, max(1, $retryAfterHeader > 0 ? $retryAfterHeader : 60)) : 0,
            'code' => $status,
        ];
    }

    $decoded = json_decode($response, true);
    $result = is_array($decoded) ? $decoded : [];
    if ($status === 200 && ($result['ok'] ?? false) === true) {
        return ['ok' => true, 'retry' => false, 'delay' => 0, 'code' => 200];
    }

    $telegramCode = $result['error_code'] ?? null;
    $code = is_int($telegramCode) ? $telegramCode : $status;
    $retryAfter = $result['parameters']['retry_after'] ?? ($result['retry_after'] ?? null);
    $delay = 0;
    if ($code === 429) {
        $seconds = is_int($retryAfter) ? $retryAfter : ($retryAfterHeader > 0 ? $retryAfterHeader : 60);
        $delay = min(86400, max(1, $seconds));
    }

    return [
        'ok' => false,
        'retry' => $code === 0 || $code === 408 || $code === 429 || $code >= 500
            || ($status === 200 && !is_int($telegramCode)),
        'delay' => $delay,
        'code' => $code,
    ];
}

/** @return array{ok: bool, retry: bool, delay: int, code: int} */
function bazilic_normalize_delivery_result(mixed $response): array
{
    if (is_bool($response)) {
        return ['ok' => $response, 'retry' => !$response, 'delay' => 0, 'code' => $response ? 200 : 0];
    }
    if (!is_array($response)) {
        return ['ok' => false, 'retry' => true, 'delay' => 0, 'code' => 0];
    }
    $ok = ($response['ok'] ?? false) === true;
    $code = is_int($response['code'] ?? null) ? $response['code'] : ($ok ? 200 : 0);
    $rawDelay = $response['delay'] ?? ($response['retry_after'] ?? 0);
    $delay = is_int($rawDelay) ? min(86400, max(0, $rawDelay)) : 0;
    $retry = is_bool($response['retry'] ?? null)
        ? $response['retry']
        : (!$ok && ($code === 0 || $code === 408 || $code === 429 || $code >= 500));
    return ['ok' => $ok, 'retry' => $retry, 'delay' => $delay, 'code' => $code];
}

/** @return array{ok: bool, retry: bool, delay: int, code: int} */
function bazilic_deliver(string $channel, ?array $config, array $lead, callable $post): array
{
    if ($config === null) {
        return ['ok' => false, 'retry' => true, 'delay' => 0, 'code' => 0];
    }
    if ($channel === 'sheets') {
        return bazilic_normalize_delivery_result(
            $post($config['url'], ['secret' => $config['secret'], 'lead' => $lead], true)
        );
    }
    if ($channel !== 'telegram') {
        return ['ok' => false, 'retry' => false, 'delay' => 0, 'code' => 400];
    }

    return bazilic_normalize_delivery_result($post('https://api.telegram.org/bot' . $config['token'] . '/sendMessage', [
        'chat_id' => $config['chat_id'],
        'text' => bazilic_lead_telegram_text($lead),
        'link_preview_options' => ['is_disabled' => true],
    ], false));
}

function bazilic_dead_letter_delivery(PDO $db, string $leadId, string $channel, int $attempts, int $now, string $reason): void
{
    $db->beginTransaction();
    try {
        $fail = $db->prepare('UPDATE deliveries SET attempts = ?, failed = ? WHERE lead_id = ? AND channel = ?');
        $fail->execute([$attempts, $now, $leadId, $channel]);
        $complete = $db->prepare('UPDATE leads SET completed = ?, payload = NULL WHERE id = ?
            AND NOT EXISTS (SELECT 1 FROM deliveries WHERE lead_id = ? AND sent IS NULL AND failed IS NULL)');
        $complete->execute([$now, $leadId, $leadId]);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
    error_log(sprintf('BAZILIC staging delivery dead-lettered for %s on %s after %d attempts (%s)', $leadId, $channel, $attempts, $reason));
}

function bazilic_process_queue(PDO $db, array $config, callable $post): array
{
    $now = time();
    $query = $db->prepare('SELECT d.lead_id, d.channel, d.attempts, l.payload, l.received
        FROM deliveries d JOIN leads l ON l.id = d.lead_id
        WHERE d.sent IS NULL AND d.failed IS NULL AND d.due <= ? AND l.payload IS NOT NULL
        ORDER BY d.due, l.received LIMIT 8');
    $query->execute([$now]);
    $jobs = $query->fetchAll(PDO::FETCH_ASSOC);
    $query->closeCursor();
    $sent = 0;
    $retry = 0;
    foreach ($jobs as $job) {
        $leadId = (string) $job['lead_id'];
        $channel = (string) $job['channel'];
        $priorAttempts = (int) $job['attempts'];
        try {
            $nowRow = time();
            if ($priorAttempts >= 7) {
                bazilic_dead_letter_delivery($db, $leadId, $channel, $priorAttempts, $nowRow, 'attempts_exhausted');
                continue;
            }

            try {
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
                $lead['receivedAt'] = gmdate('c', (int) $job['received']);
            } catch (Throwable $exception) {
                bazilic_dead_letter_delivery($db, $leadId, $channel, $priorAttempts + 1, $nowRow, $exception::class);
                continue;
            }

            try {
                $result = bazilic_deliver($channel, $config[$channel] ?? null, $lead, $post);
            } catch (Throwable) {
                $result = ['ok' => false, 'retry' => true, 'delay' => 0, 'code' => 0];
            }

            $attempts = $priorAttempts + 1;
            $nowRow = time();
            if (!$result['ok']) {
                $code = (int) ($result['code'] ?? 0);
                $permanent = ($result['retry'] ?? true) !== true || in_array($code, [400, 401, 403, 404], true);
                if ($permanent || $attempts >= 7) {
                    bazilic_dead_letter_delivery($db, $leadId, $channel, $attempts, $nowRow, 'code=' . $code);
                    continue;
                }
                $backoff = min(21600, 60 * 2 ** min($attempts - 1, 9));
                $delay = max($backoff, min(86400, max(0, (int) ($result['delay'] ?? 0))));
                $defer = $db->prepare('UPDATE deliveries SET attempts = ?, due = ? WHERE lead_id = ? AND channel = ?');
                $defer->execute([$attempts, $nowRow + $delay, $leadId, $channel]);
                $retry++;
                continue;
            }

            $db->beginTransaction();
            try {
                $mark = $db->prepare('UPDATE deliveries SET attempts = ?, sent = ? WHERE lead_id = ? AND channel = ?');
                $mark->execute([$attempts, $nowRow, $leadId, $channel]);
                $complete = $db->prepare('UPDATE leads SET completed = ?, payload = NULL WHERE id = ?
                    AND NOT EXISTS (SELECT 1 FROM deliveries WHERE lead_id = ? AND sent IS NULL AND failed IS NULL)');
                $complete->execute([$nowRow, $leadId, $leadId]);
                $db->commit();
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $exception;
            }
            $sent++;
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log(sprintf('BAZILIC staging delivery row failed for %s on %s (%s)', $leadId, $channel, $exception::class));
        }
    }

    bazilic_prune_leads($db, $now);

    return ['sent' => $sent, 'retry' => $retry];
}

if (realpath($argv[0] ?? '') === __FILE__) {
    try {
        umask(0077);
        $directory = getenv('BAZILIC_LEAD_DIRECTORY') ?: __DIR__;
        $config = bazilic_lead_config($directory);
        $lock = fopen($directory . '/deliver.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            exit($lock === false ? 1 : 0);
        }
        $report = bazilic_process_queue(bazilic_lead_db($directory), $config, bazilic_post_json(...));
        if ($report['retry'] > 0) {
            fprintf(STDERR, "BAZILIC: %d deliveries postponed\n", $report['retry']);
        }
        fclose($lock);
    } catch (Throwable) {
        // Never print provider responses, URLs, credentials or lead details.
        fwrite(STDERR, "BAZILIC delivery worker unavailable\n");
        exit(1);
    }
}
