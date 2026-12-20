<?php

declare(strict_types=1);

namespace Bazilic\Watch;

const PROD = 'https://bazilic63.ru';
const STAGE = 'https://staging.bazilic63.ru';
const HISTORY_LIMIT = 96;
const MAX_BODY_BYTES = 262144;
const MAX_HEADER_BYTES = 32768;
const MAX_HISTORY_BYTES = 524288;

function probeSpecs(): array
{
    $paths = [
        'home' => '/', 'houses' => '/doma/', 'house35' => '/doma/35-m2/', 'house75' => '/doma/75-m2/',
        'spa' => '/basseyn-i-banya/', 'directions' => '/kak-dobratsya/',
    ];
    $probes = [];
    $html = ['status' => 200, 'type' => 'text/html', 'cache' => 'revalidate'];
    foreach ($paths as $id => $path) {
        $probes['production.' . $id] = $html + ['url' => PROD . $path, 'canonical' => PROD . $path, 'scope' => 'production'];
    }
    foreach (['home', 'houses'] as $id) {
        $path = $paths[$id];
        $probes['staging.' . $id] = $html + ['url' => STAGE . $path, 'canonical' => PROD . $path, 'scope' => 'staging'];
    }
    $probes['production.home']['assets'] = ['/styles.css', '/app.js'];
    $probes['production.home']['editorialAssets'] = [
        '/styles.css' => '~^/site-editor-advanced-[a-f0-9]{24}\.css$~D',
        '/app.js' => '~^/site-editor-app-[a-f0-9]{24}\.js$~D',
    ];
    $probes['staging.home']['assets'] = ['/styles.css', '/app.js', '/staging/theme.css', '/staging/theme.js'];
    $probes['production.sitemap'] = ['url' => PROD . '/sitemap.xml', 'status' => 200, 'type' => 'application/xml', 'cache' => 'revalidate', 'sitemap' => array_map(static fn(string $path): string => PROD . $path, array_values($paths))];
    foreach (['production' => PROD, 'staging' => STAGE] as $environment => $base) {
        $probes[$environment . '.robots'] = ['url' => $base . '/robots.txt', 'status' => 200, 'type' => 'text/plain', 'cache' => 'static', 'robots' => $environment];
        $probes[$environment . '.favicon'] = ['url' => $base . '/favicon.png', 'status' => 200, 'type' => 'image/png', 'cache' => 'static'];
        $probes[$environment . '.styles'] = ['url' => $base . '/styles.css', 'status' => 200, 'type' => 'text/css', 'cache' => 'year'];
    }
    $probes['production.not-found'] = ['url' => PROD . '/watchdog-404-check', 'status' => 404, 'type' => 'text/html', 'cache' => 'revalidate'];
    $probes['production.http-redirect'] = ['url' => 'http://bazilic63.ru/', 'status' => 301, 'location' => PROD . '/'];
    $probes['production.www-redirect'] = ['url' => 'https://www.bazilic63.ru/', 'status' => 301, 'location' => PROD . '/'];
    $probes['staging.booking-method'] = ['url' => STAGE . '/api/booking.php', 'status' => 405, 'type' => 'application/json', 'cache' => 'no-store', 'booking' => true];

    return $probes;
}

function fetchProbe(string $url): array
{
    $handle = curl_init($url);
    $headers = [];
    $body = '';
    $headerBytes = 0;
    $overLimit = false;
    curl_setopt_array($handle, [
        CURLOPT_CONNECTTIMEOUT_MS => 1800,
        CURLOPT_TIMEOUT_MS => 4500,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'BAZILIC-Watchdog/1.0',
        CURLOPT_HTTPHEADER => ['Accept: */*'],
        CURLOPT_ENCODING => '',
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers, &$headerBytes, &$overLimit): int {
            $length = strlen($line);
            $headerBytes += $length;
            if ($headerBytes > MAX_HEADER_BYTES) {
                $overLimit = true;
                return 0;
            }
            if (str_starts_with($line, 'HTTP/')) {
                $headers = [];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))][] = trim($value);
            }
            return $length;
        },
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$overLimit): int {
            if (strlen($body) + strlen($chunk) > MAX_BODY_BYTES) {
                $overLimit = true;
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($handle);
    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $milliseconds = (int) round(curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000);
    $error = $ok === false ? ($overLimit ? 'response-limit' : 'curl-' . curl_errno($handle)) : null;
    curl_close($handle);

    return ['status' => $status, 'milliseconds' => $milliseconds, 'headers' => $headers, 'body' => $body, 'error' => $error];
}

function directives(array $values): array
{
    return preg_split('/\s*,\s*/', strtolower(trim(implode(',', $values))), -1, PREG_SPLIT_NO_EMPTY);
}

function cacheMatches(string $expected, array $values): bool
{
    $directives = directives($values);
    $maxAge = array_values(array_filter($directives, static fn(string $value): bool => str_starts_with($value, 'max-age=')));
    return match ($expected) {
        'revalidate' => $maxAge === ['max-age=0'] && in_array('must-revalidate', $directives, true)
            && in_array('public', $directives, true) && !array_intersect(['private', 'no-store'], $directives),
        'static' => count($maxAge) === 1 && preg_match('/^max-age=[1-9][0-9]*$/D', $maxAge[0]) === 1
            && !array_intersect(['private', 'no-store'], $directives),
        'year' => $maxAge === ['max-age=31536000'] && !array_intersect(['private', 'no-store'], $directives),
        'no-store' => in_array('no-store', $directives, true) && !in_array('public', $directives, true)
            && ($maxAge === [] || $maxAge === ['max-age=0']),
    };
}

function readHtmlMetadata(string $html): array
{
    $document = new \DOMDocument();
    if ($html === '' || !@$document->loadHTML($html, LIBXML_NONET)) {
        return [[], [], []];
    }
    $head = $document->getElementsByTagName('head')->item(0);
    if ($head === null) {
        return [[], [], []];
    }
    $canonical = [];
    $robots = [];
    $resources = [];
    foreach ($head->getElementsByTagName('link') as $link) {
        $rel = preg_split('/\s+/', strtolower(trim($link->getAttribute('rel'))));
        if (in_array('canonical', $rel, true)) {
            $canonical[] = trim($link->getAttribute('href'));
        }
        if (in_array('stylesheet', $rel, true)) {
            $resources[] = trim($link->getAttribute('href'));
        }
    }
    foreach ($head->getElementsByTagName('meta') as $tag) {
        if (in_array(strtolower(trim($tag->getAttribute('name'))), ['robots', 'googlebot', 'yandex'], true)) {
            $robots[] = $tag->getAttribute('content');
        }
    }
    foreach ($document->getElementsByTagName('script') as $tag) {
        if ($tag->hasAttribute('src')) {
            $resources[] = trim($tag->getAttribute('src'));
        }
    }
    return [$canonical, directives($robots), $resources];
}

function assetVersionsMatch(array $paths, array $resources, array $editorialPatterns = []): bool
{
    foreach ($resources as $resource) {
        if (str_contains($resource, '..')) {
            return false;
        }
        $isCanonical = preg_match('~^/[A-Za-z0-9_.-][A-Za-z0-9_./-]*\.(?:css|js)\?v=[a-f0-9]{16}$~D', $resource) === 1;
        $isEditorial = false;
        if (!$isCanonical) {
            foreach ($editorialPatterns as $pattern) {
                if (preg_match($pattern, $resource) === 1) {
                    $isEditorial = true;
                    break;
                }
            }
        }
        if (!$isCanonical && !$isEditorial) {
            return false;
        }
    }
    $versions = [];
    foreach ($paths as $path) {
        $editorialPattern = $editorialPatterns[$path] ?? null;
        $matching = array_values(array_filter(
            $resources,
            static fn(string $value): bool => parse_url($value, PHP_URL_PATH) === $path
                || ($editorialPattern !== null && preg_match($editorialPattern, $value) === 1),
        ));
        if (count($matching) !== 1) {
            return false;
        }
        if (preg_match('~^' . preg_quote($path, '~') . '\?v=([a-f0-9]{16})$~D', $matching[0], $matches) === 1) {
            $versions[] = $matches[1];
        } elseif ($editorialPattern === null || preg_match($editorialPattern, $matching[0]) !== 1) {
            return false;
        }
    }
    return count(array_unique($versions)) <= 1;
}

function robotsMatch(string $environment, string $body): bool
{
    $records = [];
    foreach (preg_split('/\R/', $body) as $line) {
        $line = trim(explode('#', $line, 2)[0]);
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $records[strtolower(trim($name))][] = trim($value);
        }
    }
    if (($records['user-agent'] ?? []) !== ['*']) {
        return false;
    }
    $disallow = $records['disallow'] ?? [];
    if ($environment === 'staging') {
        return $disallow === ['/'] && ($records['allow'] ?? []) === [] && ($records['sitemap'] ?? []) === [];
    }
    return array_filter($disallow, static fn(string $path): bool => $path !== '') === []
        && ($records['sitemap'] ?? []) === [PROD . '/sitemap.xml'];
}

function sitemapMatches(array $expected, string $body): bool
{
    $document = new \DOMDocument();
    if ($body === '' || !@$document->loadXML($body, LIBXML_NONET) || $document->doctype !== null) {
        return false;
    }
    $namespace = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    if ($document->documentElement?->localName !== 'urlset' || $document->documentElement?->namespaceURI !== $namespace) {
        return false;
    }
    $xpath = new \DOMXPath($document);
    $xpath->registerNamespace('s', $namespace);
    $urls = $xpath->query('/s:urlset/s:url');
    $locations = $xpath->query('/s:urlset/s:url/s:loc');
    if ($urls->length !== count($expected) || $locations->length !== count($expected)) {
        return false;
    }
    $actual = [];
    foreach ($urls as $url) {
        $entry = $xpath->query('s:loc', $url);
        if ($entry->length !== 1) {
            return false;
        }
        $actual[] = trim($entry->item(0)->textContent);
    }
    sort($expected);
    sort($actual);
    return $actual === $expected;
}

function responseFailures(array $probe, array $response): array
{
    if (isset($response['error'])) {
        return [$response['error']];
    }
    $failures = [];
    $headers = $response['headers'];
    $body = $response['body'];
    if ($response['status'] !== $probe['status']) {
        $failures[] = 'http-status';
    }
    if (array_key_exists('set-cookie', $headers)) {
        $failures[] = 'set-cookie';
    }
    $type = strtolower(trim(explode(';', $headers['content-type'][0] ?? '', 2)[0]));
    if (isset($probe['type']) && $type !== $probe['type']) {
        $failures[] = 'content-type';
    }
    if (isset($probe['cache']) && !cacheMatches($probe['cache'], $headers['cache-control'] ?? [])) {
        $failures[] = 'cache-control';
    }
    if (isset($probe['location']) && ($headers['location'] ?? []) !== [$probe['location']]) {
        $failures[] = 'redirect-location';
    }
    $robotsHeader = directives($headers['x-robots-tag'] ?? []);
    $robotsMeta = [];
    $stage = ($probe['scope'] ?? '') === 'staging';
    if (isset($probe['canonical'])) {
        [$canonical, $robotsMeta, $resources] = readHtmlMetadata($body);
        if ($canonical !== [$probe['canonical']]) {
            $failures[] = 'canonical';
        }
        if ($probe['scope'] === 'production' && array_intersect(['none', 'noindex'], [...$robotsMeta, ...$robotsHeader])) {
            $failures[] = 'production-indexing';
        }
        if (isset($probe['assets']) && !assetVersionsMatch($probe['assets'], $resources, $probe['editorialAssets'] ?? [])) {
            $failures[] = 'asset-version';
        }
    }
    if (($stage || isset($probe['booking'])) && array_diff(['noindex', 'nofollow'], $robotsHeader)) {
        $failures[] = 'staging-noindex-header';
    }
    if ($stage && array_diff(['noindex', 'nofollow'], $robotsMeta)) {
        $failures[] = 'staging-noindex-meta';
    }
    if (isset($probe['robots']) && !robotsMatch($probe['robots'], $body)) {
        $failures[] = 'robots';
    }
    if (isset($probe['sitemap']) && !sitemapMatches($probe['sitemap'], $body)) {
        $failures[] = 'sitemap';
    }
    if (isset($probe['booking'])) {
        $booking = json_decode($body, true);
        if (directives($headers['allow'] ?? []) !== ['post'] || ($booking['ok'] ?? null) !== false || ($booking['error'] ?? '') !== 'method') {
            $failures[] = 'booking-method';
        }
    }

    return $failures;
}

function runChecks(array $probes, callable $fetch): array
{
    $checks = [];
    foreach ($probes as $id => $probe) {
        $response = $fetch($probe['url']);
        $attempts = 1;
        $milliseconds = $response['milliseconds'];
        if (in_array($response['error'] ?? null, ['curl-6', 'curl-7', 'curl-18', 'curl-28', 'curl-52', 'curl-55', 'curl-56', 'curl-92'], true)) {
            $response = $fetch($probe['url']);
            $attempts++;
            $milliseconds += $response['milliseconds'];
        }
        $checks[$id] = [
            'status' => $response['status'],
            'milliseconds' => $milliseconds,
            'attempts' => $attempts,
            'failures' => responseFailures($probe, $response),
        ];
    }
    return ['checkedAt' => gmdate(DATE_ATOM), 'ok' => !array_filter(array_column($checks, 'failures')), 'checks' => $checks];
}

function atomicWrite(string $path, string $data): void
{
    $temporary = tempnam(dirname($path), '.watch-');
    if ($temporary === false) {
        throw new \RuntimeException('temporary-file');
    }
    try {
        if (!chmod($temporary, 0600) || file_put_contents($temporary, $data) !== strlen($data) || !rename($temporary, $path)) {
            throw new \RuntimeException('state-write');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function writeWatchState(string $directory, array $report): void
{
    $line = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $historyPath = $directory . '/history.jsonl';
    $history = '';
    if (is_file($historyPath)) {
        $size = filesize($historyPath);
        if ($size === false || $size > MAX_HISTORY_BYTES) {
            throw new \RuntimeException('history-size');
        }
        $history = file_get_contents($historyPath);
        if ($history === false) {
            throw new \RuntimeException('history-read');
        }
    }
    $lines = $history === '' ? [] : explode("\n", rtrim($history, "\n"));
    $lines[] = $line;
    atomicWrite($historyPath, implode("\n", array_slice($lines, -HISTORY_LIMIT)) . "\n");
    atomicWrite($directory . '/latest.json', $line . "\n");
}

function main(array $arguments): int
{
    $first = $arguments[1] ?? '';
    $checkOnly = $first === '--check-only' && count($arguments) === 2;
    $stateDir = $first === '--state-dir' && count($arguments) === 3 ? $arguments[2] : '';
    if (!$checkOnly && !str_starts_with($stateDir, '/')) {
        fwrite(STDERR, "Usage: php watch.php --state-dir /absolute/private/directory | --check-only\n");
        return 2;
    }
    if (!extension_loaded('curl') || !extension_loaded('dom')) {
        fwrite(STDERR, "BAZILIC watchdog requires PHP CLI with cURL and DOM.\n");
        return 2;
    }
    umask(0077);
    $lock = null;
    try {
        if (!$checkOnly) {
            $stateDir = rtrim($stateDir, '/');
            $resolved = realpath($stateDir);
            if ($resolved === false || !is_dir($resolved) || is_link($stateDir)
                || str_contains($resolved . '/', '/public_html/') || (fileperms($resolved) & 0777) !== 0700) {
                throw new \RuntimeException('state directory must exist outside public_html with mode 0700');
            }
            $stateDir = $resolved;
            $lock = @fopen($stateDir . '/watch.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('state lock unavailable');
            }
        }
        $report = runChecks(probeSpecs(), __NAMESPACE__ . '\\fetchProbe');
        if ($checkOnly) {
            echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
        } else {
            writeWatchState($stateDir, $report);
        }
        foreach (array_filter($report['checks'], static fn(array $check): bool => $check['failures'] !== []) as $id => $check) {
            fwrite(STDERR, $id . ' [' . $check['status'] . ']: ' . implode(', ', $check['failures']) . "\n");
        }
        return $report['ok'] ? 0 : 1;
    } catch (\RuntimeException $error) {
        fwrite(STDERR, 'BAZILIC watchdog: ' . $error->getMessage() . "\n");
        return 2;
    } finally {
        if (is_resource($lock)) {
            fclose($lock);
        }
    }
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (realpath($argv[0] ?? '') === __FILE__) {
    exit(main($argv));
}
