<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/site-editor.php';
require_once __DIR__ . '/site-editor-content.php';

final class BazilicSiteEditorEditError extends RuntimeException
{
}

function bazilic_site_editor_artifact(string $path): bool
{
    return in_array($path, ['index.html', 'app.js', 'photo-data.js', 'assets/responsive/manifest.js'], true)
        || preg_match(
            '~\A(?:site-editor-(?:app|photos|images)-[a-f0-9]{24,64}\.js|assets/site-editor/[a-f0-9]{64}(?:-[0-9]{2,4})?\.webp)\z~',
            $path
        ) === 1;
}

function bazilic_site_editor_release_file(string $root, string $path): string
{
    if (!bazilic_site_editor_artifact($path)) {
        throw new RuntimeException('Invalid editor artifact');
    }
    $file = $root . '/' . $path;
    $real = realpath($file);
    if ($real !== $file || !is_file($file)) {
        throw new RuntimeException('Missing editor artifact');
    }
    $bytes = file_get_contents($file);
    if (!is_string($bytes)) {
        throw new RuntimeException('Cannot read editor artifact');
    }
    return $bytes;
}

function bazilic_site_editor_put_file(string $root, string $path, string $bytes, bool $public, bool $immutable = false): void
{
    if (!bazilic_site_editor_artifact($path)) {
        throw new RuntimeException('Invalid editor artifact');
    }
    $file = $root . '/' . $path;
    $parent = dirname($file);
    $directory = $root;
    $parts = explode('/', $path);
    array_pop($parts);
    foreach ($parts as $segment) {
        $directory .= '/' . $segment;
        if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, $public ? 0755 : 0700))) {
            throw new RuntimeException('Cannot create editorial directory');
        }
    }
    if (realpath($parent) !== $parent || is_link($file)) {
        throw new RuntimeException('Unsafe editorial file path');
    }
    if ($public && $parent === $root . '/assets/site-editor' && !chmod($parent, 0755)) {
        throw new RuntimeException('Cannot make editorial media readable');
    }
    if ($immutable && file_exists($file)) {
        if (bazilic_site_editor_release_file($root, $path) !== $bytes) {
            throw new RuntimeException('Editorial artifact collision');
        }
        return;
    }
    $temporary = tempnam($parent, '.editor-');
    if (!is_string($temporary)) {
        throw new RuntimeException('Cannot stage editor artifact');
    }
    try {
        if (dirname($temporary) !== $parent || file_put_contents($temporary, $bytes) !== strlen($bytes)
            || !chmod($temporary, $public ? 0644 : 0600) || !rename($temporary, $file)) {
            throw new RuntimeException('Cannot install editor artifact');
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

function bazilic_site_editor_snapshot(string $root): array
{
    $files = [];
    foreach (bazilicSiteEditorFiles($root) as $path) {
        $files[$path] = bazilic_site_editor_release_file($root, $path);
    }
    if (!isset($files['index.html'])) {
        throw new RuntimeException('The homepage is missing');
    }
    ksort($files);
    return $files;
}

function bazilic_site_editor_version(array $files): string
{
    $digests = array_map(static fn(string $bytes): string => hash('sha256', $bytes), $files);
    ksort($digests);
    return hash('sha256', json_encode($digests, JSON_THROW_ON_ERROR));
}

function bazilic_site_editor_worker_catalog(string $root, array $snapshot): array
{
    $labels = [
        'hero' => 'Главный экран',
        'about' => 'О территории',
        'house3' => 'Дом 75 м²',
        'house2' => 'Дом 35 м²',
        'spa' => 'Бассейн и отдых',
        'gallery' => 'Галерея',
        'faq' => 'Условия и вопросы',
        'contacts' => 'Контакты',
        'final' => 'Заключительный экран',
        'house3_photos' => 'Фото дома 75 м²',
        'house2_photos' => 'Фото дома 35 м²',
    ];
    $targets = [];
    foreach (bazilicSiteEditorCatalog($root) as $kind => $group) {
        foreach ($group as $key => $items) {
            if (!isset($labels[$key])) {
                throw new RuntimeException('Unknown editorial target');
            }
            $targets[$key] = ['label' => $labels[$key], 'kind' => $kind, 'items' => array_values($items)];
        }
    }
    return ['version' => bazilic_site_editor_version($snapshot), 'targets' => $targets];
}

function bazilic_site_editor_git(string $directory, array $arguments, array $accepted = [0]): array
{
    $process = proc_open(
        ['git', '-C', $directory, '-c', 'core.hooksPath=/dev/null', ...$arguments],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'a']],
        $pipes,
        null,
        [
            'PATH' => '/usr/local/bin:/usr/bin:/bin',
            'HOME' => '/nonexistent',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'LC_ALL' => 'C',
        ],
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start Git');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    if (!is_string($output) || !in_array($status, $accepted, true)) {
        throw new RuntimeException('Cannot snapshot editor changes in Git');
    }
    return [$status, trim($output)];
}

function bazilic_site_editor_git_snapshot(string $history, array $files, string $title): string
{
    if (!is_dir($history) && !mkdir($history, 0700) && !is_dir($history)) {
        throw new RuntimeException('Cannot create editorial history');
    }
    if (realpath($history) !== $history) {
        throw new RuntimeException('Invalid editorial history path');
    }
    if (!is_dir($history . '/.git')) {
        bazilic_site_editor_git($history, ['init', '--quiet', '--template=']);
    }
    foreach ($files as $path => $bytes) {
        bazilic_site_editor_put_file($history, $path, $bytes, false);
    }
    bazilic_site_editor_git($history, ['add', '--', ...array_keys($files)]);
    [$status] = bazilic_site_editor_git($history, ['diff', '--cached', '--quiet'], [0, 1]);
    if ($status === 1) {
        bazilic_site_editor_git($history, [
            '-c', 'user.name=BAZILIC Site Editor', '-c', 'user.email=site-editor@bazilic63.ru',
            '-c', 'commit.gpgSign=false', 'commit', '--quiet', '-m', $title,
        ]);
    }
    [, $commit] = bazilic_site_editor_git($history, ['rev-parse', '--verify', 'HEAD']);
    if (!preg_match('/\A[a-f0-9]{40,64}\z/', $commit)) {
        throw new RuntimeException('Cannot verify editorial commit');
    }
    return $commit;
}

function bazilic_site_editor_download_image(array $config, callable $telegram, string $id): string
{
    $limit = 12 * 1024 * 1024;
    if (!preg_match('/\A[A-Za-z0-9_-]{10,512}\z/', $id)) {
        throw new BazilicSiteEditorEditError('Файл не распознан. Отправьте фото заново.');
    }
    $file = $telegram('getFile', ['file_id' => $id]);
    $path = $file['file_path'] ?? '';
    if (!is_string($path) || !preg_match('~\A(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\z~', $path)
        || in_array(basename($path), ['.', '..'], true) || strlen($path) > 512
        || (isset($file['file_size']) && (!is_int($file['file_size']) || $file['file_size'] > $limit))) {
        throw new BazilicSiteEditorEditError('Файл недоступен или больше 12 МБ.');
    }
    $token = $config['token'] ?? '';
    if (!is_string($token) || !preg_match('/\A[1-9]\d{5,19}:[A-Za-z0-9_-]{10,100}\z/', $token)) {
        throw new RuntimeException('The Telegram connection is unavailable');
    }
    $content = '';
    $connection = curl_init('https://api.telegram.org/file/bot' . $token . '/' . $path);
    if ($connection === false || !curl_setopt_array($connection, [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_WRITEFUNCTION => static function ($connection, string $chunk) use (&$content, $limit): int {
            if (strlen($content) + strlen($chunk) > $limit) {
                return 0;
            }
            $content .= $chunk;
            return strlen($chunk);
        },
    ]) || curl_exec($connection) !== true || curl_getinfo($connection, CURLINFO_RESPONSE_CODE) !== 200) {
        throw new BazilicSiteEditorEditError('Не удалось получить фото. Попробуйте отправить его заново.');
    }
    return $content;
}

function bazilic_site_editor_photo_orientation($image, int $type, string $bytes)
{
    if ($type !== IMAGETYPE_JPEG || !function_exists('exif_read_data')) {
        return $image;
    }
    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) {
        return $image;
    }
    try {
        fwrite($stream, $bytes);
        rewind($stream);
        $orientation = @exif_read_data($stream)['Orientation'] ?? 1;
    } finally {
        fclose($stream);
    }
    if (in_array($orientation, [2, 4, 5, 7], true)) {
        imageflip($image, $orientation === 2 || $orientation === 7 ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
    }
    $angle = match ($orientation) {
        3 => 180,
        5, 6, 7 => -90,
        8 => 90,
        default => 0,
    };
    if ($angle === 0) {
        return $image;
    }
    $rotated = imagerotate($image, $angle, 0);
    if ($rotated === false) {
        throw new BazilicSiteEditorEditError('Не удалось повернуть фото.');
    }
    return $rotated;
}

function bazilic_site_editor_webp($image, int $width): string
{
    $height = max(1, (int) round($width * imagesy($image) / imagesx($image)));
    $variant = imagecreatetruecolor($width, $height);
    if ($variant === false) {
        throw new BazilicSiteEditorEditError('Не удалось обработать фото.');
    }
    imagealphablending($variant, false);
    imagesavealpha($variant, true);
    if (!imagecopyresampled($variant, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image))) {
        throw new BazilicSiteEditorEditError('Не удалось изменить размер фото.');
    }
    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Cannot stage an editorial image');
    }
    try {
        if (!imagewebp($variant, $stream, 83) || !rewind($stream)) {
            throw new BazilicSiteEditorEditError('Не удалось преобразовать фото в WebP.');
        }
        $bytes = stream_get_contents($stream);
        if (!is_string($bytes) || !preg_match('/\ARIFF.{4}WEBP/s', $bytes)) {
            throw new BazilicSiteEditorEditError('Не удалось преобразовать фото в WebP.');
        }
        return $bytes;
    } finally {
        fclose($stream);
    }
}

function bazilic_site_editor_prepare_photo(string $bytes): array
{
    if (!function_exists('imagewebp') || (imagetypes() & IMG_WEBP) === 0) {
        throw new BazilicSiteEditorEditError('На сервере пока недоступна обработка фото.');
    }
    $info = @getimagesizefromstring($bytes);
    if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
        || $info[0] > 8192 || $info[1] > 8192 || $info[0] * $info[1] > 25000000) {
        throw new BazilicSiteEditorEditError('Пришлите JPG, PNG или WebP размером до 25 мегапикселей.');
    }
    $image = @imagecreatefromstring($bytes);
    if ($image === false) {
        throw new BazilicSiteEditorEditError('Не удалось прочитать фото.');
    }
    $image = bazilic_site_editor_photo_orientation($image, $info[2], $bytes);
    $width = max(1, (int) floor(imagesx($image) * min(1, 1920 / max(imagesx($image), imagesy($image)))));
    $height = max(1, (int) round($width * imagesy($image) / imagesx($image)));
    $master = bazilic_site_editor_webp($image, $width);
    $stem = 'assets/site-editor/' . hash('sha256', $master);
    $files = [$stem . '.webp' => $master];
    $webp = [];
    foreach ([480, 768, 1280] as $size) {
        if ($size < $width) {
            $path = $stem . '-' . $size . '.webp';
            $webp[] = ['path' => $path, 'width' => $size];
            $files[$path] = bazilic_site_editor_webp($image, $size);
        }
    }
    $webp[] = ['path' => $stem . '.webp', 'width' => $width];
    return [['src' => $stem . '.webp', 'sourceWidth' => $width, 'sourceHeight' => $height, 'webp' => $webp], $files];
}

function bazilic_site_editor_worker_owned(array $draft, array $config): bool
{
    return (string) ($draft['chat_id'] ?? '') === (string) ($config['admin_chat_id'] ?? '')
        && (string) ($draft['user_id'] ?? '') === (string) ($config['admin_user_id'] ?? '')
        && preg_match('/\A-[1-9][0-9]*\z/', (string) ($draft['chat_id'] ?? '')) === 1
        && preg_match('/\A[1-9][0-9]*\z/', (string) ($draft['user_id'] ?? '')) === 1;
}

function bazilic_site_editor_worker_writes_status(string $path, array $draft, string $state, string $notice): void
{
    $draft['state'] = $state;
    $draft['notice'] = $notice;
    $draft['updated_at'] = time();
    bazilic_site_editor_write($path, $draft);
}

function bazilic_site_editor_publish_locked(string $editor, string $root, array $queued, array $changes, array $before, array $catalog, string $commit): void
{
    $path = $editor . '/drafts/' . $queued['id'] . '.json';
    $draft = bazilic_site_editor_read($path);
    if (($draft['state'] ?? '') !== 'queued' || $draft !== $queued) {
        return;
    }
    if (bazilic_site_editor_version(bazilic_site_editor_snapshot($root)) !== bazilic_site_editor_version($before)) {
        bazilic_site_editor_worker_writes_status($path, $draft, 'conflict', 'Сайт обновился. Начните правку заново через /site.');
        return;
    }
    bazilic_site_editor_write($editor . '/pending.json', [
        'id' => $queued['id'],
        'after' => hash('sha256', $changes['index.html']),
        'before' => hash('sha256', $before['index.html']),
        'commit' => $commit,
    ]);
    bazilic_site_editor_put_file($root, 'index.html', $changes['index.html'], true);
    bazilic_site_editor_write($editor . '/catalog.json', $catalog);
    $draft['published_version'] = $catalog['version'];
    $draft['release_commit'] = $commit;
    bazilic_site_editor_worker_writes_status($path, $draft, 'published', 'Правка опубликована на bazilic63.ru.');
    if (!unlink($editor . '/pending.json')) {
        throw new RuntimeException('Cannot finalize editorial release');
    }
}

function bazilic_site_editor_recover(string $editor, string $root, array $catalog, array $config): void
{
    $journal = bazilic_site_editor_read($editor . '/pending.json');
    if ($journal === null) {
        return;
    }
    $id = $journal['id'] ?? '';
    if (!is_string($id) || !preg_match('/\A[a-f0-9]{24}\z/', $id)) {
        throw new RuntimeException('Invalid publishing journal');
    }
    $path = $editor . '/drafts/' . $id . '.json';
    $draft = bazilic_site_editor_read($path);
    if (($draft['state'] ?? '') === 'queued' && bazilic_site_editor_worker_owned($draft, $config)) {
        $index = hash('sha256', bazilic_site_editor_release_file($root, 'index.html'));
        if ($index === ($journal['after'] ?? null)) {
            $draft['published_version'] = $catalog['version'];
            $draft['release_commit'] = $journal['commit'] ?? null;
            bazilic_site_editor_worker_writes_status($path, $draft, 'published', 'Правка опубликована на bazilic63.ru.');
        } elseif ($index === ($journal['before'] ?? null)) {
            bazilic_site_editor_worker_writes_status($path, $draft, 'failed', 'Публикация прервалась. Попробуйте снова через /site.');
        } else {
            bazilic_site_editor_worker_writes_status($path, $draft, 'conflict', 'Сайт обновился. Начните правку заново через /site.');
        }
    }
    if (!unlink($editor . '/pending.json')) {
        throw new RuntimeException('Cannot remove publishing journal');
    }
}

function bazilic_site_editor_publish(string $directory, string $editor, string $root, array $draft, array $config, callable $telegram): void
{
    $before = bazilic_site_editor_snapshot($root);
    if (bazilic_site_editor_version($before) !== ($draft['base_version'] ?? null)) {
        bazilic_site_editor_lock($directory, static function (string $editor) use ($draft): void {
            $path = $editor . '/drafts/' . $draft['id'] . '.json';
            if (bazilic_site_editor_read($path) === $draft) {
                bazilic_site_editor_worker_writes_status($path, $draft, 'conflict', 'Сайт обновился. Начните правку заново через /site.');
            }
        });
        return;
    }
    $patch = $draft['patch'] ?? [];
    $photo = null;
    $assets = [];
    if (in_array($patch['op'] ?? '', ['photo_add', 'photo_replace'], true)) {
        $file = bazilic_site_editor_download_image($config, $telegram, (string) ($patch['file_id'] ?? ''));
        [$photo, $assets] = bazilic_site_editor_prepare_photo($file);
    }
    $result = bazilicSiteEditorApply($root, $patch, $photo);
    $changes = array_replace($assets, $result['files']);
    if (!isset($changes['index.html']) || $changes['index.html'] === $before['index.html']) {
        throw new BazilicSiteEditorEditError('В этой правке нет изменений для публикации.');
    }
    foreach (array_keys($changes) as $path) {
        if (!bazilic_site_editor_artifact($path)
            || in_array($path, ['app.js', 'photo-data.js', 'assets/responsive/manifest.js'], true)) {
            throw new RuntimeException('Cannot overwrite a shared website asset');
        }
    }
    $history = $editor . '/history';
    bazilic_site_editor_git_snapshot($history, $before, 'Sync active BAZILIC homepage');
    $commit = bazilic_site_editor_git_snapshot($history, $changes, 'Prepare /site ' . $draft['id']);
    $catalog = bazilic_site_editor_worker_catalog($history, bazilic_site_editor_snapshot($history));

    foreach ($changes as $path => $bytes) {
        if ($path !== 'index.html') {
            bazilic_site_editor_put_file($root, $path, $bytes, true, true);
        }
    }
    bazilic_site_editor_lock($directory, static function (string $editor) use ($root, $draft, $changes, $before, $catalog, $commit): void {
        bazilic_site_editor_publish_locked($editor, $root, $draft, $changes, $before, $catalog, $commit);
    });
}

function bazilic_site_editor_worker_drafts(string $editor): Generator
{
    foreach (glob($editor . '/drafts/*.json') ?: [] as $path) {
        $id = basename($path, '.json');
        if (!preg_match('/\A[a-f0-9]{24}\z/', $id) || is_link($path)) {
            continue;
        }
        $draft = bazilic_site_editor_read($path);
        if ($draft !== null && ($draft['id'] ?? null) === $id) {
            yield $path => $draft;
        }
    }
}

function bazilic_site_editor_worker_notices(string $directory, array $config, callable $telegram): void
{
    $sent = 0;
    foreach (bazilic_site_editor_worker_drafts($directory . '/site-editor') as $path => $draft) {
        if (!bazilic_site_editor_worker_owned($draft, $config)
            || !in_array($draft['state'] ?? '', ['published', 'failed', 'conflict'], true)
            || !is_string($draft['notice'] ?? null) || isset($draft['notice_sent_at'])
            || (int) ($draft['notice_at'] ?? 0) > time()
            || (int) ($draft['notice_attempts'] ?? 0) >= 8) {
            continue;
        }
        $markup = $draft['state'] === 'published'
            ? ['inline_keyboard' => [[['text' => 'Открыть сайт', 'url' => 'https://bazilic63.ru/']]]]
            : [];
        try {
            bazilic_site_editor_send($telegram, $draft, "Редактор сайта\n" . $draft['notice'], $markup);
            $delivered = true;
        } catch (Throwable) {
            $delivered = false;
        }
        bazilic_site_editor_lock($directory, static function () use ($path, $draft, $delivered): void {
            if (bazilic_site_editor_read($path) !== $draft) {
                return;
            }
            if ($delivered) {
                $draft['notice_sent_at'] = time();
            } else {
                $draft['notice_attempts'] = (int) ($draft['notice_attempts'] ?? 0) + 1;
                $draft['notice_at'] = time() + 30 * (2 ** min(6, $draft['notice_attempts']));
            }
            bazilic_site_editor_write($path, $draft);
        });
        if (++$sent >= 3) {
            break;
        }
    }
}

function bazilic_site_editor_worker(string $directory, string $siteRoot, array $config, callable $telegram): void
{
    $directory = realpath($directory);
    $root = realpath($siteRoot);
    if ($directory === false || $root === false || !is_dir($root) || $root === '/'
        || $root === $directory || str_starts_with($root . '/', $directory . '/')
        || str_starts_with($directory . '/', $root . '/')) {
        throw new RuntimeException('Invalid BAZILIC site root');
    }
    umask(0077);
    $editor = bazilic_site_editor_lock($directory, static fn(string $path): string => $path);
    $lock = fopen($editor . '/worker.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Cannot lock the publishing worker');
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        $catalog = bazilic_site_editor_worker_catalog($root, bazilic_site_editor_snapshot($root));
        $draft = bazilic_site_editor_lock($directory, static function (string $editor) use ($catalog, $root, $config): ?array {
            if (bazilic_site_editor_read($editor . '/catalog.json') !== $catalog) {
                bazilic_site_editor_write($editor . '/catalog.json', $catalog);
            }
            bazilic_site_editor_recover($editor, $root, $catalog, $config);
            $oldest = null;
            foreach (bazilic_site_editor_worker_drafts($editor) as $draft) {
                if (bazilic_site_editor_worker_owned($draft, $config) && ($draft['state'] ?? '') === 'queued'
                    && ($oldest === null || (int) ($draft['updated_at'] ?? 0) < (int) ($oldest['updated_at'] ?? 0))) {
                    $oldest = $draft;
                }
            }
            return $oldest;
        });
        if ($draft !== null) {
            try {
                bazilic_site_editor_publish($directory, $editor, $root, $draft, $config, $telegram);
            } catch (Throwable $failure) {
                $invalidEdit = $failure instanceof BazilicSiteEditorEditError || $failure instanceof InvalidArgumentException;
                $notice = $invalidEdit
                    ? $failure->getMessage()
                    : 'Правку не удалось опубликовать. Попробуйте снова через /site.';
                if (!$invalidEdit) {
                    error_log('BAZILIC editorial worker did not finish draft ' . $draft['id']);
                }
                bazilic_site_editor_lock($directory, static function (string $editor) use ($draft, $notice): void {
                    $path = $editor . '/drafts/' . $draft['id'] . '.json';
                    if (bazilic_site_editor_read($editor . '/pending.json') === null && bazilic_site_editor_read($path) === $draft) {
                        bazilic_site_editor_worker_writes_status($path, $draft, 'failed', $notice);
                    }
                });
            }
        }
        bazilic_site_editor_worker_notices($directory, $config, $telegram);
    } finally {
        fclose($lock);
    }
}
