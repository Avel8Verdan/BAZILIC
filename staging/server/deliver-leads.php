<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BAZILIC_LEADS_ENTRY', true);
require __DIR__ . '/leads.php';

function bazilic_post_json(string $url, array $body, bool $followRedirects): bool
{
    $connection = curl_init($url);
    curl_setopt_array($connection, [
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
    ]);
    $response = curl_exec($connection);
    $status = curl_getinfo($connection, CURLINFO_RESPONSE_CODE);
    curl_close($connection);
    if (!is_string($response) || $status !== 200 || strlen($response) > 16000) {
        return false;
    }

    $result = json_decode($response, true);
    return ($result['ok'] ?? false) === true;
}

function bazilic_deliver(string $channel, ?array $config, array $lead, callable $post): bool
{
    if ($config === null) {
        return false;
    }
    if ($channel === 'sheets') {
        return $post($config['url'], ['secret' => $config['secret'], 'lead' => $lead], true);
    }
    if ($channel !== 'telegram') {
        return false;
    }

    $lines = [
        'Новая заявка БАЗИЛИК',
        '№ ' . $lead['requestId'],
        $lead['house'],
        $lead['checkin'] . ' — ' . $lead['checkout'],
        $lead['name'] . ' · ' . $lead['phone'],
    ];
    if (($lead['contactMethod'] ?? null) === 'callback') {
        $lines[] = 'Способ связи: перезвонить';
    }
    if ($lead['addons'] !== []) {
        $lines[] = implode(', ', $lead['addons']);
    }
    return $post('https://api.telegram.org/bot' . $config['token'] . '/sendMessage', [
        'chat_id' => $config['chat_id'],
        'text' => implode("\n", $lines),
        'link_preview_options' => ['is_disabled' => true],
    ], false);
}

function bazilic_process_queue(PDO $db, array $config, callable $post): array
{
    $now = time();
    $query = $db->prepare('SELECT d.lead_id, d.channel, d.attempts, l.payload, l.received
        FROM deliveries d JOIN leads l ON l.id = d.lead_id
        WHERE d.sent IS NULL AND d.due <= ? AND l.payload IS NOT NULL
        ORDER BY d.due, l.received LIMIT 8');
    $query->execute([$now]);
    $jobs = $query->fetchAll(PDO::FETCH_ASSOC);
    $query->closeCursor();
    $sent = 0;
    $retry = 0;
    foreach ($jobs as $job) {
        try {
            $lead = json_decode($job['payload'], true, 8, JSON_THROW_ON_ERROR);
            $lead['receivedAt'] = gmdate('c', $job['received']);
            $delivered = bazilic_deliver($job['channel'], $config[$job['channel']] ?? null, $lead, $post);
        } catch (Throwable) {
            $delivered = false;
        }

        if (!$delivered) {
            $attempts = $job['attempts'] + 1;
            $delay = min(21600, 60 * 2 ** min($attempts - 1, 9));
            $defer = $db->prepare('UPDATE deliveries SET attempts = ?, due = ? WHERE lead_id = ? AND channel = ?');
            $defer->execute([$attempts, time() + $delay, $job['lead_id'], $job['channel']]);
            $retry++;
            continue;
        }

        $db->beginTransaction();
        try {
            $mark = $db->prepare('UPDATE deliveries SET sent = ? WHERE lead_id = ? AND channel = ?');
            $mark->execute([time(), $job['lead_id'], $job['channel']]);
            $complete = $db->prepare('UPDATE leads SET completed = ?, payload = NULL WHERE id = ?
                AND NOT EXISTS (SELECT 1 FROM deliveries WHERE lead_id = ? AND sent IS NULL)');
            $complete->execute([time(), $job['lead_id'], $job['lead_id']]);
            $db->commit();
        } catch (Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
        $sent++;
    }

    $db->beginTransaction();
    try {
        $cutoff = $now - 604800;
        $cleanup = $db->prepare('DELETE FROM deliveries WHERE lead_id IN (SELECT id FROM leads WHERE completed < ?)');
        $cleanup->execute([$cutoff]);
        $cleanup = $db->prepare('DELETE FROM leads WHERE completed < ?');
        $cleanup->execute([$cutoff]);
        $cleanup = $db->prepare('DELETE FROM recent WHERE received < ?');
        $cleanup->execute([$now - 3600]);
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollBack();
        throw $exception;
    }

    return ['sent' => $sent, 'retry' => $retry];
}

if (realpath($argv[0] ?? '') === __FILE__) {
    try {
        umask(0077);
        $directory = __DIR__;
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
