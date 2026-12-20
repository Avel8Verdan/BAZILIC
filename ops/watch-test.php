<?php

declare(strict_types=1);

namespace Bazilic\Watch;

if (!is_file(__DIR__ . '/watch.php')) {
    fwrite(STDERR, "Watchdog implementation is missing.\n");
    exit(1);
}
require __DIR__ . '/watch.php';

function expectSame(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, $test . ': ' . var_export($actual, true) . "\n");
        exit(1);
    }
}

$specs = probeSpecs();
$production = ['status' => 200, 'milliseconds' => 1, 'headers' => [
    'content-type' => ['text/html; charset=utf-8'],
    'cache-control' => ['public, max-age=0, must-revalidate'],
], 'body' => '<head><link href="https://bazilic63.ru/" rel="canonical"><link rel="stylesheet" href="/styles.css?v=0123456789abcdef"></head>'
    . '<body><script src="/app.js?v=0123456789abcdef"></script></body>'];
expectSame([], responseFailures($specs['production.home'], $production), 'Production HTML baseline');

$oldAssets = $production;
$oldAssets['body'] = str_replace('?v=0123456789abcdef', '', $oldAssets['body']);
expectSame(['asset-version'], responseFailures($specs['production.home'], $oldAssets), 'Unversioned asset references rejected');
$unversionedCss = $production;
$unversionedCss['body'] = str_replace('/styles.css?v=0123456789abcdef', '/styles.css', $unversionedCss['body']);
expectSame(['asset-version'], responseFailures($specs['production.home'], $unversionedCss), 'Unversioned canonical CSS rejected');
$mixedAssets = $production;
$mixedAssets['body'] = str_replace('/app.js?v=0123456789abcdef', '/app.js?v=fedcba9876543210', $mixedAssets['body']);
expectSame(['asset-version'], responseFailures($specs['production.home'], $mixedAssets), 'Mixed release revisions rejected');

$editorialPhoto = $production;
$editorialPhoto['body'] = '<head><link href="https://bazilic63.ru/" rel="canonical"><link rel="stylesheet" href="/styles.css?v=0123456789abcdef"></head>'
    . '<body><script type="module" src="/site-editor-app-0123456789abcdef01234567.js"></script>'
    . '<script type="module" src="/booking-submit.js?v=0123456789abcdef"></script></body>';
expectSame([], responseFailures($specs['production.home'], $editorialPhoto), '/site photo publish with content-hashed app JS accepted');

$editorialCssOnly = $production;
$editorialCssOnly['body'] = '<head><link href="https://bazilic63.ru/" rel="canonical">'
    . '<link rel="stylesheet" href="/site-editor-advanced-0123456789abcdef01234567.css"></head>'
    . '<body><script type="module" src="/app.js?v=0123456789abcdef"></script></body>';
expectSame([], responseFailures($specs['production.home'], $editorialCssOnly), '/site advanced CSS-only publish accepted');

$editorialBoth = $production;
$editorialBoth['body'] = '<head><link href="https://bazilic63.ru/" rel="canonical">'
    . '<link rel="stylesheet" href="/site-editor-advanced-0123456789abcdef01234567.css"></head>'
    . '<body><script type="module" src="/site-editor-app-fedcba9876543210fedcba98.js"></script></body>';
expectSame([], responseFailures($specs['production.home'], $editorialBoth), '/site advanced CSS+JS publish accepted');

$editorialUnversionedCss = $editorialPhoto;
$editorialUnversionedCss['body'] = str_replace('/styles.css?v=0123456789abcdef', '/styles.css', $editorialUnversionedCss['body']);
expectSame(['asset-version'], responseFailures($specs['production.home'], $editorialUnversionedCss), 'Unversioned CSS with /site app JS rejected');

$editorialUnversionedJs = $editorialCssOnly;
$editorialUnversionedJs['body'] = str_replace('/app.js?v=0123456789abcdef', '/app.js', $editorialUnversionedJs['body']);
expectSame(['asset-version'], responseFailures($specs['production.home'], $editorialUnversionedJs), 'Unversioned JS with /site CSS rejected');

$editorialMissingCss = $editorialPhoto;
$editorialMissingCss['body'] = '<head><link href="https://bazilic63.ru/" rel="canonical"></head>'
    . '<body><script type="module" src="/site-editor-app-0123456789abcdef01234567.js"></script></body>';
expectSame(['asset-version'], responseFailures($specs['production.home'], $editorialMissingCss), 'Missing CSS with /site app JS rejected');

$editorialDuplicateCss = $editorialBoth;
$editorialDuplicateCss['body'] = str_replace('</head>', '<link rel="stylesheet" href="/styles.css?v=0123456789abcdef"></head>', $editorialBoth['body']);
expectSame(['asset-version'], responseFailures($specs['production.home'], $editorialDuplicateCss), 'Duplicate canonical and /site CSS rejected');

$editorialDuplicateJs = $editorialPhoto;
$editorialDuplicateJs['body'] = str_replace('</body>', '<script type="module" src="/app.js?v=0123456789abcdef"></script></body>', $editorialPhoto['body']);
expectSame(['asset-version'], responseFailures($specs['production.home'], $editorialDuplicateJs), 'Duplicate canonical and /site JS rejected');

$externalScript = $production;
$externalScript['body'] = str_replace('</body>', '<script src="https://example.test/evil.js?v=0123456789abcdef"></script></body>', $production['body']);
expectSame(['asset-version'], responseFailures($specs['production.home'], $externalScript), 'External script rejected');

$protocolRelativeScript = $production;
$protocolRelativeScript['body'] = str_replace('</body>', '<script src="//example.test/evil.js?v=0123456789abcdef"></script></body>', $production['body']);
expectSame(['asset-version'], responseFailures($specs['production.home'], $protocolRelativeScript), 'Protocol-relative external script rejected');

$unversionedExtraScript = $production;
$unversionedExtraScript['body'] = str_replace('</body>', '<script src="/extra.js"></script></body>', $production['body']);
expectSame(['asset-version'], responseFailures($specs['production.home'], $unversionedExtraScript), 'Unversioned extra local script rejected');

$shortEditorialHash = $editorialBoth;
$shortEditorialHash['body'] = str_replace('0123456789abcdef01234567', '0123456789abcdef', $editorialBoth['body']);
expectSame(['asset-version'], responseFailures($specs['production.home'], $shortEditorialHash), 'Short editorial hash rejected');

$stylesAsset = ['status' => 200, 'milliseconds' => 1, 'headers' => [
    'content-type' => ['text/css; charset=utf-8'], 'cache-control' => ['public, max-age=31536000'],
], 'body' => 'body{}'];
expectSame([], responseFailures($specs['production.styles'], $stylesAsset), 'Canonical styles.css probe remains healthy');

$badProduction = $production;
$badProduction['headers']['set-cookie'] = ['example=fixture'];
$badProduction['headers']['cache-control'] = ['public, max-age=987'];
$badProduction['body'] = '<head><meta name="robots" content="noindex"><link rel="canonical" href="https://example.test/?fixture=1"></head>';
expectSame(['set-cookie', 'cache-control', 'canonical', 'production-indexing', 'asset-version'],
    responseFailures($specs['production.home'], $badProduction), 'Detect cookie, stale HTML, foreign canonical and noindex');

$staging = $production;
$staging['headers']['x-robots-tag'] = ['noindex, nofollow'];
$staging['body'] = str_replace('</head>', '<meta content="noindex,nofollow" name="robots">'
    . '<script src="/staging/theme.js?v=0123456789abcdef"></script><link rel="stylesheet" href="/staging/theme.css?v=0123456789abcdef"></head>', $production['body']);
expectSame([], responseFailures($specs['staging.home'], $staging), 'Staging HTML isolation');
unset($staging['headers']['x-robots-tag']);
expectSame(['staging-noindex-header'], responseFailures($specs['staging.home'], $staging), 'Missing staging noindex header');
$staging['body'] = str_replace('<meta content="noindex,nofollow" name="robots">', '', $staging['body']);
expectSame(['staging-noindex-header', 'staging-noindex-meta'],
    responseFailures($specs['staging.home'], $staging), 'Missing staging meta noindex');

$stagingEditorial = $staging;
$stagingEditorial['headers']['x-robots-tag'] = ['noindex, nofollow'];
$stagingEditorial['body'] = '<head><link href="https://bazilic63.ru/" rel="canonical"><meta content="noindex,nofollow" name="robots">'
    . '<link rel="stylesheet" href="/styles.css?v=0123456789abcdef"><link rel="stylesheet" href="/staging/theme.css?v=0123456789abcdef">'
    . '<script src="/staging/theme.js?v=0123456789abcdef"></script></head>'
    . '<body><script src="/site-editor-app-0123456789abcdef01234567.js"></script></body>';
expectSame(['asset-version'], responseFailures($specs['staging.home'], $stagingEditorial), 'Staging rejects editorial assets');
$stagingMismatch = $staging;
$stagingMismatch['headers']['x-robots-tag'] = ['noindex, nofollow'];
$stagingMismatch['body'] = str_replace('/staging/theme.js?v=0123456789abcdef', '/staging/theme.js?v=fedcba9876543210',
    '<head><link href="https://bazilic63.ru/" rel="canonical"><meta content="noindex,nofollow" name="robots">'
    . '<link rel="stylesheet" href="/styles.css?v=0123456789abcdef"><link rel="stylesheet" href="/staging/theme.css?v=0123456789abcdef">'
    . '<script src="/staging/theme.js?v=0123456789abcdef"></script></head>'
    . '<body><script src="/app.js?v=0123456789abcdef"></script></body>');
expectSame(['asset-version'], responseFailures($specs['staging.home'], $stagingMismatch), 'Staging rejects mismatched theme script revision');

$robots = ['status' => 200, 'milliseconds' => 1, 'headers' => [
    'content-type' => ['text/plain'], 'cache-control' => ['max-age=31536000'],
], 'body' => "User-agent: *\nAllow: /\nSitemap: https://bazilic63.ru/sitemap.xml\n"];
expectSame([], responseFailures($specs['production.robots'], $robots), 'Production robots baseline');
expectSame(['robots'], responseFailures($specs['staging.robots'], $robots), 'Indexable staging robots rejected');
$robots['body'] = "User-agent: *\nDisallow: /\n";
expectSame([], responseFailures($specs['staging.robots'], $robots), 'Staging robots baseline');
expectSame(['robots'], responseFailures($specs['production.robots'], $robots), 'Production disallow rejected');

$api = ['status' => 405, 'milliseconds' => 1, 'headers' => [
    'content-type' => ['application/json'], 'cache-control' => ['no-store'], 'x-robots-tag' => ['noindex, nofollow'], 'allow' => ['POST'],
], 'body' => '{"ok":false,"error":"method"}'];
expectSame([], responseFailures($specs['staging.booking-method'], $api), 'Read-only booking route returns 405');
$api['body'] = '{}';
expectSame(['booking-method'], responseFailures($specs['staging.booking-method'], $api), 'Booking method response must match');

$locations = array_column(array_filter($specs, static fn(array $probe): bool => ($probe['scope'] ?? '') === 'production'), 'canonical');
$sitemap = ['status' => 200, 'milliseconds' => 1, 'headers' => [
    'content-type' => ['application/xml'], 'cache-control' => ['public, max-age=0, must-revalidate'],
], 'body' => '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
    . implode('', array_map(static fn(string $url): string => '<url><loc>' . $url . '</loc></url>', $locations)) . '</urlset>'];
expectSame([], responseFailures($specs['production.sitemap'], $sitemap), 'Production sitemap baseline');
$sitemap['body'] = str_replace($locations[0], 'https://staging.bazilic63.ru/', $sitemap['body']);
expectSame(['sitemap'], responseFailures($specs['production.sitemap'], $sitemap), 'Foreign sitemap entry rejected');
$sitemap['body'] = '<urlset';
expectSame(['sitemap'], responseFailures($specs['production.sitemap'], $sitemap), 'Malformed sitemap rejected');

$summary = runChecks(['production.home' => $specs['production.home']], static fn(string $url): array => $badProduction);
expectSame(false, $summary['ok'], 'Run fails when an invariant fails');
expectSame(false, str_contains(json_encode($summary, JSON_THROW_ON_ERROR), 'fixture'), 'Report omits response fields');

$attempts = 0;
$recovered = runChecks(['production.home' => $specs['production.home']], static function (string $url) use (&$attempts, $production): array {
    $attempts++;
    return $attempts === 1 ? ['status' => 0, 'milliseconds' => 10, 'error' => 'curl-28'] : $production;
});
expectSame(true, $recovered['ok'], 'Transient connection failure followed by a healthy response');
expectSame(2, $recovered['checks']['production.home']['attempts'], 'Only one retry after a transient fault');
expectSame(11, $recovered['checks']['production.home']['milliseconds'], 'Timing includes both attempts');

$testDir = sys_get_temp_dir() . '/bazilic-watch-test-' . bin2hex(random_bytes(6));
mkdir($testDir, 0700);
try {
    for ($index = 0; $index < HISTORY_LIMIT + 2; $index++) {
        $summary['fixtureSequence'] = $index;
        writeWatchState($testDir, $summary);
    }
    $history = file($testDir . '/history.jsonl', FILE_IGNORE_NEW_LINES);
    expectSame(HISTORY_LIMIT, count($history), 'Bounded history');
    expectSame(2, json_decode($history[0], true, flags: JSON_THROW_ON_ERROR)['fixtureSequence'], 'History drops oldest runs');
    expectSame($summary, json_decode(file_get_contents($testDir . '/latest.json'), true, flags: JSON_THROW_ON_ERROR), 'Latest JSON snapshot');
    expectSame(0600, fileperms($testDir . '/latest.json') & 0777, 'Latest snapshot stays private');
} finally {
    foreach (glob($testDir . '/*') as $file) {
        unlink($file);
    }
    rmdir($testDir);
}

echo "BAZILIC watchdog fixtures passed.\n";
