<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/site-editor-worker.php';
require_once __DIR__ . '/site-advanced-api.php';

final class BazilicSiteAdvancedReviewError extends RuntimeException
{
}

/** Read the actual live entry points, including previously published Telegram edits. */
function bazilic_site_advanced_snapshot(string $root): array
{
    $active = bazilic_site_editor_snapshot($root);
    $index = $active['index.html'];
    $css = bazilicSiteEditorMatch(
        '~<link\b(?=[^>]*\brel="stylesheet")[^>]*\bhref="(?<url>/(?<file>styles\.css|site-editor-advanced-[a-f0-9]{24}\.css)(?:\?v=[a-f0-9]{16})?)"[^>]*>~',
        $index,
    );
    $app = bazilicSiteEditorEntryPoint($index);
    $cssName = $css['file'][0];
    $cssPath = $root . '/' . $cssName;
    if (realpath($cssPath) !== $cssPath) {
        throw new RuntimeException('Active stylesheet not found');
    }
    $style = bazilicSiteEditorRead($root, $cssName);
    $files = ['index.html' => $index, 'styles.css' => $style, 'app.js' => $active[$app['file'][0]]];
    return [
        'files' => $files,
        'version' => bazilic_site_editor_version($active),
        'hash' => bazilic_site_editor_version($active + [$cssName => $style]),
        'style' => $css,
        'app' => $app,
    ];
}

function bazilic_site_advanced_dom_contract(string $html): array
{
    $document = new DOMDocument();
    if (!$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        throw new BazilicSiteAdvancedReviewError('Не удалось проверить разметку страницы.');
    }
    $xpath = new DOMXPath($document);
    $locked = [];
    foreach ($xpath->query('//script|//link|//form|//iframe|//base|//object|//embed|//meta[@http-equiv]|//button[@data-open-booking or @data-booking-open]|//*[@id="bookingDialog"]') as $element) {
        $locked[] = $document->saveHTML($element);
    }
    $urls = [];
    $newAttributes = [];
    foreach ($xpath->query('//*') as $element) {
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->nodeName);
            $value = trim($attribute->nodeValue);
            if (str_starts_with($name, 'on') || in_array($name, ['style', 'srcdoc', 'ping', 'formaction', 'xlink:href'], true)) {
                $newAttributes[] = $name . '=' . $value;
            }
            if (in_array($name, ['href', 'src', 'srcset', 'poster', 'action', 'background', 'data-src', 'data-night-src'], true)) {
                foreach (preg_split('/\s*,\s*/', $value) ?: [] as $part) {
                    if ($name === 'srcset') {
                        $part = preg_split('/\s+/', trim($part), 2)[0] ?? '';
                    }
                    if (preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $part)) {
                        $urls[] = $part;
                    }
                }
            }
        }
    }
    sort($newAttributes);
    sort($urls);
    return [$locked, array_count_values($newAttributes), array_unique($urls)];
}

function bazilic_site_advanced_apply(array $base, array $edits): array
{
    // Keep apply bounds aligned with site-advanced-api.php (16 edits, 24 KB find / 32 KB replace).
    if (count($edits) < 1 || count($edits) > BAZILIC_SITE_ADVANCED_EDITS_MAX) {
        throw new BazilicSiteAdvancedReviewError('Для тестовой сборки нужно от одной до 16 точных правок.');
    }
    $files = $base['files'];
    foreach ($edits as $edit) {
        $file = $edit['file'] ?? null;
        $find = $edit['find'] ?? null;
        $replace = $edit['replace'] ?? null;
        if (!is_string($file) || !array_key_exists($file, $files) || !is_string($find) || !is_string($replace)
            || $find === '' || strlen($find) > BAZILIC_SITE_ADVANCED_FIND_MAX || strlen($replace) > BAZILIC_SITE_ADVANCED_REPLACE_MAX || $find === $replace
            || !mb_check_encoding($find, 'UTF-8') || !mb_check_encoding($replace, 'UTF-8')
            || str_contains($replace, "\0") || substr_count($files[$file], $find) !== 1) {
            throw new BazilicSiteAdvancedReviewError('Не удалось однозначно применить правку к текущей версии.');
        }
        $files[$file] = str_replace($find, $replace, $files[$file]);
    }
    if ($files === $base['files']) {
        throw new BazilicSiteAdvancedReviewError('В запросе нет изменений для публикации.');
    }
    [$oldParts, $oldAttributes, $oldUrls] = bazilic_site_advanced_dom_contract($base['files']['index.html']);
    [$parts, $attributes, $urls] = bazilic_site_advanced_dom_contract($files['index.html']);
    if ($parts !== $oldParts || array_diff($urls, $oldUrls) !== []) {
        throw new BazilicSiteAdvancedReviewError('Правка затрагивает форму, загрузку скриптов или новые внешние ссылки.');
    }
    foreach ($attributes as $value => $count) {
        if ($count > ($oldAttributes[$value] ?? 0)) {
            throw new BazilicSiteAdvancedReviewError('Новые встроенные обработчики и стили нужно оформлять в файлах сайта.');
        }
    }
    foreach (array_keys(BAZILIC_SITE_EDITOR_SECTIONS) as $target) {
        bazilicSiteEditorSection($files['index.html'], $target);
    }
    $app = $files['app.js'];
    $originalApp = $base['files']['app.js'];
    bazilicSiteEditorImports($app);
    foreach (['/\b(?:fetch|XMLHttpRequest|WebSocket|EventSource|sendBeacon|importScripts|eval|Function)\s*\(/i',
        '/\b(?:window\s*\.\s*(?:open|location)|localStorage|sessionStorage|document\s*\.\s*cookie)\b/i',
        '~(?:https?:)?//[a-z0-9.-]+\.[a-z]{2,}~i', '/\bimport\s*\(/'] as $pattern) {
        preg_match_all($pattern, $app, $added);
        preg_match_all($pattern, $originalApp, $original);
        if (array_diff_assoc(array_count_values($added[0]), array_count_values($original[0])) !== []) {
            throw new BazilicSiteAdvancedReviewError('Автоматическая правка не может добавлять сетевые вызовы, внешние скрипты или доступ к данным браузера.');
        }
    }
    preg_match_all('~url\(\s*["\']?(?:[a-z][a-z0-9+.-]*:|//)[^)]+\)|@import\b[^;]+~i', $files['styles.css'], $newCss);
    preg_match_all('~url\(\s*["\']?(?:[a-z][a-z0-9+.-]*:|//)[^)]+\)|@import\b[^;]+~i', $base['files']['styles.css'], $oldCss);
    if (array_diff($newCss[0], $oldCss[0]) !== []) {
        throw new BazilicSiteAdvancedReviewError('Автоматическая правка не может подключать внешние стили и ресурсы.');
    }

    $release = [];
    $index = $files['index.html'];
    if ($files['styles.css'] !== $base['files']['styles.css']) {
        $name = 'site-editor-advanced-' . substr(hash('sha256', $files['styles.css']), 0, 24) . '.css';
        $release[$name] = $files['styles.css'];
        $match = bazilicSiteEditorMatch('~<link\b[^>]*\bhref="(?<url>' . preg_quote($base['style']['url'][0], '~') . ')"[^>]*>~', $index);
        $index = bazilicSiteEditorReplaceMatch($index, $match['url'], '/' . $name);
    }
    if ($app !== $originalApp) {
        $name = bazilicSiteEditorModulePath('app', $app);
        $release[$name] = $app;
        $index = bazilicSiteEditorReplaceMatch($index, bazilicSiteEditorEntryPoint($index)['url'], '/' . $name);
    }
    $release['index.html'] = $index;
    return $release;
}

/** Atomic replacement within an explicitly validated directory. */
function bazilic_site_advanced_write(string $root, string $name, string $contents, int $mode, bool $immutable = false): void
{
    if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/', $name) && $name !== '.htaccess') {
        throw new RuntimeException('Invalid editorial filename');
    }
    if (realpath($root) !== $root || is_link($root . '/' . $name)) {
        throw new RuntimeException('Invalid editorial destination');
    }
    $target = $root . '/' . $name;
    if ($immutable && is_file($target)) {
        if (!hash_equals(hash('sha256', $contents), hash_file('sha256', $target))) {
            throw new RuntimeException('Editorial file does not match its version');
        }
        return;
    }
    $temporary = tempnam($root, '.advanced-');
    if (!is_string($temporary)) {
        throw new RuntimeException('Cannot stage file for editorial publication');
    }
    try {
        if (dirname($temporary) !== $root || file_put_contents($temporary, $contents) !== strlen($contents)
            || !chmod($temporary, $mode) || !rename($temporary, $target)) {
            throw new RuntimeException('Cannot install editorial file');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function bazilic_site_advanced_directory(string $path, int $mode): string
{
    if (is_link($path) || (!is_dir($path) && (!mkdir($path, $mode) || !chmod($path, $mode))) || realpath($path) !== $path) {
        throw new RuntimeException('Unsafe editorial directory');
    }
    return $path;
}

function bazilic_site_advanced_prune_previews(string $root, string $current): void
{
    $active = 0;
    foreach (new DirectoryIterator($root) as $entry) {
        $name = $entry->getFilename();
        if ($name === $current || !$entry->isDir() || $entry->isLink() || !preg_match('/\A[a-f0-9]{32}\z/', $name)) {
            continue;
        }
        $path = $entry->getPathname();
        $marker = $path . '/.htaccess';
        if (!is_file($marker) || is_link($marker) || !str_starts_with((string) file_get_contents($marker, false, null, 0, 60), '# BAZILIC editor preview')) {
            continue;
        }
        if (filemtime($marker) >= time() - 172800) {
            ++$active;
            continue;
        }
        $children = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($children as $child) {
            $child->isDir() && !$child->isLink() ? rmdir($child->getPathname()) : unlink($child->getPathname());
        }
        rmdir($path);
    }
    if ($active >= 12) {
        throw new BazilicSiteAdvancedReviewError('Достигнут лимит тестовых версий. Ссылки на черновики действуют до двух суток.');
    }
}

function bazilic_site_advanced_browser_asset(string $token, string $relative): string
{
    return '/site-preview-asset.php?draft=' . $token . '&asset=' . rawurlencode($relative);
}

function bazilic_site_advanced_preview_text(string $name, string $bytes, string $prefix, string $token): string
{
    if (str_ends_with($name, '.css')) {
        $bytes = preg_replace_callback('~url\(\s*["\']?/?(?<asset>assets/[a-z0-9_./-]+\.woff2)(?:\?[^"\'\s)]*)?["\']?\s*\)~i',
            static fn(array $match): string => 'url("' . bazilic_site_advanced_browser_asset($token, $match['asset']) . '")',
            $bytes) ?? $bytes;
        return str_replace('/assets/', $prefix . 'assets/', $bytes);
    }
    if (!str_ends_with($name, '.js')) {
        return $bytes;
    }
    $directory = dirname($name);
    $bytes = preg_replace_callback('~(?<lead>\b(?:from|import)\s+)(?<quote>["\'])(?<root>/|\./)(?<asset>(?:[a-z0-9_-]+/)*[a-z0-9_-]+\.js)(?:\?[^"\']*)?\k<quote>~i',
        static function (array $match) use ($token, $directory): string {
            $asset = $directory === '.' || $match['root'] === '/' ? $match['asset'] : $directory . '/' . $match['asset'];
            return $match['lead'] . $match['quote'] . bazilic_site_advanced_browser_asset($token, $asset) . $match['quote'];
        }, $bytes) ?? $bytes;
    return str_replace(['/assets/', '`/${'], [$prefix . 'assets/', '`' . $prefix . '${'], $bytes);
}

function bazilic_site_advanced_preview(string $root, string $stage, array $release, string $token): string
{
    if (!preg_match('/\A[a-f0-9]{32}\z/', $token)) {
        throw new RuntimeException('Invalid preview ID');
    }
    $previewRoot = bazilic_site_advanced_directory($stage . '/site-preview', 0755);
    bazilic_site_advanced_prune_previews($previewRoot, $token);
    $preview = bazilic_site_advanced_directory($previewRoot . '/' . $token, 0755);
    $prefix = '/site-preview/' . $token . '/';
    $url = 'https://staging.bazilic63.ru' . $prefix;
    $gateway = 'https://staging.bazilic63.ru/site-preview-asset.php';
    $headers = <<<CONF
# BAZILIC editor preview
Options -Indexes -ExecCGI
DirectoryIndex index.html
<IfModule mod_headers.c>
  Header always set Content-Security-Policy "sandbox allow-scripts; default-src 'none'; script-src $gateway; style-src $url; img-src $url; font-src $gateway; connect-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'; object-src 'none'"
  Header always set X-Robots-Tag "noindex, nofollow, noarchive"
  Header always set Cache-Control "no-store"
  Header always set Referrer-Policy "no-referrer"
  Header always set X-Content-Type-Options "nosniff"
  Header always set Access-Control-Allow-Origin "null"
</IfModule>
<FilesMatch "(^\.|\.(php[0-9]*|phtml|phar|cgi|pl|shtml))$">
  Require all denied
</FilesMatch>

CONF;
    bazilic_site_advanced_write($preview, '.htaccess', $headers, 0644);

    $allowed = '/\A[A-Za-z0-9][A-Za-z0-9_.-]*\.(?:js|css|woff2|webp|avif|jpe?g|png|svg|ico)\z/i';
    $assetRoot = $root . '/assets';
    if (!is_dir($assetRoot) || realpath($assetRoot) !== $assetRoot) {
        throw new RuntimeException('Cannot read site images for preview');
    }
    $copied = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($assetRoot, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $asset) {
        if ($asset->isLink() || !$asset->isFile() || !preg_match($allowed, $asset->getFilename())) {
            continue;
        }
        $relative = substr($asset->getPath(), strlen($root) + 1);
        if (!preg_match('~\Aassets(?:/[A-Za-z0-9][A-Za-z0-9_.-]*)*\z~', $relative)
            || $asset->getSize() > 9_000_000 || ($copied += $asset->getSize()) > 60_000_000) {
            throw new RuntimeException('Could not bound the preview asset copy');
        }
        $target = $preview;
        foreach (explode('/', $relative) as $part) {
            $target = bazilic_site_advanced_directory($target . '/' . $part, 0755);
        }
        $bytes = file_get_contents($asset->getPathname());
        if (!is_string($bytes)) {
            throw new RuntimeException('Cannot read preview asset');
        }
        $bytes = bazilic_site_advanced_preview_text($relative . '/' . $asset->getFilename(), $bytes, $prefix, $token);
        bazilic_site_advanced_write($target, $asset->getFilename(), $bytes, 0644, true);
    }

    $rootModules = [];
    $index = $release['index.html'];
    preg_match_all('~["\']/(?<file>[a-z0-9_-]+\.(?:js|css|ico|svg|png))(?:\?[^"\']*)?["\']~i', $index, $references);
    $todo = array_unique($references['file']);
    foreach ($todo as $name) {
        if ($name !== 'booking-submit.js') {
            $rootModules[$name] = $release[$name] ?? bazilicSiteEditorRead($root, $name);
        }
    }
    foreach (array_keys($rootModules) as $name) {
        if (!str_ends_with($name, '.js')) {
            continue;
        }
        preg_match_all('~\bfrom\s+["\']\./([a-z0-9_-]+\.js)(?:\?[^"\']*)?["\']~i', $rootModules[$name], $imports);
        foreach ($imports[1] as $import) {
            if (!isset($rootModules[$import])) {
                $rootModules[$import] = $release[$import] ?? bazilicSiteEditorRead($root, $import);
            }
        }
    }
    foreach ($rootModules as $name => $bytes) {
        $bytes = bazilic_site_advanced_preview_text($name, $bytes, $prefix, $token);
        bazilic_site_advanced_write($preview, $name, $bytes, 0644, true);
    }
    $index = preg_replace('~<script\b[^>]*\bsrc="/booking-submit\.js(?:\?[^"]*)?"[^>]*></script>~i', '', $index);
    $index = preg_replace_callback('~(?<lead>\b(?:src|href)\s*=\s*)(?<quote>["\'])/(?<asset>(?:[a-z0-9_-]+/)*[a-z0-9_-]+\.(?:js|woff2))(?:\?[^"\']*)?\k<quote>~i',
        static fn(array $match): string => $match['lead'] . $match['quote']
            . htmlspecialchars(bazilic_site_advanced_browser_asset($token, $match['asset']), ENT_QUOTES | ENT_HTML5, 'UTF-8') . $match['quote'],
        $index);
    $index = preg_replace_callback('~<a\b[^>]*>~i', static fn(array $match): string =>
        preg_replace('~\s+href\s*=\s*(?:"(?!#)[^"]*"|\'(?!#)[^\']*\'|(?!#)[^"\'\s>]+)~i', ' aria-disabled="true"', $match[0]) ?? $match[0], $index);
    $index = preg_replace_callback(
        '~(?<lead>["\'\s])/(?<path>(?:assets/[A-Za-z0-9_./-]+|[A-Za-z0-9_-]+\.(?:css|js|ico|png|svg)))(?=[?\w"\'\s,])~',
        static fn(array $match): string => $match['lead'] . $prefix . $match['path'],
        $index,
    );
    if (!is_string($index)) {
        throw new RuntimeException('Cannot render preview documents');
    }
    bazilic_site_advanced_write($preview, 'index.html', $index, 0644, true);
    return $url;
}

function bazilic_site_advanced_git(string $history, array $base, array $release, string $id): string
{
    bazilic_site_advanced_directory($history, 0700);
    if (!is_dir($history . '/.git')) {
        bazilic_site_editor_git($history, ['init', '--quiet', '--template=']);
    }
    foreach ([$base, $release] as $step => $files) {
        foreach ($files as $name => $bytes) {
            bazilic_site_advanced_write($history, $name, $bytes, 0600);
        }
        bazilic_site_editor_git($history, ['add', '--', ...array_keys($files)]);
        [$changes] = bazilic_site_editor_git($history, ['diff', '--cached', '--quiet'], [0, 1]);
        if ($changes === 1) {
            $subject = $step === 0 ? 'Snapshot live BAZILIC homepage' : 'Approve /site ' . $id;
            bazilic_site_editor_git($history, [
                '-c', 'user.name=BAZILIC Site Editor', '-c', 'user.email=site-editor@bazilic63.ru',
                '-c', 'commit.gpgSign=false', 'commit', '--quiet', '-m', $subject,
            ]);
        }
    }
    [, $commit] = bazilic_site_editor_git($history, ['rev-parse', '--verify', 'HEAD']);
    return $commit;
}

function bazilic_site_advanced_prepare(string $editor, string $root, array &$draft, string $job): void
{
    $base = bazilic_site_advanced_snapshot($root);
    if (!hash_equals($base['version'], $draft['base_version'])) {
        throw new BazilicSiteAdvancedReviewError('Сайт обновился. Начните правку ещё раз с /site.');
    }
    if (is_file($job . '/candidate.json')) {
        unlink($job . '/candidate.json');
    }
    foreach (['advanced_lease', 'advanced_lease_until', 'advanced_submitted_lease', 'advanced_result_hash', 'advanced_attempts'] as $key) {
        unset($draft[$key]);
    }
    bazilic_site_editor_write($job . '/base.json', [
        'id' => $draft['id'], 'base_version' => $base['version'], 'base_hash' => $base['hash'],
        'request' => $draft['request'], 'files' => $base['files'],
    ]);
    $draft['state'] = 'advanced_available';
    bazilic_site_editor_save_draft($editor, $draft);
}

function bazilic_site_advanced_candidate(string $directory, string $job, string $root, string $stage, array $draft, callable $telegram): void
{
    $base = bazilic_site_advanced_snapshot($root);
    $storedBase = bazilic_site_editor_read($job . '/base.json');
    $candidate = bazilic_site_editor_read($job . '/candidate.json');
    if (!hash_equals($base['version'], $draft['base_version']) || ($storedBase['base_hash'] ?? '') !== $base['hash']) {
        throw new BazilicSiteAdvancedReviewError('Сайт обновился. Начните правку ещё раз с /site.');
    }
    if (($candidate['id'] ?? null) !== $draft['id'] || ($candidate['base_version'] ?? null) !== $base['version']
        || !isset($draft['advanced_lease']) || ($candidate['lease'] ?? null) !== $draft['advanced_lease']) {
        throw new RuntimeException('Invalid editorial result lease');
    }
    $result = $candidate['result'];
    $next = $draft;
    if ($result['status'] === 'ready') {
        $release = bazilic_site_advanced_apply($base, $result['edits']);
        $token = bin2hex(substr(hash('sha256', 'asset-gateway/' . $draft['advanced_lease'] . '/' . $draft['id'], true), 0, 16));
        $next['preview_url'] = bazilic_site_advanced_preview($root, $stage, $release, $token);
        $next['summary'] = $result['summary'];
        $next['advanced_release_hash'] = bazilic_site_editor_version($release);
        try {
            bazilic_site_editor_advanced_card($telegram, $next);
        } catch (RuntimeException) {
            return;
        }
    } elseif ($result['status'] === 'question') {
        $next['question'] = $result['summary'];
        try {
            bazilic_site_editor_advanced_question($telegram, $next);
        } catch (RuntimeException) {
            return;
        }
    } else {
        throw new BazilicSiteAdvancedReviewError($result['summary']);
    }
    bazilic_site_editor_lock($directory, static function (string $editor) use ($next, $draft): void {
        if (bazilic_site_editor_read($editor . '/drafts/' . $draft['id'] . '.json') === $draft) {
            bazilic_site_editor_save_draft($editor, $next);
        }
    });
}

function bazilic_site_advanced_publish(string $editor, string $job, string $root, array $draft): array
{
    $base = bazilic_site_advanced_snapshot($root);
    $storedBase = bazilic_site_editor_read($job . '/base.json');
    $journal = bazilic_site_editor_read($job . '/activate.json');
    if ($journal !== null && ($journal['index'] ?? '') === hash('sha256', $base['files']['index.html'])
        && ($journal['release_hash'] ?? '') === $draft['advanced_release_hash']) {
        $commit = $journal['commit'];
    } else {
        if (!hash_equals($base['version'], $draft['base_version']) || ($storedBase['base_hash'] ?? '') !== $base['hash']) {
            throw new BazilicSiteAdvancedReviewError('Сайт обновился после предпросмотра. Начните правку ещё раз с /site.');
        }
        $candidate = bazilic_site_editor_read($job . '/candidate.json');
        if (($candidate['id'] ?? '') !== $draft['id'] || ($candidate['lease'] ?? '') !== $draft['advanced_lease']) {
            throw new RuntimeException('Invalid editorial publication lease');
        }
        $release = bazilic_site_advanced_apply($base, $candidate['result']['edits']);
        if (!hash_equals($draft['advanced_release_hash'], bazilic_site_editor_version($release))) {
            throw new RuntimeException('Approved preview no longer matches the release');
        }
        $previous = [
            'index.html' => $base['files']['index.html'],
            $base['style']['file'][0] => $base['files']['styles.css'],
            $base['app']['file'][0] => $base['files']['app.js'],
        ];
        $commit = bazilic_site_advanced_git($editor . '/advanced-history', $previous, $release, $draft['id']);
        foreach ($release as $name => $bytes) {
            if ($name !== 'index.html') {
                bazilic_site_advanced_write($root, $name, $bytes, 0644, true);
            }
        }
        bazilic_site_editor_write($job . '/activate.json', [
            'index' => hash('sha256', $release['index.html']), 'release_hash' => $draft['advanced_release_hash'], 'commit' => $commit,
        ]);
        bazilic_site_advanced_write($root, 'index.html', $release['index.html'], 0644);
    }
    $catalog = bazilic_site_editor_worker_catalog($root, bazilic_site_editor_snapshot($root));
    bazilic_site_editor_write($editor . '/catalog.json', $catalog);
    $draft['state'] = 'advanced_published';
    $draft['notice'] = 'Правка опубликована на bazilic63.ru. Версия ' . substr($commit, 0, 12) . '.';
    $draft['release_commit'] = $commit;
    bazilic_site_editor_save_draft($editor, $draft);
    return $draft;
}

function bazilic_site_advanced_notice(string $directory, array $draft, callable $telegram): void
{
    if (isset($draft['advanced_notice_at']) || !is_string($draft['notice'] ?? null)) {
        return;
    }
    try {
        $markup = $draft['state'] === 'advanced_published'
            ? ['inline_keyboard' => [[['text' => 'Открыть сайт', 'url' => 'https://bazilic63.ru/']]]] : [];
        bazilic_site_editor_send($telegram, $draft, "Правки сайта БАЗИЛИК\n" . $draft['notice'], $markup);
    } catch (Throwable) {
        return;
    }
    bazilic_site_editor_lock($directory, static function (string $editor) use ($draft): void {
        if (bazilic_site_editor_read($editor . '/drafts/' . $draft['id'] . '.json') === $draft) {
            $draft['advanced_notice_at'] = time();
            bazilic_site_editor_save_draft($editor, $draft);
        }
    });
}

function bazilic_site_advanced_worker(string $directory, string $siteRoot, string $stagingRoot, array $config, callable $telegram): void
{
    $directory = realpath($directory);
    $root = realpath($siteRoot);
    $stage = realpath($stagingRoot);
    if (!is_string($directory) || !is_string($root) || !is_string($stage)
        || count(array_unique([$directory, $root, $stage])) !== 3 || $root === '/' || $stage === '/') {
        throw new RuntimeException('Cannot resolve the site and staging roots');
    }
    foreach ([[$directory, $root], [$directory, $stage], [$root, $stage]] as [$left, $right]) {
        if (str_starts_with($left . '/', $right . '/') || str_starts_with($right . '/', $left . '/')) {
            throw new RuntimeException('The editor, staging and production roots must be separate');
        }
    }
    $editor = bazilic_site_editor_lock($directory, static fn(string $path): string => $path);
    if (!bazilic_site_editor_advanced_enabled($editor, $config)) {
        return;
    }
    $lock = fopen($editor . '/advanced-worker.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Cannot initialize the advanced editorial queue');
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        $advanced = bazilic_site_advanced_directory($editor . '/advanced', 0700);
        $handled = 0;
        foreach (bazilic_site_editor_worker_drafts($editor) as $path => $draft) {
            if (!bazilic_site_editor_worker_owned($draft, $config)
                || !in_array($draft['state'], ['advanced_queued', 'advanced_candidate', 'advanced_approved',
                    'advanced_published', 'advanced_failed'], true)
                || isset($draft['advanced_notice_at'])) {
                continue;
            }
            $job = bazilic_site_advanced_directory($advanced . '/' . $draft['id'], 0700);
            try {
                if ($draft['state'] === 'advanced_candidate') {
                    bazilic_site_advanced_candidate($directory, $job, $root, $stage, $draft, $telegram);
                } else {
                    $next = bazilic_site_editor_lock($directory, static function (string $editor) use ($root, $job, $draft, $path): ?array {
                        if (bazilic_site_editor_read($path) !== $draft) {
                            return null;
                        }
                        if ($draft['state'] === 'advanced_queued') {
                            bazilic_site_advanced_prepare($editor, $root, $draft, $job);
                            return null;
                        }
                        return $draft['state'] === 'advanced_approved'
                            ? bazilic_site_advanced_publish($editor, $job, $root, $draft) : $draft;
                    });
                    if ($next !== null) {
                        bazilic_site_advanced_notice($directory, $next, $telegram);
                    }
                }
            } catch (Throwable $failure) {
                $next = bazilic_site_editor_lock($directory, static function (string $editor) use ($path, $draft, $failure, $job): ?array {
                    if (bazilic_site_editor_read($path) !== $draft || is_file($job . '/activate.json')) {
                        return null;
                    }
                    if (!$failure instanceof BazilicSiteAdvancedReviewError) {
                        error_log('BAZILIC advanced /site failure for ' . $draft['id'] . ': ' . $failure->getMessage());
                    }
                    $draft['state'] = 'advanced_failed';
                    $draft['notice'] = $failure instanceof BazilicSiteAdvancedReviewError
                        ? $failure->getMessage() : 'Тестовую версию не удалось подготовить. Начните правку ещё раз с /site.';
                    bazilic_site_editor_save_draft($editor, $draft);
                    return $draft;
                });
                if ($next !== null) {
                    // Reload the saved timestamp for the notice compare-and-swap.
                    bazilic_site_advanced_notice($directory, bazilic_site_editor_read($path), $telegram);
                }
            }
            if (++$handled >= 3) {
                break;
            }
        }
    } finally {
        fclose($lock);
    }
}
