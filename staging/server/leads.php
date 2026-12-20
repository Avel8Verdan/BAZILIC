<?php

declare(strict_types=1);

if (!defined('BAZILIC_LEADS_ENTRY')) {
    http_response_code(404);
    exit;
}

const BAZILIC_HOUSES = [
    'Дом 02 — для пары или семьи (35 м²) — от 10 000 ₽',
    'Дом 01 — с двумя спальнями для семьи (75 м²) — от 12 900 ₽',
    'Оба дома (вся территория 2 300 м²)',
];
const BAZILIC_ADDONS = [
    'Банный чан на дровах',
    'Русская баня (под заказ)',
    'Детская кроватка',
    'Проживание с питомцем',
    'Отчётные документы',
];

function bazilic_lead_directory(): string
{
    $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($documentRoot === false || $documentRoot === '') {
        throw new RuntimeException('Invalid document root');
    }
    $directory = realpath(getenv('BAZILIC_LEAD_DIRECTORY') ?: dirname($documentRoot) . '/.bazilic-leads');
    if ($directory === false || $directory === $documentRoot
        || str_starts_with($directory, $documentRoot . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('Private directory unavailable');
    }
    return $directory;
}

function bazilic_lead_config(string $directory): array
{
    $file = $directory . '/config.php';
    if (!is_file($file)) {
        throw new RuntimeException('Private configuration unavailable');
    }
    $config = require $file;
    if (!is_array($config)
        || !preg_match('~\Ahttps://[a-z0-9.-]+\z~D', (string) ($config['origin'] ?? ''))
        || !preg_match('/\A[0-9a-f]{64}\z/D', (string) ($config['rate_key'] ?? ''))) {
        throw new RuntimeException('Invalid private configuration');
    }

    $telegram = $config['telegram'] ?? null;
    if ($telegram !== null
        && (!is_array($telegram)
            || !preg_match('/\A\d{6,20}:[A-Za-z0-9_-]{20,100}\z/D', (string) ($telegram['token'] ?? ''))
            || !preg_match('/\A-?[1-9]\d{0,19}\z/D', (string) ($telegram['chat_id'] ?? '')))) {
        throw new RuntimeException('Invalid Telegram configuration');
    }

    $sheets = $config['sheets'] ?? null;
    if ($sheets !== null
        && (!is_array($sheets)
            || !preg_match('~\Ahttps://script\.google\.com/macros/s/[A-Za-z0-9_-]+/exec\z~D', (string) ($sheets['url'] ?? ''))
            || !preg_match('/\A[0-9a-f]{64}\z/D', (string) ($sheets['secret'] ?? '')))) {
        throw new RuntimeException('Invalid Google Sheets configuration');
    }
    if ($telegram === null && $sheets === null) {
        throw new RuntimeException('Delivery destination unavailable');
    }

    return ['origin' => $config['origin'], 'rate_key' => $config['rate_key'], 'telegram' => $telegram, 'sheets' => $sheets];
}

function bazilic_validate_lead(array $body, ?DateTimeImmutable $now = null): array
{
    if (array_key_exists('website', $body) && $body['website'] !== '') {
        throw new InvalidArgumentException('website');
    }
    if (array_key_exists('contactMethod', $body) && !in_array($body['contactMethod'], ['message', 'callback'], true)) {
        throw new InvalidArgumentException('contactMethod');
    }
    foreach (['requestId', 'house', 'checkin', 'checkout', 'name', 'phone'] as $field) {
        if (!is_string($body[$field] ?? null)) {
            throw new InvalidArgumentException($field);
        }
    }
    if (!bazilic_lead_request_id($body['requestId'])) {
        throw new InvalidArgumentException('requestId');
    }
    if (!in_array($body['house'], BAZILIC_HOUSES, true)) {
        throw new InvalidArgumentException('house');
    }

    $samara = new DateTimeZone('Europe/Samara');
    $today = ($now ?? new DateTimeImmutable('now', $samara))->setTimezone($samara)->format('Y-m-d');
    foreach (['checkin', 'checkout'] as $field) {
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $body[$field], $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException($field);
        }
    }
    if ($body['checkin'] < $today || $body['checkout'] <= $body['checkin']) {
        throw new InvalidArgumentException('dates');
    }

    $name = trim($body['name']);
    if (!preg_match('/\A[^\p{C}\p{Zl}\p{Zp}]{1,80}\z/uD', $name) || !preg_match('/\p{L}/u', $name)) {
        throw new InvalidArgumentException('name');
    }
    $phone = preg_replace('/[\p{Z}\s()-]/u', '', $body['phone']);
    if (!is_string($phone) || !preg_match('/\A\+?[0-9]{7,15}\z/D', $phone)) {
        throw new InvalidArgumentException('phone');
    }
    $addons = $body['addons'] ?? null;
    if (!is_array($addons) || !array_is_list($addons) || count($addons) > count(BAZILIC_ADDONS)) {
        throw new InvalidArgumentException('addons');
    }
    foreach ($addons as $addon) {
        if (!in_array($addon, BAZILIC_ADDONS, true)) {
            throw new InvalidArgumentException('addons');
        }
    }

    $lead = [
        'requestId' => strtolower($body['requestId']),
        'house' => $body['house'],
        'checkin' => $body['checkin'],
        'checkout' => $body['checkout'],
        'name' => $name,
        'phone' => $phone,
        'addons' => array_values(array_intersect(BAZILIC_ADDONS, $addons)),
    ];
    // Keep the original payload for ordinary bookings so stored request digests still match.
    if (($body['contactMethod'] ?? null) === 'callback') {
        $lead['contactMethod'] = 'callback';
    }
    return $lead;
}

function bazilic_lead_request_id(string $id): bool
{
    return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD', $id) === 1;
}

function bazilic_lead_db(string $directory, string $filename = 'booking.sqlite'): PDO
{
    umask(0077);
    $db = new PDO('sqlite:' . $directory . '/' . $filename, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 3000');
    $db->exec('PRAGMA synchronous = FULL');
    $db->exec('PRAGMA secure_delete = ON');
    $db->exec('CREATE TABLE IF NOT EXISTS leads (
        id TEXT PRIMARY KEY, digest TEXT NOT NULL, received INTEGER NOT NULL,
        payload TEXT, completed INTEGER
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS deliveries (
        lead_id TEXT NOT NULL, channel TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
        due INTEGER NOT NULL, sent INTEGER, failed INTEGER, PRIMARY KEY (lead_id, channel)
    )');
    $columns = array_column($db->query('PRAGMA table_info(deliveries)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('failed', $columns, true)) {
        $db->exec('ALTER TABLE deliveries ADD COLUMN failed INTEGER');
    }
    $db->exec('CREATE INDEX IF NOT EXISTS delivery_schedule ON deliveries (sent, due)');
    $db->exec('CREATE TABLE IF NOT EXISTS recent (source TEXT NOT NULL, received INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS recent_by_time ON recent (received)');
    return $db;
}

function bazilic_receive(PDO $db, array $config, array $lead, string $address): string
{
    $now = time();
    $payload = json_encode($lead, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $digest = hash_hmac('sha256', $payload, $config['rate_key']);
    $source = hash_hmac('sha256', $address, $config['rate_key']);
    $db->exec('BEGIN IMMEDIATE');

    try {
        $check = $db->prepare('SELECT digest FROM leads WHERE id = ?');
        $check->execute([$lead['requestId']]);
        $existing = $check->fetchColumn();
        $check->closeCursor();
        if ($existing !== false) {
            $db->exec('COMMIT');
            return hash_equals($existing, $digest) ? 'accepted' : 'conflict';
        }

        $delete = $db->prepare('DELETE FROM recent WHERE received < ?');
        $delete->execute([$now - 3600]);
        $limit = $db->prepare('SELECT COUNT(*), SUM(CASE WHEN source = ? THEN 1 ELSE 0 END) FROM recent');
        $limit->execute([$source]);
        [$total, $perSource] = $limit->fetch(PDO::FETCH_NUM);
        $limit->closeCursor();
        if ($total >= 100 || $perSource >= 5) {
            $db->exec('COMMIT');
            return 'rate';
        }
        if ((int) $db->query('SELECT COUNT(*) FROM leads WHERE completed IS NULL')->fetchColumn() >= 500) {
            $db->exec('COMMIT');
            return 'full';
        }

        $insert = $db->prepare('INSERT INTO leads (id, digest, received, payload) VALUES (?, ?, ?, ?)');
        $insert->execute([$lead['requestId'], $digest, $now, $payload]);
        $delivery = $db->prepare('INSERT INTO deliveries (lead_id, channel, due) VALUES (?, ?, ?)');
        foreach (['sheets', 'telegram'] as $channel) {
            if ($config[$channel] !== null) {
                $delivery->execute([$lead['requestId'], $channel, $now]);
            }
        }
        $rate = $db->prepare('INSERT INTO recent (source, received) VALUES (?, ?)');
        $rate->execute([$source, $now]);
        $db->exec('COMMIT');
        return 'accepted';
    } catch (Throwable $exception) {
        $db->exec('ROLLBACK');
        throw $exception;
    }
}

function bazilic_lead_telegram_text(array $lead, string $heading = 'Новая заявка БАЗИЛИК'): string
{
    $lines = [
        $heading,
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
    return implode("\n", $lines);
}

function bazilic_prune_leads(PDO $db, int $now): void
{
    $db->beginTransaction();
    try {
        $cutoff = $now - 604800;
        $cleanup = $db->prepare('DELETE FROM deliveries WHERE lead_id IN (SELECT id FROM leads WHERE completed < ? OR (completed IS NULL AND received < ?))');
        $cleanup->execute([$cutoff, $cutoff]);
        $cleanup = $db->prepare('DELETE FROM leads WHERE completed < ? OR (completed IS NULL AND received < ?)');
        $cleanup->execute([$cutoff, $cutoff]);
        $cleanup = $db->prepare('DELETE FROM recent WHERE received < ?');
        $cleanup->execute([$now - 3600]);
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollBack();
        throw $exception;
    }
}
