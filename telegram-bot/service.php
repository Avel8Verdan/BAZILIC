<?php

declare(strict_types=1);

require_once __DIR__ . '/conversation.php';

function bazilic_telegram_id(mixed $value, bool $positive = false): ?string
{
    if (!is_int($value) && !is_string($value)) {
        return null;
    }
    $id = (string) $value;
    $pattern = $positive ? '/\A[1-9][0-9]{0,15}\z/' : '/\A-?[1-9][0-9]{0,15}\z/';
    return preg_match($pattern, $id) ? $id : null;
}

/** @return list<string> */
function bazilic_telegram_admin_ids(array $config): array
{
    $candidates = [$config['admin_user_id'] ?? null];
    if (is_array($config['admin_user_ids'] ?? null)) {
        foreach ($config['admin_user_ids'] as $candidate) {
            $candidates[] = $candidate;
        }
    }
    $ids = [];
    foreach ($candidates as $candidate) {
        $id = bazilic_telegram_id($candidate, true);
        if ($id !== null && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    return $ids;
}

function bazilic_telegram_is_admin(string $actorId, array $config): bool
{
    $normalized = bazilic_telegram_id($actorId, true);
    return $normalized !== null && in_array($normalized, bazilic_telegram_admin_ids($config), true);
}

function bazilic_telegram_open(string $directory): PDO
{
    $db = new PDO('sqlite:' . $directory . '/state.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 4500');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS updates (id INTEGER PRIMARY KEY, received_at INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS tickets(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            chat_id TEXT NOT NULL, topic_id INTEGER NOT NULL,
            category TEXT NOT NULL, question TEXT NOT NULL,
            human_requested INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
            status TEXT NOT NULL CHECK (status IN ('open','closed')) DEFAULT 'open'
        );
        CREATE UNIQUE INDEX IF NOT EXISTS one_open_ticket
            ON tickets(chat_id, topic_id) WHERE status = 'open';
        CREATE INDEX IF NOT EXISTS ticket_history ON tickets(chat_id, topic_id, id DESC);
        CREATE TABLE IF NOT EXISTS outbox(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            chat_id TEXT NOT NULL, topic_id INTEGER NOT NULL, message TEXT NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0, available_at INTEGER NOT NULL,
            status TEXT NOT NULL CHECK (status IN ('pending','failed')) DEFAULT 'pending',
            created_at INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS due_messages ON outbox(status, available_at, id);
        CREATE TABLE IF NOT EXISTS rate(
            chat_id TEXT NOT NULL, topic_id INTEGER NOT NULL,
            started_at INTEGER NOT NULL, count INTEGER NOT NULL,
            PRIMARY KEY (chat_id, topic_id)
        );
    SQL);
    return $db;
}

function bazilic_telegram_queue(PDO $db, string $chatId, int $topicId, string $text, int $now): void
{
    $queue = $db->prepare('INSERT INTO outbox (chat_id, topic_id, message, available_at, created_at) VALUES (?, ?, ?, ?, ?)');
    $queue->execute([$chatId, $topicId, $text, $now, $now]);
}

function bazilic_telegram_clip(string $text, int $limit): string
{
    $clean = preg_replace('/[^\P{C}\n\t]/u', '', trim($text)) ?? '';
    preg_match('/\A.{0,' . $limit . '}/us', $clean, $match);
    return $match[0] ?? '';
}

function bazilic_telegram_question(string $text): string
{
    $text = preg_replace('/(?:\+?\d[ \t().-]*){9,}\d/u', '[номер скрыт]', $text) ?? '';
    $text = preg_replace('/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i', '[адрес скрыт]', $text) ?? '';
    return bazilic_telegram_clip($text, 700) ?: 'Вложение или сообщение без текста. Попросите гостя описать вопрос словами.';
}

function bazilic_telegram_ticket(PDO $db, string $chatId, int $topicId): ?array
{
    $query = $db->prepare('SELECT * FROM tickets WHERE chat_id = ? AND topic_id = ? ORDER BY id DESC LIMIT 1');
    $query->execute([$chatId, $topicId]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

function bazilic_telegram_category(string $category): string
{
    return match ($category) {
        'booking' => 'Даты и стоимость',
        'human' => 'Гость просит администратора',
        'arrival' => 'Срочно · помощь с въездом или заездом',
        'safety' => 'Срочно · возможная угроза жизни или здоровью',
        'payment' => 'Оплата, перенос или возврат',
        'sensitive' => 'Вопрос с конфиденциальными данными',
        'details' => 'Требуется проверка администратором',
        'attachment' => 'Сообщение с вложением',
        default => 'Вопрос вне справки бота',
    };
}

function bazilic_telegram_group_suffix(array $config): string
{
    $username = $config['bot_username'] ?? '';
    return str_starts_with($config['admin_chat_id'], '-') && $username !== '' ? '@' . $username : '';
}

function bazilic_telegram_owner_notice(PDO $db, array $config, int $id, string $headline, string $category, int $now): void
{
    $local = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Europe/Samara'));
    $time = $local->format('d.m.Y H:i') . ' (Самара)';
    $label = bazilic_telegram_category($category);
    $suffix = bazilic_telegram_group_suffix($config);
    bazilic_telegram_queue($db, $config['admin_chat_id'], 0,
        "БАЗИЛИК · $headline №$id\n$label\n$time\n\n/ticket$suffix $id — прочитать запрос\n/reply$suffix $id текст — ответить\n/close$suffix $id — закрыть", $now);
}

function bazilic_telegram_reply_ticket_id(array $message, array $config): ?int
{
    $replyTo = $message['reply_to_message'] ?? null;
    if (!is_array($replyTo)) {
        return null;
    }
    $replyFrom = $replyTo['from'] ?? null;
    if (is_array($replyFrom) && ($replyFrom['is_bot'] ?? null) === false) {
        return null;
    }
    $replyText = trim(is_string($replyTo['text'] ?? null)
        ? $replyTo['text']
        : (is_string($replyTo['caption'] ?? null) ? $replyTo['caption'] : ''));
    if ($replyText === ''
        || preg_match('/\A(?:Новая\s+заявка(?![\pL\pN_])[^\r\n]*\R№\s*[0-9a-f-]+|Заявка\s+№\s*[0-9a-f-]+|БАЗИЛИК\s+·\s+сообщение\s+#)/iu', $replyText) === 1
        || preg_match('/\A(?:Правки\s+сайта\s+БАЗИЛИК|Черновик\s+правки|Предпросмотр\s+правки|Тестовая\s+версия\s+готова|Уточните\s+правку|Редактор\s+сайта)(?![\pL\pN_])/iu', $replyText) === 1) {
        return null;
    }
    if (preg_match('/\AБАЗИЛИК\s+·\s+[^\r\n]*(?<!\pL)запрос(?:а|у)?\s+№([1-9][0-9]{0,14})(?!\d)/iu', $replyText, $match) === 1) {
        return (int) $match[1];
    }
    if (preg_match('/\A(?:Номер\s+запроса|Запрос)\s+№([1-9][0-9]{0,14})(?!\d)/iu', $replyText, $match) === 1) {
        return (int) $match[1];
    }
    if (preg_match('/\A(?:Формат:[ \t]+)?\/reply(?:@([A-Za-z0-9_]+))?[ \t]+([1-9][0-9]{0,14})(?!\d)(?:[ \t]+[^\r\n]*)?\z/iu', $replyText, $match) === 1) {
        $botUsername = (string) ($config['bot_username'] ?? '');
        if (($match[1] ?? '') !== '' && $botUsername !== '' && strcasecmp($match[1], $botUsername) !== 0) {
            return null;
        }
        return (int) $match[2];
    }
    return null;
}

function bazilic_telegram_operator(PDO $db, array $config, string $text, int $now, array $message = []): void
{
    if ($message !== []) {
        $sender = $message['from'] ?? null;
        if (isset($message['sender_chat']) || (is_array($sender) && ($sender['is_bot'] ?? false) === true)) {
            return;
        }
        if (array_key_exists('from', $message) || array_key_exists('chat', $message)) {
            $actorId = is_array($sender) ? bazilic_telegram_id($sender['id'] ?? null, true) : null;
            if ($actorId === null || !bazilic_telegram_is_admin($actorId, $config)) {
                return;
            }
            if (isset($message['chat'])
                && bazilic_telegram_id($message['chat']['id'] ?? null) !== bazilic_telegram_id($config['admin_chat_id'] ?? null)) {
                return;
            }
        }
    }
    $reply = static fn(string $replyText) => bazilic_telegram_queue($db, $config['admin_chat_id'], 0, $replyText, $now);
    $suffix = bazilic_telegram_group_suffix($config);
    $help = "Команды администратора БАЗИЛИКа\n/queue$suffix — открытые запросы\n/ticket$suffix 123 — прочитать запрос\n/reply$suffix 123 ваш ответ — ответить гостю\n/close$suffix 123 — закрыть запрос";
    $trimmed = trim($text);
    $isCommand = str_starts_with($trimmed, '/');
    $command = '';
    $id = 0;
    $answerText = '';
    if (preg_match('/\A\/(queue|ticket|reply|close)(?:@[A-Za-z0-9_]+)?(?:[ \t]+([1-9][0-9]{0,14}))?(?:[ \t]+([\s\S]+))?\z/i', $trimmed, $parts)) {
        $command = strtolower($parts[1]);
        $id = isset($parts[2]) ? (int) $parts[2] : 0;
        $answerText = $parts[3] ?? '';
    } elseif (!$isCommand && ($swipeId = bazilic_telegram_reply_ticket_id($message, $config)) !== null) {
        $command = 'reply';
        $id = $swipeId;
        $answerText = $trimmed;
    } else {
        if ($suffix === '' || preg_match('/\A\/(?:start|help)(?:@[A-Za-z0-9_]+)?\z/i', $trimmed)) {
            $reply($help);
        }
        return;
    }
    if ($command === 'queue') {
        $rows = $db->query("SELECT id, category FROM tickets WHERE status = 'open' ORDER BY id LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
        $failedIds = $db->query("SELECT id FROM outbox WHERE status = 'failed' ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
        $failed = (int) $db->query("SELECT COUNT(*) FROM outbox WHERE status = 'failed'")->fetchColumn();
        $pending = (int) $db->query("SELECT COUNT(*) FROM outbox WHERE status = 'pending'")->fetchColumn();
        $summary = $rows ? implode("\n", array_map(static fn(array $row) => '№' . $row['id'] . ' · ' . bazilic_telegram_category($row['category']), $rows)) : 'Открытых запросов нет.';
        $details = [];
        if ($pending > 0) {
            $details[] = "Ожидают отправки: $pending.";
        }
        if ($failed > 0) {
            $idsLabel = implode(', ', array_map(static fn(mixed $item): string => '#' . (int) $item, $failedIds));
            $details[] = "Ошибок отправки за последние 7 дней: $failed" . ($idsLabel !== '' ? " (последние: $idsLabel)" : '') . '.';
        }
        $reply($summary . ($details !== [] ? "\n" . implode("\n", $details) : ''));
        return;
    }
    if (!$id) {
        $reply($help);
        return;
    }
    $query = $db->prepare('SELECT * FROM tickets WHERE id = ?');
    $query->execute([$id]);
    $ticket = $query->fetch(PDO::FETCH_ASSOC);
    if (!$ticket) {
        $reply("Запрос №$id не найден.");
        return;
    }
    if ($command === 'ticket') {
        $status = $ticket['status'] === 'open' ? 'открыт' : 'закрыт';
        $label = bazilic_telegram_category($ticket['category']);
        $reply("Запрос №$id · $status\n$label\n{$ticket['question']}");
        return;
    }
    if ($ticket['status'] !== 'open') {
        $reply("Запрос №$id уже закрыт.");
        return;
    }
    if ($command === 'reply') {
        $answer = bazilic_telegram_clip(trim($answerText), 2400);
        if ($answer === '') {
            $reply("Формат: /reply$suffix $id текст ответа");
            return;
        }
        bazilic_telegram_queue($db, $ticket['chat_id'], (int) $ticket['topic_id'], "Администратор БАЗИЛИКа · запрос №$id\n\n$answer", $now);
        $db->prepare('UPDATE tickets SET updated_at = ? WHERE id = ?')->execute([$now, $id]);
        $reply("Ответ по запросу №$id поставлен в очередь отправки.");
        return;
    }
    $db->prepare("UPDATE tickets SET status = 'closed', updated_at = ? WHERE id = ?")->execute([$now, $id]);
    bazilic_telegram_queue($db, $ticket['chat_id'], (int) $ticket['topic_id'], "Администратор завершил запрос №$id. Если остались вопросы, напишите их здесь.", $now);
    $reply("Запрос №$id закрыт.");
}

function bazilic_telegram_guest(PDO $db, array $config, string $chatId, int $topicId, string $text, int $now): void
{
    $query = $db->prepare(<<<'SQL'
        INSERT INTO rate (chat_id, topic_id, started_at, count) VALUES (?, ?, ?, 1)
        ON CONFLICT (chat_id, topic_id) DO UPDATE SET
            count = CASE WHEN excluded.started_at - rate.started_at >= 60 THEN 1 ELSE rate.count + 1 END,
            started_at = CASE WHEN excluded.started_at - rate.started_at >= 60 THEN excluded.started_at ELSE rate.started_at END
        RETURNING count
    SQL);
    $query->execute([$chatId, $topicId, $now]);
    $count = (int) $query->fetchColumn();
    $query->closeCursor();
    $reply = static fn(string $message) => bazilic_telegram_queue($db, $chatId, $topicId, $message, $now);
    if ($count > 15) {
        if ($count === 16) {
            $reply('Слишком много сообщений подряд. Пожалуйста, подождите минуту и попробуйте снова.');
        }
        return;
    }

    $decision = bazilic_telegram_decide($text);
    if ($decision['kind'] === 'reply') {
        $reply($decision['text']);
        return;
    }
    $ticket = bazilic_telegram_ticket($db, $chatId, $topicId);
    if ($decision['kind'] === 'status') {
        if (!$ticket) {
            $reply('Запросов администратору ещё нет. Чтобы создать запрос, отправьте /human и кратко опишите вопрос.');
            return;
        }
        $label = $ticket['status'] === 'open' ? 'открыт. Ответ администратора придёт в этот чат' : 'закрыт';
        $reply("Запрос №{$ticket['id']} $label.");
        return;
    }
    $category = $decision['category'];
    $human = $category === 'human';
    $urgent = in_array($category, ['arrival', 'safety'], true);
    $question = $category === 'sensitive'
        ? 'Текст скрыт. Попросите гостя описать запрос без документов, реквизитов и кодов.'
        : bazilic_telegram_question($text);
    if ($ticket && $ticket['status'] === 'open') {
        $id = (int) $ticket['id'];
        if (!preg_match('/\A\/human(?:@[A-Za-z0-9_]+)?\z/i', $text)) {
            $db->prepare('UPDATE tickets SET question = ?, updated_at = ? WHERE id = ?')
                ->execute([bazilic_telegram_clip($ticket['question'] . "\n" . $question, 1400), $now, $id]);
        }
        if ($human && !$ticket['human_requested']) {
            $db->prepare('UPDATE tickets SET human_requested = 1, updated_at = ? WHERE id = ?')->execute([$now, $id]);
            bazilic_telegram_owner_notice($db, $config, $id, 'дополнение к запросу', $category, $now);
        }
        if ($urgent && $ticket['category'] !== 'safety' && $ticket['category'] !== $category) {
            $db->prepare('UPDATE tickets SET category = ?, updated_at = ? WHERE id = ?')->execute([$category, $now, $id]);
            bazilic_telegram_owner_notice($db, $config, $id, 'срочное дополнение к запросу', $category, $now);
        }
        $prefix = $urgent ? $decision['text'] . "\n\n" : '';
        $reply($prefix . "Запрос №$id уже открыт. Ответ администратора придёт в этот чат. /status — проверить статус.");
        return;
    }

    $insert = $db->prepare('INSERT INTO tickets (chat_id, topic_id, category, question, human_requested, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([$chatId, $topicId, $category, $question, (int) $human, $now, $now]);
    $id = (int) $db->lastInsertId();
    $reply($decision['text'] . "\n\nНомер запроса №$id. Ответ администратора придёт в этот чат. /status — проверить статус.");
    bazilic_telegram_owner_notice($db, $config, $id, 'новый запрос', $category, $now);
}

function bazilic_telegram_receive(PDO $db, array $config, array $update, int $now): void
{
    $updateId = $update['update_id'] ?? null;
    $message = $update['message'] ?? null;
    if (!is_int($updateId) || $updateId < 1 || !is_array($message)) {
        return;
    }
    $chat = $message['chat'] ?? null;
    $sender = $message['from'] ?? null;
    if (!is_array($chat) || isset($message['sender_chat']) || (is_array($sender) && ($sender['is_bot'] ?? false) === true)) {
        return;
    }
    $chatId = bazilic_telegram_id($chat['id'] ?? null);
    if ($chatId === null) {
        return;
    }
    $rawText = is_string($message['text'] ?? null) ? $message['text'] : (is_string($message['caption'] ?? null) ? $message['caption'] : '');
    $text = bazilic_telegram_clip($rawText, 2400);
    $actorId = is_array($sender) ? bazilic_telegram_id($sender['id'] ?? null, true) : null;
    $adminRoom = $chatId === bazilic_telegram_id($config['admin_chat_id'] ?? null);
    if ($adminRoom && ($actorId === null || !bazilic_telegram_is_admin($actorId, $config))) {
        return;
    }
    if (preg_match('/\A\/[A-Za-z0-9_]+@([A-Za-z0-9_]+)(?=\s|\z)/', $text, $address)
        && strcasecmp($address[1], $config['bot_username'] ?? '') !== 0) {
        return;
    }
    $topicId = 0;
    if (!$adminRoom && ($chat['is_direct_messages'] ?? false) === true) {
        $topic = $message['direct_messages_topic'] ?? null;
        $topicId = is_array($topic) ? ($topic['topic_id'] ?? null) : null;
        if ($chatId !== ($config['channel_dm_chat_id'] ?? null) || !is_int($topicId) || $topicId < 1) {
            return;
        }
    } elseif (!$adminRoom && (($chat['type'] ?? null) !== 'private' || $actorId !== $chatId)) {
        return;
    }

    $db->beginTransaction();
    try {
        $record = $db->prepare('INSERT OR IGNORE INTO updates (id, received_at) VALUES (?, ?)');
        $record->execute([$updateId, $now]);
        if ($record->rowCount() === 1) {
            if ($adminRoom) {
                bazilic_telegram_operator($db, $config, $text, $now, $message);
            } else {
                bazilic_telegram_guest($db, $config, $chatId, $topicId, $text, $now);
            }
        }
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollBack();
        throw $exception;
    }
}

function bazilic_telegram_prune(PDO $db, int $now): void
{
    $old = $now - 7 * 86400;
    $db->prepare('DELETE FROM updates WHERE received_at < ?')->execute([$old]);
    $db->prepare('DELETE FROM rate WHERE started_at < ?')->execute([$old]);
    $db->prepare('DELETE FROM outbox WHERE created_at < ?')->execute([$old]);
    $db->prepare('DELETE FROM tickets WHERE updated_at < ?')->execute([$now - 30 * 86400]);
}
