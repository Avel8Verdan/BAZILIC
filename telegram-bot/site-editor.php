<?php

declare(strict_types=1);

require_once __DIR__ . '/service.php';

const BAZILIC_SITE_EDITOR_REQUEST_LIMIT = 2000;

function bazilic_site_editor_read(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $raw = file_get_contents($path, false, null, 0, 1048577);
    if ($raw === false || strlen($raw) > 1048576) {
        throw new RuntimeException('Site editor state could not be read');
    }
    $value = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    return is_array($value) ? $value : null;
}

function bazilic_site_editor_write(string $path, array $value): void
{
    $payload = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $temporary = tempnam(dirname($path), '.editor-');
    if ($temporary === false) {
        throw new RuntimeException('Site editor state is unavailable');
    }
    try {
        if (!chmod($temporary, 0600) || file_put_contents($temporary, $payload) !== strlen($payload)
            || !rename($temporary, $path)) {
            throw new RuntimeException('Site editor state could not be saved');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function bazilic_site_editor_lock(string $directory, callable $action): mixed
{
    $editor = $directory . '/site-editor';
    foreach ([$editor, $editor . '/drafts', $editor . '/replies'] as $path) {
        if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
            throw new RuntimeException('Site editor directory is unavailable');
        }
    }
    $lock = fopen($editor . '/.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Site editor lock is unavailable');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Site editor lock failed');
        }
        return $action($editor);
    } finally {
        fclose($lock);
    }
}

function bazilic_site_editor_identity(array $message, array $sender, array $config): ?array
{
    $chat = $message['chat'] ?? [];
    $chatId = bazilic_telegram_id($chat['id'] ?? null);
    $userId = bazilic_telegram_id($sender['id'] ?? null, true);
    if ($chatId === null || $userId === null || !str_starts_with($chatId, '-')
        || !in_array($chat['type'] ?? null, ['group', 'supergroup'], true)
        || $chatId !== bazilic_telegram_id($config['admin_chat_id'] ?? null)
        || !bazilic_telegram_is_admin($userId, $config)
        || isset($message['sender_chat']) || ($sender['is_bot'] ?? false)) {
        return null;
    }
    $thread = ($message['is_topic_message'] ?? false) ? ($message['message_thread_id'] ?? 0) : 0;
    return ['chat_id' => $chatId, 'user_id' => $userId, 'thread_id' => is_int($thread) && $thread > 0 ? $thread : 0];
}

function bazilic_site_editor_send(callable $telegram, array $draft, string $text, array $markup = [], ?int $reply = null): int
{
    $payload = [
        'chat_id' => $draft['chat_id'],
        'text' => $text,
        'link_preview_options' => ['is_disabled' => true],
    ];
    if ($draft['thread_id'] > 0) {
        $payload['message_thread_id'] = $draft['thread_id'];
    }
    if ($markup !== []) {
        $payload['reply_markup'] = $markup;
    }
    if ($reply !== null) {
        $payload['reply_parameters'] = ['message_id' => $reply, 'allow_sending_without_reply' => true];
    }
    $result = $telegram('sendMessage', $payload);
    $id = $result['message_id'] ?? null;
    if (!is_int($id) || $id < 1) {
        throw new RuntimeException('Telegram did not return the site editor message ID');
    }
    return $id;
}

function bazilic_site_editor_keyboard(array $draft, array $rows): array
{
    return ['inline_keyboard' => array_map(static function (array $row) use ($draft): array {
        $buttons = [];
        foreach ($row as $action => $label) {
            $buttons[] = ['text' => $label, 'callback_data' => 'site:' . $draft['id'] . ':' . $action];
        }
        return $buttons;
    }, $rows)];
}

function bazilic_site_editor_advanced_enabled(string $editor, array $config): bool
{
    if (($config['site_editor_advanced_enabled'] ?? false) === true) {
        return true;
    }
    try {
        return (bazilic_site_editor_read($editor . '/advanced-enabled.json')['enabled'] ?? false) === true;
    } catch (JsonException | RuntimeException) {
        return false;
    }
}

function bazilic_site_editor_menu(array &$draft, callable $telegram, bool $advanced = false): void
{
    $text = "Правки сайта БАЗИЛИК\nВыберите тип правки. Сначала появится черновик для проверки.";
    if (($draft['request'] ?? '') !== '') {
        $text .= "\n\nВаш запрос\n" . $draft['request'];
    }
    $rows = [['kind_text' => 'Текст', 'kind_photo' => 'Фотографии']];
    if ($advanced) {
        $rows[] = ['kind_advanced' => 'Произвольная правка'];
    }
    $rows[] = ['cancel' => 'Отменить'];
    $draft['state'] = 'menu';
    $draft['card_message_id'] = bazilic_site_editor_send($telegram, $draft, $text, bazilic_site_editor_keyboard($draft, $rows),
        $draft['source_message_id']);
}

function bazilic_site_editor_advanced_text(string $input): string
{
    $normalized = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $input);
    return trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F-\x9F\p{Cf}]/u', '', $normalized) ?? '');
}

function bazilic_site_editor_advanced_prompt(array &$draft, callable $telegram, int $reply, string $error = ''): void
{
    $draft['state'] = 'advanced_input';
    $text = 'Опишите, что и где изменить. Например, «Сделай меню компактнее при прокрутке». До 2000 знаков.';
    if ($error !== '') {
        $text = $error . "\n\n" . $text;
    }
    $draft['card_message_id'] = bazilic_site_editor_send($telegram, $draft,
        $text . "\n\nЧтобы закрыть черновик, ответьте «отмена».", ['force_reply' => true, 'selective' => true], $reply);
}

function bazilic_site_editor_advanced_queue(array &$draft, callable $telegram, string $request, int $reply): void
{
    if ($request === '' || mb_strlen($request, 'UTF-8') > BAZILIC_SITE_EDITOR_REQUEST_LIMIT) {
        throw new InvalidArgumentException('Опишите правку в пределах 2000 знаков.');
    }
    $draft['request'] = $request;
    $draft['state'] = 'advanced_queued';
    unset($draft['question']);
    $draft['card_message_id'] = bazilic_site_editor_send($telegram, $draft,
        'Запрос принят. Когда тестовая версия будет готова, здесь появится ссылка для проверки.',
        bazilic_site_editor_keyboard($draft, [['cancel' => 'Отменить']]), $reply);
}

function bazilic_site_editor_advanced_url(mixed $url): bool
{
    return is_string($url) && preg_match('~\Ahttps://staging\.bazilic63\.ru/site-preview/[a-f0-9]{32}/\z~', $url) === 1;
}

function bazilic_site_editor_advanced_card(callable $telegram, array &$draft): void
{
    if (!bazilic_site_editor_advanced_url($draft['preview_url'] ?? null)) {
        throw new InvalidArgumentException('Invalid site preview URL');
    }
    $summary = bazilic_telegram_clip(bazilic_site_editor_advanced_text((string) ($draft['summary'] ?? '')), 1500);
    $text = 'Тестовая версия готова.' . ($summary !== '' ? "\n\n" . $summary : '')
        . "\n\nОткройте предпросмотр и проверьте правку перед публикацией.";
    $markup = bazilic_site_editor_keyboard($draft, [['approve_advanced' => 'Опубликовать', 'cancel' => 'Отменить']]);
    array_unshift($markup['inline_keyboard'], [['text' => 'Предпросмотр', 'url' => $draft['preview_url']]]);
    $draft['card_message_id'] = bazilic_site_editor_send($telegram, $draft, $text, $markup, $draft['source_message_id']);
    $draft['state'] = 'advanced_ready';
}

function bazilic_site_editor_advanced_question(callable $telegram, array &$draft, string $error = '', ?int $reply = null): void
{
    $question = bazilic_telegram_clip(bazilic_site_editor_advanced_text((string) ($draft['question'] ?? '')), 600);
    if ($question === '') {
        throw new InvalidArgumentException('Site editor clarification is empty');
    }
    $text = "Уточните правку\n\n$question\n\nОтветьте на это сообщение. Чтобы закрыть черновик, напишите «отмена».";
    $draft['card_message_id'] = bazilic_site_editor_send($telegram, $draft, $error === '' ? $text : "$error\n\n$text",
        ['force_reply' => true, 'selective' => true], $reply ?? $draft['source_message_id']);
    $draft['state'] = 'advanced_question';
}

function bazilic_site_editor_advanced_receive(array &$draft, callable $telegram, string $input, int $id): void
{
    $answer = bazilic_site_editor_advanced_text($input);
    $clarify = $draft['state'] === 'advanced_question';
    try {
        if ($answer === '') {
            throw new InvalidArgumentException('Пришлите описание или уточнение текстом.');
        }
        $request = $clarify ? $draft['request'] . "\n\nУточнение\n" . $answer : $answer;
        bazilic_site_editor_advanced_queue($draft, $telegram, $request, $id);
    } catch (InvalidArgumentException $error) {
        if ($clarify) {
            bazilic_site_editor_advanced_question($telegram, $draft, $error->getMessage(), $id);
        } else {
            bazilic_site_editor_advanced_prompt($draft, $telegram, $id, $error->getMessage());
        }
    }
}

function bazilic_site_editor_targets(array &$draft, array $catalog, string $kind, callable $telegram): void
{
    $rows = [];
    foreach ($catalog['targets'] as $key => $target) {
        if (($target['kind'] ?? null) === $kind && preg_match('/\A[a-z0-9_]{1,25}\z/', (string) $key)) {
            $rows[] = ['target_' . $key => $target['label']];
        }
    }
    $rows[] = ['menu' => 'Назад', 'cancel' => 'Отменить'];
    $draft['state'] = 'target';
    $draft['kind'] = $kind;
    $text = $kind === 'text' ? 'В каком блоке изменить текст?' : 'В какой галерее изменить фотографии?';
    $draft['card_message_id'] = bazilic_site_editor_send($telegram, $draft, $text, bazilic_site_editor_keyboard($draft, $rows));
}

function bazilic_site_editor_actions(array &$draft, array $catalog, string $key, callable $telegram): void
{
    $draft['state'] = 'action';
    $draft['target'] = $key;
    $label = $catalog['targets'][$key]['label'];
    $draft['card_message_id'] = bazilic_site_editor_send($telegram, $draft, $label . "\nКакую правку сделать?",
        bazilic_site_editor_keyboard($draft, [
            ['replace' => 'Заменить', 'add' => 'Добавить'], ['reorder' => 'Изменить порядок'],
            ['back' => 'Назад', 'cancel' => 'Отменить'],
        ]));
}

function bazilic_site_editor_items(array $target): string
{
    $lines = [];
    foreach (array_slice($target['items'], 0, 24) as $index => $item) {
        $label = ($item['type'] ?? '') === 'heading' ? 'Заголовок · ' : '';
        $value = preg_replace('/\s+/u', ' ', $item['text'] ?? $item['caption'] ?? '') ?? '';
        $lines[] = ($index + 1) . '. ' . $label . bazilic_telegram_clip($value, 92);
    }
    if (count($target['items']) > 24) {
        $lines[] = 'Всего позиций ' . count($target['items']) . '.';
    }
    return implode("\n", $lines);
}

function bazilic_site_editor_prompt(array &$draft, array $catalog, string $operation, callable $telegram, int $reply, string $error = ''): void
{
    $target = $catalog['targets'][$draft['target']];
    $format = match ($draft['kind'] . '_' . $operation) {
        'text_replace' => 'Ответьте номером и новым текстом через |. Пример: 2 | Ваш текст',
        'text_add' => 'Ответьте позицией нового абзаца и текстом через |. Пример: 2 | Ваш текст. Можно написать «в конец | Ваш текст».',
        'text_reorder' => 'Ответьте двумя номерами через |. Сначала текущая позиция абзаца, потом его новая позиция. Пример: 3 | 2',
        'photo_replace' => 'Прикрепите JPG, PNG или WebP до 12 МБ ответом на это сообщение. В подписи укажите номер снимка. Пример: 2. Для новой подписи: 2 | Терраса.',
        'photo_add' => 'Прикрепите JPG, PNG или WebP до 12 МБ ответом на это сообщение. В подписи укажите позицию и описание. Пример: 2 | Терраса. Можно написать «в конец | Терраса».',
        'photo_reorder' => 'Ответьте двумя номерами через |. Сначала текущая позиция снимка, потом его новая позиция. Пример: 3 | 1',
    };
    $list = bazilic_site_editor_items($target);
    $draft['state'] = 'input';
    $draft['operation'] = $operation;
    $draft['card_message_id'] = bazilic_site_editor_send($telegram, $draft,
        ($error === '' ? '' : $error . "\n\n") . $target['label'] . "\n$list\n\n$format\n\nЧтобы закрыть черновик, ответьте «отмена».",
        ['force_reply' => true, 'selective' => true], $reply);
}

function bazilic_site_editor_attachment(array $message): string
{
    $file = $message['document'] ?? null;
    if ($file !== null) {
        if (!is_array($file) || !in_array($file['mime_type'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new InvalidArgumentException('Подойдут JPG, PNG и WebP.');
        }
    } else {
        $photos = $message['photo'] ?? [];
        $file = is_array($photos) && $photos !== [] ? end($photos) : null;
    }
    $id = $file['file_id'] ?? '';
    $size = $file['file_size'] ?? 0;
    if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{10,512}\z/', $id) || !is_int($size) || $size < 1 || $size > 12 * 1024 * 1024) {
        throw new InvalidArgumentException('Прикрепите снимок размером до 12 МБ.');
    }
    return $id;
}

function bazilic_site_editor_patch(array $draft, array $catalog, string $input, array $message): array
{
    $target = $catalog['targets'][$draft['target']];
    $kind = $draft['kind'];
    $operation = $draft['operation'];
    $count = count($target['items']);
    $input = trim($input);
    $parts = explode('|', $input, 2);
    $rawPosition = trim($parts[0]);
    $value = trim($parts[1] ?? '');
    $position = preg_match('/\A[1-9][0-9]{0,2}\z/', $rawPosition) ? (int) $rawPosition : null;
    if ($operation === 'add' && mb_strtolower($rawPosition, 'UTF-8') === 'в конец') {
        $position = $count + 1;
    }
    $maxPosition = $operation === 'add' ? $count + 1 : $count;
    if ($position === null || $position > $maxPosition) {
        throw new InvalidArgumentException('Укажите позицию от 1 до ' . $maxPosition . '.');
    }
    $patch = ['op' => $kind . '_' . $operation, 'target' => $draft['target'], 'position' => $position];
    if ($operation === 'reorder') {
        $destination = preg_match('/\A[1-9][0-9]{0,2}\z/', $value) ? (int) $value : null;
        if ($destination === null || $destination > $count || $destination === $position) {
            throw new InvalidArgumentException('Укажите разные действующие номера через |.');
        }
        if ($kind === 'text') {
            foreach (array_slice($target['items'], min($position, $destination) - 1, abs($destination - $position) + 1) as $item) {
                if (($item['type'] ?? '') !== 'paragraph') {
                    throw new InvalidArgumentException('Перемещать можно только соседние абзацы в пределах одного раздела.');
                }
            }
        }
        $patch['destination'] = $destination;
        return $patch;
    }
    if ($kind === 'photo') {
        if ($value === '' && $operation === 'add') {
            $value = $target['label'] . ' · фото';
        }
        if (mb_strlen($value, 'UTF-8') > 120 || preg_match('/[\p{C}\r\n]/u', $value)) {
            throw new InvalidArgumentException('Укажите подпись в одну строку, до 120 знаков.');
        }
        if ($value !== '') {
            $patch['caption'] = $value;
        }
        $patch['file_id'] = bazilic_site_editor_attachment($message);
        return $patch;
    }
    if ($operation === 'add' && $position <= $count && ($target['items'][$position - 1]['type'] ?? '') !== 'paragraph') {
        throw new InvalidArgumentException('Укажите позицию перед существующим абзацем или напишите «в конец».');
    }
    if ($value === '' || mb_strlen($value, 'UTF-8') > 1000 || preg_match('/[\p{C}\r\n]/u', $value)) {
        throw new InvalidArgumentException('Напишите текст одной строкой, от 1 до 1000 знаков.');
    }
    if ($operation === 'replace' && $value === ($target['items'][$position - 1]['text'] ?? null)) {
        throw new InvalidArgumentException('Такой текст уже опубликован. Введите новое значение.');
    }
    $patch['text'] = $value;
    return $patch;
}

function bazilic_site_editor_diff(array $patch, array $target): string
{
    $heading = $target['label'];
    $items = $target['items'];
    $index = $patch['position'] - 1;
    $type = explode('_', $patch['op'], 2)[1];
    if ($type === 'reorder') {
        $moved = array_splice($items, $index, 1);
        array_splice($items, $patch['destination'] - 1, 0, $moved);
        return "$heading\nПеремещение с позиции {$patch['position']} на {$patch['destination']}.\n\nБыло\n"
            . bazilic_telegram_clip(bazilic_site_editor_items($target), 1400) . "\n\nБудет\n"
            . bazilic_telegram_clip(bazilic_site_editor_items(array_replace($target, ['items' => $items])), 1400);
    }
    $old = $items[$index]['text'] ?? $items[$index]['caption'] ?? '';
    $new = $patch['text'] ?? $patch['caption'] ?? $old;
    if (isset($patch['file_id'])) {
        $new = 'Прикреплённая фотография' . ($new === '' ? '' : " · $new");
    }
    if ($type === 'add') {
        return "$heading\nДобавление на позицию {$patch['position']}.\n\nБудет добавлено\n$new"
            . ($old === '' ? '' : "\n\nПеред текущей позицией\n$old");
    }
    return "$heading\nЗамена на позиции {$patch['position']}.\n\nБыло\n$old\n\nБудет\n$new";
}

function bazilic_site_editor_draft(array &$draft, array $catalog, array $patch, callable $telegram, int $inputMessage): void
{
    $target = $catalog['targets'][$patch['target']];
    $draft['patch'] = $patch;
    $draft['preview'] = bazilic_site_editor_diff($patch, $target);
    $draft['state'] = 'draft';
    $draft['attachment_message_id'] = isset($patch['file_id']) ? $inputMessage : null;
    $markup = bazilic_site_editor_keyboard($draft, [
        ['preview' => 'Предпросмотр'], ['publish' => 'Опубликовать', 'cancel' => 'Отменить'],
    ]);
    $currentItem = $target['items'][$patch['position'] - 1] ?? [];
    $current = $currentItem['preview_image'] ?? $currentItem['src'] ?? '';
    if (in_array($patch['op'], ['photo_replace', 'photo_reorder'], true)
        && preg_match('~\A/?assets/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.(?:webp|avif|jpe?g|png)(?:\?v=[A-Za-z0-9_-]+)?\z~i', $current)) {
        array_unshift($markup['inline_keyboard'], [['text' => 'Текущее фото', 'url' => 'https://bazilic63.ru/' . ltrim($current, '/')]]);
    }
    $draft['card_message_id'] = bazilic_site_editor_send($telegram, $draft,
        "Черновик правки\n\n{$draft['preview']}\n\nПубликация начнётся после вашего подтверждения.",
        $markup, $inputMessage);
}

/** Shortcuts use the same validator and approval as keyboard-driven edits. */
function bazilic_site_editor_shortcut(string $request, array $catalog): ?array
{
    if (preg_match('/\A(hero|about|house3|house2|spa|gallery|faq|contacts|final)\s+(\d+)\s*(?:→|->)\s*(.+)\z/uis', $request, $match)) {
        return ['text', 'replace', strtolower($match[1]), $match[2] . ' | ' . $match[3]];
    }
    if (preg_match('/\Aфото\s+(75|35)\s+(заменить|добавить|переместить)\s+(.+)\z/uis', $request, $match)) {
        $operation = match (mb_strtolower($match[2], 'UTF-8')) {
            'заменить' => 'replace', 'добавить' => 'add', 'переместить' => 'reorder',
        };
        return ['photo', $operation, $match[1] === '75' ? 'house3_photos' : 'house2_photos', $match[3]];
    }
    if (preg_match('/\A(?:поставь|перемести|сделай)\s+(?:фото|снимок|фотографию)\s+(.{1,80}?)\s+(?:первым|первой|на первое место)\s+в\s+(?:галерее|альбоме)\s+дома\s+(75|35)(?:\s+м[²2])?[.!]?\z/uis', $request, $match)) {
        $target = $match[2] === '75' ? 'house3_photos' : 'house2_photos';
        $label = mb_strtolower(trim($match[1], " \t\n\r\0\x0B\""), 'UTF-8');
        $label = trim(str_replace(['«', '»'], '', $label));
        $stem = preg_match('/\A\p{L}{5,}\z/u', $label) === 1
            ? preg_replace('/(?:ами|ями|ого|ому|ой|ей|ых|их|ый|ий|ом|ем|ая|яя|ов|а|я|ы|и|у|ю|е)\z/u', '', $label)
            : $label;
        $positions = [];
        foreach ($catalog['targets'][$target]['items'] ?? [] as $index => $item) {
            if ($stem !== '' && str_contains(mb_strtolower($item['caption'], 'UTF-8'), $stem)) {
                $positions[] = $index + 1;
            }
        }
        $hint = count($positions) === 1 ? null : 'Уточните, какой снимок поставить первым. Укажите его номер и добавьте «| 1».';
        return ['photo', 'reorder', $target, count($positions) === 1 ? $positions[0] . ' | 1' : '', $hint];
    }
    if (preg_match('/\Aв\s+блоке\s+[«"]([^»"]{1,55})[»"]\s+замен(?:ить|и)\s+текст\s+(\d+)\s+на\s+(.+)\z/uis', $request, $match)) {
        $target = match (mb_strtolower(trim($match[1]), 'UTF-8')) {
            'главный баннер', 'баннер', 'первый экран', 'главный экран' => 'hero',
            'о территории', 'о месте' => 'about',
            'дом 75', 'дом 75 м²', 'дом 75 м2' => 'house3',
            'дом 35', 'дом 35 м²', 'дом 35 м2' => 'house2',
            'спа', 'бассейн и баня', 'бассейн и отдых' => 'spa',
            'галерея', 'территория и отдых' => 'gallery',
            'вопросы', 'условия', 'отзывы и условия', 'условия и вопросы' => 'faq',
            'контакты' => 'contacts',
            'финальный блок', 'заключительный экран' => 'final',
            default => null,
        };
        if ($target !== null) {
            return ['text', 'replace', $target, $match[2] . ' | ' . $match[3]];
        }
    }
    return null;
}

function bazilic_site_editor_save_draft(string $editor, array $draft): void
{
    $draft['updated_at'] = time();
    if (in_array($draft['state'], ['input', 'advanced_input', 'advanced_question'], true)) {
        $reference = $editor . '/replies/' . $draft['card_message_id'] . '.json';
        bazilic_site_editor_write($reference, ['id' => $draft['id']]);
    }
    bazilic_site_editor_write($editor . '/drafts/' . $draft['id'] . '.json', $draft);
}

function bazilic_site_editor_message(string $directory, array $config, array $message, callable $telegram): bool
{
    $sender = $message['from'] ?? null;
    $id = $message['message_id'] ?? null;
    $identity = is_array($sender) ? bazilic_site_editor_identity($message, $sender, $config) : null;
    if ($identity === null || !is_int($id) || $id < 1) {
        return false;
    }
    $input = $message['text'] ?? $message['caption'] ?? '';
    if (!is_string($input)) {
        return false;
    }
    $command = preg_match('/\A\/site(?:@([A-Za-z0-9_]+))?(?:\s+(.*))?\z/isu', trim($input), $match) === 1
        && (($match[1] ?? '') === '' || strcasecmp($match[1], (string) ($config['bot_username'] ?? 'Bazismrbot')) === 0);
    $replyId = $message['reply_to_message']['message_id'] ?? null;
    if (!$command && (!is_int($replyId) || $replyId < 1 || empty($message['reply_to_message']['from']['is_bot']) || str_starts_with($input, '/'))) {
        return false;
    }
    if (!$command && !is_dir($directory . '/site-editor')) {
        return false;
    }
    return bazilic_site_editor_lock($directory, static function (string $editor) use ($identity, $telegram, $message, $input, $id, $command, $match, $replyId, $config): bool {
        $catalog = bazilic_site_editor_read($editor . '/catalog.json');
        if ($command) {
            $draftId = substr(hash('sha256', $identity['chat_id'] . '/' . $id), 0, 24);
            $path = $editor . '/drafts/' . $draftId . '.json';
            if (is_file($path)) {
                return true;
            }
            if (!isset($catalog['version'], $catalog['targets'])) {
                bazilic_site_editor_send($telegram, $identity, 'Каталог сайта загружается. Попробуйте /site через минуту.', [], $id);
                return true;
            }
            $request = trim($match[2] ?? '');
            $draft = $identity + [
                'id' => $draftId, 'base_version' => $catalog['version'], 'source_message_id' => $id,
                'request' => bazilic_telegram_clip($request, 375), 'updated_at' => time(),
            ];
            $shortcut = bazilic_site_editor_shortcut($request, $catalog);
            $advanced = bazilic_site_editor_advanced_enabled($editor, $config);
            if ($shortcut === null || !isset($catalog['targets'][$shortcut[2]])) {
                if ($advanced && $request !== '') {
                    $draft['state'] = 'advanced_input';
                    bazilic_site_editor_advanced_receive($draft, $telegram, $request, $id);
                } else {
                    bazilic_site_editor_menu($draft, $telegram, $advanced);
                }
            } else {
                [$draft['kind'], $draft['operation'], $draft['target'], $value] = $shortcut;
                if (isset($shortcut[4])) {
                    bazilic_site_editor_prompt($draft, $catalog, $draft['operation'], $telegram, $id, $shortcut[4]);
                } else {
                    try {
                        $patch = bazilic_site_editor_patch($draft, $catalog, $value, $message);
                        bazilic_site_editor_draft($draft, $catalog, $patch, $telegram, $id);
                    } catch (InvalidArgumentException $error) {
                        bazilic_site_editor_prompt($draft, $catalog, $draft['operation'], $telegram, $id, $error->getMessage());
                    }
                }
            }
            bazilic_site_editor_save_draft($editor, $draft);
            return true;
        }
        $reference = $editor . '/replies/' . $replyId . '.json';
        $pending = bazilic_site_editor_read($reference);
        $draftId = $pending['id'] ?? null;
        if (!is_string($draftId) || !preg_match('/\A[0-9a-f]{24}\z/', $draftId)) {
            return false;
        }
        $path = $editor . '/drafts/' . $draftId . '.json';
        $draft = bazilic_site_editor_read($path);
        $state = $draft['state'] ?? '';
        if (!in_array($state, ['input', 'advanced_input', 'advanced_question'], true) || $draft['card_message_id'] !== $replyId
            || $draft['chat_id'] !== $identity['chat_id'] || $draft['user_id'] !== $identity['user_id']
            || $draft['thread_id'] !== $identity['thread_id']) {
            return false;
        }
        if (mb_strtolower(trim($input), 'UTF-8') === 'отмена') {
            bazilic_site_editor_send($telegram, $draft, 'Черновик отменён.', [], $id);
            $draft['state'] = 'cancelled';
        } elseif (($catalog['version'] ?? null) !== $draft['base_version'] || $draft['updated_at'] < time() - 172800) {
            bazilic_site_editor_send($telegram, $draft, 'Черновик устарел. Откройте /site, чтобы начать с актуальной версии.', [], $id);
            $draft['state'] = 'cancelled';
        } elseif ($state !== 'input') {
            if (!bazilic_site_editor_advanced_enabled($editor, $config)) {
                bazilic_site_editor_send($telegram, $draft, 'Подготовка тестовых версий сейчас недоступна.', [], $id);
                return true;
            }
            $advancedInput = is_string($message['text'] ?? null) && $message['text'] !== ''
                ? $message['text']
                : (is_string($message['caption'] ?? null) ? $message['caption'] : '');
            bazilic_site_editor_advanced_receive($draft, $telegram, $advancedInput, $id);
        } else {
            try {
                $patch = bazilic_site_editor_patch($draft, $catalog, $input, $message);
                bazilic_site_editor_draft($draft, $catalog, $patch, $telegram, $id);
            } catch (InvalidArgumentException $error) {
                bazilic_site_editor_prompt($draft, $catalog, $draft['operation'], $telegram, $id, $error->getMessage());
            }
        }
        bazilic_site_editor_save_draft($editor, $draft);
        unlink($reference);
        return true;
    });
}

function bazilic_site_editor_callback(string $directory, array $config, array $callback, callable $telegram): bool
{
    $data = $callback['data'] ?? null;
    if (!is_string($data) || !str_starts_with($data, 'site:')) {
        return false;
    }
    $callbackId = $callback['id'] ?? null;
    if (!is_string($callbackId) || $callbackId === '') {
        return true;
    }
    $answer = static function (string $text, bool $alert = false) use ($telegram, $callbackId): void {
        try {
            $telegram('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => $text, 'show_alert' => $alert]);
        } catch (Throwable) {
            // An expired callback cannot undo a queued change.
        }
    };
    $message = $callback['message'] ?? null;
    $sender = $callback['from'] ?? null;
    $identity = is_array($message) && is_array($sender) ? bazilic_site_editor_identity($message, $sender, $config) : null;
    if ($identity === null || !preg_match('/\Asite:([0-9a-f]{24}):([a-z0-9_]{1,32})\z/', $data, $match)) {
        $answer('Правка доступна только оператору сайта.', true);
        return true;
    }
    [, $id, $action] = $match;
    $result = bazilic_site_editor_lock($directory, static function (string $editor) use ($id, $action, $identity, $message, $telegram, $config): array {
        $path = $editor . '/drafts/' . $id . '.json';
        $draft = bazilic_site_editor_read($path);
        if ($draft === null || $draft['chat_id'] !== $identity['chat_id'] || $draft['user_id'] !== $identity['user_id']
            || $draft['thread_id'] !== $identity['thread_id'] || $draft['card_message_id'] !== ($message['message_id'] ?? null)) {
            return ['text' => 'Эта кнопка больше не действует.', 'alert' => true];
        }
        $catalog = bazilic_site_editor_read($editor . '/catalog.json');
        $state = $draft['state'];
        if (!in_array($state, ['menu', 'target', 'action', 'draft', 'advanced_queued', 'advanced_available', 'advanced_processing', 'advanced_candidate', 'advanced_ready'], true)) {
            $inQueue = in_array($state, ['queued', 'advanced_approved'], true);
            return ['text' => $inQueue ? 'Правка уже в очереди на публикацию.' : 'Эта правка закрыта.', 'alert' => true];
        }
        if ($action === 'cancel') {
            $draft['state'] = 'cancelled';
            $notice = 'Черновик отменён.';
        } elseif (($catalog['version'] ?? null) !== $draft['base_version'] || $draft['updated_at'] < time() - 172800) {
            return ['text' => 'Версия черновика устарела. Откройте /site заново.', 'alert' => true];
        } elseif ($state === 'menu' && $action === 'kind_advanced') {
            if (!bazilic_site_editor_advanced_enabled($editor, $config)) {
                return ['text' => 'Подготовка тестовых версий сейчас недоступна.', 'alert' => true];
            }
            $notice = 'Опишите правку ответом на сообщение бота.';
            bazilic_site_editor_advanced_prompt($draft, $telegram, $draft['source_message_id']);
        } elseif ($state === 'menu' && in_array($action, ['kind_text', 'kind_photo'], true)) {
            $notice = 'Выберите блок.';
            bazilic_site_editor_targets($draft, $catalog, substr($action, 5), $telegram);
        } elseif ($state === 'target' && str_starts_with($action, 'target_')) {
            $target = substr($action, 7);
            if (($catalog['targets'][$target]['kind'] ?? null) !== $draft['kind']) {
                return ['text' => 'Блок недоступен.', 'alert' => true];
            }
            $notice = 'Выберите действие.';
            bazilic_site_editor_actions($draft, $catalog, $target, $telegram);
        } elseif ($state === 'target' && $action === 'menu') {
            $notice = 'Меню правок.';
            bazilic_site_editor_menu($draft, $telegram, bazilic_site_editor_advanced_enabled($editor, $config));
        } elseif ($state === 'action' && $action === 'back') {
            $notice = 'Выберите блок.';
            bazilic_site_editor_targets($draft, $catalog, $draft['kind'], $telegram);
        } elseif ($state === 'action' && in_array($action, ['add', 'replace', 'reorder'], true)) {
            $notice = 'Ответьте на сообщение бота.';
            bazilic_site_editor_prompt($draft, $catalog, $action, $telegram, $draft['source_message_id']);
        } elseif ($state === 'draft' && $action === 'preview') {
            return ['text' => 'Предпросмотр правки.', 'preview' => $draft];
        } elseif ($state === 'draft' && $action === 'publish') {
            $draft['state'] = 'queued';
            $notice = 'Правка в очереди. Результат придёт сюда.';
        } elseif ($state === 'advanced_ready' && $action === 'approve_advanced') {
            if (!bazilic_site_editor_advanced_enabled($editor, $config) || !bazilic_site_editor_advanced_url($draft['preview_url'] ?? null)) {
                return ['text' => 'Предпросмотр сейчас недоступен.', 'alert' => true];
            }
            $draft['state'] = 'advanced_approved';
            $notice = 'Публикация в очереди. Результат придёт сюда.';
        } else {
            return ['text' => 'Выберите действие на последней карточке.', 'alert' => true];
        }
        bazilic_site_editor_save_draft($editor, $draft);
        return ['text' => $notice, 'alert' => in_array($draft['state'], ['queued', 'advanced_approved'], true), 'clear' => true];
    });
    $answer($result['text'], $result['alert'] ?? false);
    if (isset($result['preview'])) {
        $draft = $result['preview'];
        bazilic_site_editor_send($telegram, $draft, "Предпросмотр правки\n\n" . $draft['preview'], [],
            $draft['attachment_message_id'] ?? $draft['card_message_id']);
    }
    if ($result['clear'] ?? false) {
        try {
            $telegram('editMessageReplyMarkup', [
                'chat_id' => $identity['chat_id'], 'message_id' => $message['message_id'],
                'reply_markup' => ['inline_keyboard' => []],
            ]);
        } catch (Throwable) {
            // The stored card ID and state make old buttons inert if Telegram cannot remove them.
        }
    }
    return true;
}
